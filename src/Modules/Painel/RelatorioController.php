<?php

declare(strict_types=1);

namespace Sam\Modules\Painel;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Dominio\Acesso;
use Sam\Dominio\Boletim;

/**
 * Relatórios calculados pelas visões vw_boletim e vw_alunos_em_risco.
 * Substituem as tabelas antigas preenchidas à mão (desempenho_alunos,
 * desempenho_turmas, taxa_reprovacao).
 */
final class RelatorioController
{
    public function turma(Request $req): Response
    {
        $turma = Acesso::turma($req->id());
        $escola = Context::escolaId();
        $filtro = "b.escola_id = ? AND b.turma_id = ? AND b.status_matricula = 'ativa'";
        $params = [$escola, $turma['id']];

        $disciplinas = Db::select(
            "SELECT b.oferta_id, b.disciplina, u.nome AS professor,
                    ROUND(AVG(b.media_final), 2) AS media_turma,
                    ROUND(AVG(b.frequencia), 2) AS frequencia_media,
                    SUM(b.media_final < b.media_aprovacao) AS abaixo_media,
                    SUM(b.frequencia < b.frequencia_minima) AS abaixo_frequencia
               FROM vw_boletim b LEFT JOIN usuarios u ON u.id = b.professor_id
              WHERE {$filtro}
              GROUP BY b.oferta_id, b.disciplina, u.nome
              ORDER BY b.disciplina",
            $params
        );
        $alunos = Db::select(
            "SELECT b.aluno_id, a.nome,
                    ROUND(AVG(b.media_final), 2) AS media_geral,
                    ROUND((SUM(b.aulas) - SUM(b.faltas)) * 100 / NULLIF(SUM(b.aulas), 0), 2) AS frequencia_geral,
                    MAX(b.em_risco) AS em_risco
               FROM vw_boletim b JOIN alunos a ON a.id = b.aluno_id
              WHERE {$filtro}
              GROUP BY b.aluno_id, a.nome
              ORDER BY a.nome",
            $params
        );
        $num = fn ($v) => $v === null ? null : (float) $v;
        return Response::data([
            'turma' => ['id' => (int) $turma['id'], 'nome' => $turma['nome']],
            'regras' => \Sam\Dominio\Etapas::regras(\Sam\Dominio\Etapas::daTurma((int) $turma['id'])),
            'total_alunos' => count($alunos),
            'disciplinas' => array_map(fn ($d) => [
                'oferta_id' => (int) $d['oferta_id'],
                'disciplina' => $d['disciplina'],
                'professor' => $d['professor'],
                'media_turma' => $num($d['media_turma']),
                'frequencia_media' => $num($d['frequencia_media']),
                'abaixo_media' => (int) $d['abaixo_media'],
                'abaixo_frequencia' => (int) $d['abaixo_frequencia'],
            ], $disciplinas),
            'alunos' => array_map(fn ($a) => [
                'aluno_id' => (int) $a['aluno_id'],
                'nome' => $a['nome'],
                'media_geral' => $num($a['media_geral']),
                'frequencia_geral' => $num($a['frequencia_geral']),
                'em_risco' => (bool) $a['em_risco'],
            ], $alunos),
        ]);
    }

    /** Alunos abaixo da média ou da frequência mínima em alguma disciplina (ano atual). */
    public function alunosEmRisco(Request $req): Response
    {
        $ano = Boletim::anoAtual() ?? throw HttpException::naoEncontrado('Nenhum ano letivo em andamento.');
        $sql = 'SELECT * FROM vw_alunos_em_risco WHERE escola_id = ? AND ano_letivo_id = ?';
        $params = [Context::escolaId(), $ano['id']];
        if ($req->queryInt('turma_id') !== null) {
            $sql .= ' AND turma_id = ?';
            $params[] = $req->queryInt('turma_id');
        }
        $alunos = [];
        foreach (Db::select($sql . ' ORDER BY turma, nome, disciplina', $params) as $l) {
            $alunos[$l['aluno_id']] ??= ['aluno_id' => (int) $l['aluno_id'], 'nome' => $l['nome'], 'turma' => $l['turma'], 'disciplinas' => []];
            $alunos[$l['aluno_id']]['disciplinas'][] = [
                'disciplina' => $l['disciplina'],
                'forma_avaliacao' => $l['forma_avaliacao'],
                'media_final' => $l['media_final'] !== null ? (float) $l['media_final'] : null,
                'media_aprovacao' => (float) $l['media_aprovacao'],
                'frequencia' => $l['frequencia'] !== null ? (float) $l['frequencia'] : null,
                'frequencia_minima' => (float) $l['frequencia_minima'],
            ];
        }
        return Response::data([
            'ano' => (int) $ano['ano'],
            'alunos' => array_values($alunos),
        ]);
    }
}
