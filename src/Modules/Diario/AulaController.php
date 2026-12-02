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

/**
 * Registro de aulas e chamada. Corrige o chamada.php antigo: SQL injection,
 * filtro errado, insert sem colunas obrigatórias, "upsert" que duplicava
 * (sem chave única) e nenhum controle de quem registra.
 */
final class AulaController
{
    public function listar(Request $req): Response
    {
        $oferta = Acesso::ofertaParaLeitura($req->id());
        $q = Db::table('aulas')->where('oferta_id', $oferta['id'])->orderBy('data', 'DESC')->orderBy('id', 'DESC');
        if ($req->query('de')) {
            $q->where('data', '>=', $req->query('de'));
        }
        if ($req->query('ate')) {
            $q->where('data', '<=', $req->query('ate'));
        }
        [$aulas, $meta] = $q->paginar($req, 50);
        $ids = array_column($aulas, 'id');
        $resumo = $ids ? array_column(Db::select(
            'SELECT aula_id, COUNT(*) AS registrados, SUM(presente = 0) AS faltas FROM frequencias
              WHERE escola_id = ? AND aula_id IN (' . Db::marcadores($ids) . ') GROUP BY aula_id',
            [Context::escolaId(), ...$ids]
        ), null, 'aula_id') : [];
        foreach ($aulas as &$a) {
            $a['chamada_feita'] = isset($resumo[$a['id']]);
            $a['faltas'] = (int) ($resumo[$a['id']]['faltas'] ?? 0);
        }
        return Response::data(Saida::lista($aulas), 200, $meta);
    }

    public function criar(Request $req): Response
    {
        $oferta = Acesso::ofertaParaEscrita($req->id());
        $d = Validator::validar($req->all(), [
            'data' => 'required|date',
            'quantidade' => 'int|min:1|max:10',
            'conteudo' => 'nullable|string|max:5000',
            'observacao' => 'nullable|string|max:2000',
        ]);
        $periodo = Diario::periodoDaData($oferta, $d['data']);
        Diario::exigirAberto($periodo);
        $id = Db::table('aulas')->insert($d + [
            'oferta_id' => $oferta['id'],
            'periodo_id' => $periodo['id'],
            'registrado_por' => Context::usuarioId(),
            'created_at' => Db::agora(),
        ]);
        return Response::criado(Saida::item(Db::table('aulas')->find($id)));
    }

    public function mostrar(Request $req): Response
    {
        $aula = Db::table('aulas')->findOrFail($req->id(), 'Aula não encontrada.');
        Acesso::ofertaParaLeitura((int) $aula['oferta_id']);
        return Response::data(Saida::item($aula));
    }

    public function atualizar(Request $req): Response
    {
        $aula = Db::table('aulas')->findOrFail($req->id(), 'Aula não encontrada.');
        $oferta = Acesso::ofertaParaEscrita((int) $aula['oferta_id']);
        Diario::exigirAberto(Db::table('periodos')->find((int) $aula['periodo_id']));
        $d = Validator::validar($req->all(), [
            'data' => 'date',
            'quantidade' => 'int|min:1|max:10',
            'conteudo' => 'nullable|string|max:5000',
            'observacao' => 'nullable|string|max:2000',
        ]);
        if (isset($d['data']) && $d['data'] !== $aula['data']) {
            $novo = Diario::periodoDaData($oferta, $d['data']);
            Diario::exigirAberto($novo);
            $d['periodo_id'] = $novo['id'];
        }
        Db::table('aulas')->where('id', $aula['id'])->update($d);
        Auditoria::registrar('atualizar', 'aula', (int) $aula['id'], $aula, $d);
        return Response::data(Saida::item(Db::table('aulas')->find((int) $aula['id'])));
    }

    public function remover(Request $req): Response
    {
        $aula = Db::table('aulas')->findOrFail($req->id(), 'Aula não encontrada.');
        Acesso::ofertaParaEscrita((int) $aula['oferta_id']);
        Diario::exigirAberto(Db::table('periodos')->find((int) $aula['periodo_id']));
        Db::table('aulas')->where('id', $aula['id'])->delete();
        Auditoria::registrar('remover', 'aula', (int) $aula['id'], $aula);
        return Response::vazio();
    }

    /** Lista de chamada: alunos da turma com a presença registrada (ou null). */
    public function chamada(Request $req): Response
    {
        $aula = Db::table('aulas')->findOrFail($req->id(), 'Aula não encontrada.');
        $oferta = Acesso::ofertaParaLeitura((int) $aula['oferta_id']);
        $alunos = Db::select(
            "SELECT a.id AS aluno_id, a.nome, a.rm, f.presente, f.justificada, f.justificativa
               FROM alunos a
               LEFT JOIN frequencias f ON f.aluno_id = a.id AND f.aula_id = ?
              WHERE a.escola_id = ?
                AND (f.id IS NOT NULL OR EXISTS (
                     SELECT 1 FROM matriculas m WHERE m.aluno_id = a.id AND m.turma_id = ? AND m.status = 'ativa'
                       AND m.data_inicio <= ?))
              ORDER BY a.nome",
            [$aula['id'], Context::escolaId(), $oferta['turma_id'], $aula['data']]
        );
        foreach ($alunos as &$a) {
            $a['presente'] = $a['presente'] === null ? null : (bool) $a['presente'];
            $a['justificada'] = (bool) $a['justificada'];
        }
        return Response::data(['aula' => Saida::item($aula), 'alunos' => $alunos]);
    }

    /** Grava a chamada inteira (pode ser reenviada para corrigir; não duplica). */
    public function registrarChamada(Request $req): Response
    {
        $aula = Db::table('aulas')->findOrFail($req->id(), 'Aula não encontrada.');
        $oferta = Acesso::ofertaParaEscrita((int) $aula['oferta_id']);
        Diario::exigirAberto(Db::table('periodos')->find((int) $aula['periodo_id']));
        if ($aula['data'] > date('Y-m-d')) {
            throw HttpException::regra('Não é possível fazer chamada de aula futura.');
        }
        $d = Validator::validar($req->all(), [
            'presencas' => 'required|array|min:1|max:200',
            'presencas.*.aluno_id' => 'required|int',
            'presencas.*.presente' => 'required|bool',
            'presencas.*.justificativa' => 'nullable|string|max:255',
        ]);

        $permitidos = Diario::alunosDaTurma((int) $oferta['turma_id']);
        $erros = [];
        foreach ($d['presencas'] as $i => $p) {
            if (!in_array($p['aluno_id'], $permitidos, true)) {
                $erros["presencas.{$i}.aluno_id"] = ['Aluno não está matriculado nesta turma.'];
            }
        }
        if ($erros) {
            throw HttpException::invalido($erros);
        }

        Db::transacao(function () use ($d, $aula) {
            foreach ($d['presencas'] as $p) {
                $justificativa = !$p['presente'] ? ($p['justificativa'] ?? null) : null;
                Db::executar(
                    'INSERT INTO frequencias (escola_id, aula_id, aluno_id, presente, justificada, justificativa)
                     VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE presente = VALUES(presente), justificada = VALUES(justificada), justificativa = VALUES(justificativa)',
                    [Context::escolaId(), $aula['id'], $p['aluno_id'], $p['presente'] ? 1 : 0, $justificativa ? 1 : 0, $justificativa]
                );
            }
        });
        // Alterações de presença são auditadas pelos triggers de frequencias.
        return $this->chamada($req);
    }
}
