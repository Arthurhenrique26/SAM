<?php

declare(strict_types=1);

namespace Sam\Modules\Diario;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;
use Sam\Dominio\Etapas;
use Sam\Dominio\Notificador;

/**
 * Avaliações e notas. Corrige o notas.php antigo: sem login, insert sem
 * disciplina/turma, média calculada no navegador. Agora o professor só lança
 * na própria oferta, com período aberto, e o valor é validado pela nota máxima.
 *
 * A forma de avaliar vem da etapa da turma: "nota" (valor numérico),
 * "conceito" (o professor lança o código, ex.: "B"; o sistema guarda também o
 * valor numérico do conceito para calcular a média) ou "parecer" (sem
 * avaliações com nota: usa /pareceres).
 */
final class AvaliacaoController
{
    private const NUMEROS = ['peso', 'nota_maxima'];

    public function listar(Request $req): Response
    {
        $oferta = Acesso::ofertaParaLeitura($req->id());
        $q = Db::table('avaliacoes')->where('oferta_id', $oferta['id'])->orderBy('data')->orderBy('id');
        if ($req->queryInt('periodo_id') !== null) {
            $q->where('periodo_id', $req->queryInt('periodo_id'));
        }
        return Response::data(array_map(fn ($a) => Saida::numeros(Saida::item($a), ...self::NUMEROS), $q->get()));
    }

    public function criar(Request $req): Response
    {
        $oferta = Acesso::ofertaParaEscrita($req->id());
        $d = Validator::validar($req->all(), [
            'periodo_id' => 'required|int',
            'titulo' => 'required|string|max:150',
            'tipo' => 'in:prova,trabalho,atividade,participacao,recuperacao',
            'peso' => 'numeric|min:0.01|max:100',
            'nota_maxima' => 'numeric|min:0.01|max:1000',
            'data' => 'nullable|date',
        ]);
        $periodo = Diario::periodoDaOferta($oferta, $d['periodo_id']);
        Diario::exigirAberto($periodo);
        $etapa = Etapas::daTurma((int) $oferta['turma_id']);
        if ($etapa['forma_avaliacao'] === 'parecer') {
            throw HttpException::regra("A etapa \"{$etapa['nome']}\" é avaliada por parecer descritivo, sem notas. Use os pareceres.", 'etapa_por_parecer');
        }
        // Conceito: a avaliação usa a escala da etapa (o valor de cada conceito já está nela).
        $d['nota_maxima'] = $etapa['forma_avaliacao'] === 'conceito' ? (float) $etapa['nota_maxima'] : ($d['nota_maxima'] ?? (float) $etapa['nota_maxima']);
        $id = Db::table('avaliacoes')->insert($d + ['oferta_id' => $oferta['id'], 'created_at' => Db::agora()]);
        Auditoria::registrar('criar', 'avaliacao', $id, null, $d);
        return Response::criado(Saida::numeros(Saida::item(Db::table('avaliacoes')->find($id)), ...self::NUMEROS));
    }

    public function atualizar(Request $req): Response
    {
        $avaliacao = Db::table('avaliacoes')->findOrFail($req->id(), 'Avaliação não encontrada.');
        $oferta = Acesso::ofertaParaEscrita((int) $avaliacao['oferta_id']);
        Diario::exigirAberto(Db::table('periodos')->find((int) $avaliacao['periodo_id']));
        $d = Validator::validar($req->all(), [
            'periodo_id' => 'int',
            'titulo' => 'string|max:150',
            'tipo' => 'in:prova,trabalho,atividade,participacao,recuperacao',
            'peso' => 'numeric|min:0.01|max:100',
            'nota_maxima' => 'numeric|min:0.01|max:1000',
            'data' => 'nullable|date',
        ]);
        if (isset($d['periodo_id'])) {
            Diario::exigirAberto(Diario::periodoDaOferta($oferta, $d['periodo_id']));
        }
        if (isset($d['nota_maxima'])) {
            $maior = (float) Db::valor('SELECT MAX(valor) FROM notas WHERE avaliacao_id = ?', [$avaliacao['id']]);
            if ($maior > $d['nota_maxima']) {
                throw HttpException::invalido(['nota_maxima' => ["Já existe nota {$maior} lançada, maior que a nova nota máxima."]]);
            }
        }
        Db::table('avaliacoes')->where('id', $avaliacao['id'])->update($d);
        Auditoria::registrar('atualizar', 'avaliacao', (int) $avaliacao['id'], $avaliacao, $d);
        return Response::data(Saida::numeros(Saida::item(Db::table('avaliacoes')->find((int) $avaliacao['id'])), ...self::NUMEROS));
    }

    public function remover(Request $req): Response
    {
        $avaliacao = Db::table('avaliacoes')->findOrFail($req->id(), 'Avaliação não encontrada.');
        Acesso::ofertaParaEscrita((int) $avaliacao['oferta_id']);
        Diario::exigirAberto(Db::table('periodos')->find((int) $avaliacao['periodo_id']));
        $notas = Db::table('notas')->where('avaliacao_id', $avaliacao['id'])->select('aluno_id', 'valor')->get();
        Db::table('avaliacoes')->where('id', $avaliacao['id'])->delete();
        Auditoria::registrar('remover', 'avaliacao', (int) $avaliacao['id'], $avaliacao + ['notas' => $notas]);
        return Response::vazio();
    }

