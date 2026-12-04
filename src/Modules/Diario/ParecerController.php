<?php

declare(strict_types=1);

namespace Sam\Modules\Diario;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;
use Sam\Dominio\Notificador;

/**
 * Pareceres descritivos por período. Obrigatórios nas etapas avaliadas por
 * parecer (educação infantil) e opcionais nas demais (complemento da nota).
 * oferta_id ausente = parecer geral da turma (professor regente/polivalente).
 * O período fechado bloqueia alterações (gatilho trg_pareceres_*).
 */
final class ParecerController
{
    /** Planilha de pareceres: alunos ativos da turma e o parecer de cada um no período. */
    public function listar(Request $req): Response
    {
        $turma = Acesso::turma($req->id());
        [$periodo, $ofertaId] = $this->alvo($turma, $req->queryInt('periodo_id'), $req->queryInt('oferta_id'), false);
        $alunos = Db::select(
            "SELECT a.id AS aluno_id, a.nome, a.rm, m.id AS matricula_id, p.id AS parecer_id, p.texto, p.updated_at, p.created_at
               FROM matriculas m
               JOIN alunos a ON a.id = m.aluno_id
               LEFT JOIN pareceres p ON p.matricula_id = m.id AND p.periodo_id = ? AND p.oferta_id <=> ?
              WHERE m.escola_id = ? AND m.turma_id = ? AND m.status IN ('ativa','concluida')
              ORDER BY a.nome",
            [$periodo['id'], $ofertaId, Context::escolaId(), $turma['id']]
        );
        return Response::data([
            'turma_id' => (int) $turma['id'],
            'periodo' => ['id' => (int) $periodo['id'], 'nome' => $periodo['nome'], 'fechado' => (bool) $periodo['fechado']],
            'oferta_id' => $ofertaId,
            'alunos' => $alunos,
        ]);
    }

    /** Grava em lote. texto vazio/null apaga o parecer do aluno. */
    public function salvar(Request $req): Response
    {
        $turma = Acesso::turma($req->id());
        $d = Validator::validar($req->all(), [
            'periodo_id' => 'required|int',
            'oferta_id' => 'nullable|int',
            'pareceres' => 'required|array|min:1|max:200',
            'pareceres.*.aluno_id' => 'required|int',
            'pareceres.*.texto' => 'nullable|string|max:20000',
        ]);
        [$periodo, $ofertaId] = $this->alvo($turma, $d['periodo_id'], $d['oferta_id'] ?? null, true);
        Diario::exigirAberto($periodo);

        $matriculas = [];
        foreach (Db::select(
            "SELECT id, aluno_id FROM matriculas WHERE escola_id = ? AND turma_id = ? AND status IN ('ativa','concluida')",
            [Context::escolaId(), $turma['id']]
        ) as $m) {
            $matriculas[(int) $m['aluno_id']] = (int) $m['id'];
        }
        $erros = [];
        foreach ($d['pareceres'] as $i => $p) {
            if (!isset($matriculas[$p['aluno_id']])) {
                $erros["pareceres.{$i}.aluno_id"] = ['Aluno não está matriculado nesta turma.'];
            }
        }
        if ($erros) {
            throw HttpException::invalido($erros);
        }

        $notificar = [];
        Db::transacao(function () use ($d, $periodo, $ofertaId, $matriculas, &$notificar) {
            foreach ($d['pareceres'] as $p) {
                $matriculaId = $matriculas[$p['aluno_id']];
                $texto = trim((string) ($p['texto'] ?? ''));
                if ($texto === '') {
                    Db::executar('DELETE FROM pareceres WHERE escola_id = ? AND matricula_id = ? AND periodo_id = ? AND oferta_id <=> ?', [Context::escolaId(), $matriculaId, $periodo['id'], $ofertaId]);
                    continue;
                }
                Db::executar(
                    'INSERT INTO pareceres (escola_id, matricula_id, periodo_id, oferta_id, texto, autor_id, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE texto = VALUES(texto), autor_id = VALUES(autor_id)',
                    [Context::escolaId(), $matriculaId, $periodo['id'], $ofertaId, $texto, Context::usuarioId(), Db::agora()]
                );
                $notificar[] = $p['aluno_id'];
            }
        });

        if ($notificar) {
            $usuarios = Db::table('alunos')->whereIn('id', $notificar)->whereNotNull('usuario_id')->pluck('usuario_id');
            $responsaveis = Db::select(
                'SELECT r.usuario_id FROM aluno_responsavel ar JOIN responsaveis r ON r.id = ar.responsavel_id
                  WHERE ar.escola_id = ? AND ar.pedagogico = 1 AND r.usuario_id IS NOT NULL AND ar.aluno_id IN (' . Db::marcadores($notificar) . ')',
                [Context::escolaId(), ...$notificar]
            );
            Notificador::enviar([...$usuarios, ...array_column($responsaveis, 'usuario_id')], 'parecer', "Novo parecer: {$periodo['nome']}", null, 'turma', (int) $d['periodo_id']);
        }
        $leitura = new Request('GET', $req->path, ['periodo_id' => $d['periodo_id'], 'oferta_id' => $ofertaId], [], [], [], $req->ip);
        $leitura->params = $req->params;
        return $this->listar($leitura);
    }

    /**
     * Período da turma e oferta (opcional) do parecer. Na escrita: gestão,
     * o professor da oferta, ou (parecer geral) qualquer professor da turma.
     */
    private function alvo(array $turma, ?int $periodoId, ?int $ofertaId, bool $escrita): array
    {
        if ($periodoId === null) {
            throw HttpException::invalido(['periodo_id' => ['Informe o período.']]);
        }
        $periodo = Db::table('periodos')->where('ano_letivo_id', $turma['ano_letivo_id'])->where('id', $periodoId)->first()
            ?? throw HttpException::invalido(['periodo_id' => ['Período não pertence ao ano letivo desta turma.']]);
        if ($ofertaId !== null) {
            $oferta = Db::table('ofertas')->where('turma_id', $turma['id'])->where('id', $ofertaId)->first()
                ?? throw HttpException::invalido(['oferta_id' => ['Disciplina não pertence a esta turma.']]);
            if ($escrita) {
                Acesso::ofertaParaEscrita((int) $oferta['id']);
            }
        } elseif ($escrita && !Context::e(...Papel::GESTAO)
            && !Db::table('ofertas')->where('turma_id', $turma['id'])->where('professor_id', Context::usuarioId())->exists()) {
            throw HttpException::proibido('Só a coordenação ou professores da turma escrevem o parecer geral.');
        }
        return [$periodo, $ofertaId];
    }
}