    /** Planilha de notas da avaliação: alunos da turma e a nota de cada um. */
    public function notas(Request $req): Response
    {
        $avaliacao = Db::table('avaliacoes')->findOrFail($req->id(), 'Avaliação não encontrada.');
        $oferta = Acesso::ofertaParaLeitura((int) $avaliacao['oferta_id']);
        $alunos = Db::select(
            "SELECT a.id AS aluno_id, a.nome, a.rm, n.valor, n.conceito, n.observacao
               FROM alunos a
               LEFT JOIN notas n ON n.aluno_id = a.id AND n.avaliacao_id = ?
              WHERE a.escola_id = ?
                AND (n.id IS NOT NULL OR EXISTS (SELECT 1 FROM matriculas m WHERE m.aluno_id = a.id AND m.turma_id = ? AND m.status = 'ativa'))
              ORDER BY a.nome",
            [$avaliacao['id'], Context::escolaId(), $oferta['turma_id']]
        );
        foreach ($alunos as &$a) {
            $a['valor'] = $a['valor'] !== null ? (float) $a['valor'] : null;
        }
        return Response::data([
            'avaliacao' => Saida::numeros(Saida::item($avaliacao), ...self::NUMEROS),
            'regras' => Etapas::regras(Etapas::daTurma((int) $oferta['turma_id'])),
            'alunos' => $alunos,
        ]);
    }

    /** Lança/corrige notas em lote. valor = null apaga a nota do aluno. */
    public function lancarNotas(Request $req): Response
    {
        $avaliacao = Db::table('avaliacoes')->findOrFail($req->id(), 'Avaliação não encontrada.');
        $oferta = Acesso::ofertaParaEscrita((int) $avaliacao['oferta_id']);
        Diario::exigirAberto(Db::table('periodos')->find((int) $avaliacao['periodo_id']));
        $d = Validator::validar($req->all(), [
            'notas' => 'required|array|min:1|max:200',
            'notas.*.aluno_id' => 'required|int',
            'notas.*.valor' => 'nullable|numeric|min:0',
            'notas.*.conceito' => 'nullable|string|max:5',
            'notas.*.observacao' => 'nullable|string|max:255',
        ]);

        $maxima = (float) $avaliacao['nota_maxima'];
        $etapa = Etapas::daTurma((int) $oferta['turma_id']);
        $porConceito = $etapa['forma_avaliacao'] === 'conceito';
        $permitidos = Diario::alunosDaTurma((int) $oferta['turma_id']);
        $erros = [];
        foreach ($d['notas'] as $i => &$n) {
            if (!in_array($n['aluno_id'], $permitidos, true)) {
                $erros["notas.{$i}.aluno_id"] = ['Aluno não está matriculado nesta turma.'];
            }
            if ($porConceito) {
                // Etapa por conceito: o professor manda o código; o valor sai da escala.
                $n['conceito'] = isset($n['conceito']) ? mb_strtoupper(trim($n['conceito'])) : null;
                $n['valor'] = null;
                if ($n['conceito'] !== null && $n['conceito'] !== '') {
                    $valor = Etapas::valorDe($n['conceito'], $etapa);
                    if ($valor === null) {
                        $erros["notas.{$i}.conceito"] = ['Conceito inválido. Use: ' . implode(', ', array_column(Etapas::conceitos($etapa), 'codigo')) . '.'];
                    } else {
                        $n['valor'] = $valor / (float) $etapa['nota_maxima'] * $maxima;
                    }
                }
            } else {
                $n['conceito'] = null;
                if (isset($n['valor']) && $n['valor'] > $maxima) {
                    $erros["notas.{$i}.valor"] = ["A nota máxima desta avaliação é {$maxima}."];
                }
            }
        }
        unset($n);
        if ($erros) {
            throw HttpException::invalido($erros);
        }

        $notificar = [];
        Db::transacao(function () use ($d, $avaliacao, &$notificar) {
            foreach ($d['notas'] as $n) {
                if (!array_key_exists('valor', $n) || $n['valor'] === null) {
                    Db::table('notas')->where('avaliacao_id', $avaliacao['id'])->where('aluno_id', $n['aluno_id'])->delete();
                    continue;
                }
                Db::executar(
                    'INSERT INTO notas (escola_id, avaliacao_id, aluno_id, valor, conceito, observacao, lancado_por, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE valor = VALUES(valor), conceito = VALUES(conceito), observacao = VALUES(observacao), lancado_por = VALUES(lancado_por)',
                    [Context::escolaId(), $avaliacao['id'], $n['aluno_id'], round($n['valor'], 2), $n['conceito'], $n['observacao'] ?? null, Context::usuarioId(), Db::agora()]
                );
                $notificar[] = $n['aluno_id'];
            }
        });
        // Cada nota lançada/alterada/removida é auditada pelos triggers de notas.

        if ($notificar) {
            $usuarios = Db::table('alunos')->whereIn('id', $notificar)->whereNotNull('usuario_id')->pluck('usuario_id');
            Notificador::enviar($usuarios, 'nota', "Nota lançada: {$avaliacao['titulo']}", null, 'avaliacao', (int) $avaliacao['id']);
        }
        return $this->notas($req);
    }
}
