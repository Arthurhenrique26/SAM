<?php

declare(strict_types=1);

namespace Sam\Modules\Diario;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Dominio\Acesso;
use Sam\Dominio\Boletim;
use Sam\Dominio\Etapas;

/** Boletim, frequência detalhada, histórico e mapa de notas da turma. */
final class BoletimController
{
    public function boletim(Request $req): Response
    {
        $aluno = Acesso::alunoAlvo($req);
        $boletim = Boletim::calcular((int) $aluno['id'], $req->queryInt('ano_letivo_id'));
        $boletim['aluno'] = ['id' => (int) $aluno['id'], 'nome' => $aluno['nome'], 'rm' => $aluno['rm']];
        return Response::data($boletim);
    }

    /** Faltas aula a aula (com justificativa) + resumo por disciplina. */
    public function frequencia(Request $req): Response
    {
        $aluno = Acesso::alunoAlvo($req);
        $boletim = Boletim::calcular((int) $aluno['id'], $req->queryInt('ano_letivo_id'));
        $faltas = Db::select(
            'SELECT au.data, au.quantidade, d.nome AS disciplina, f.justificada, f.justificativa
               FROM frequencias f
               JOIN aulas au ON au.id = f.aula_id
               JOIN ofertas o ON o.id = au.oferta_id
               JOIN disciplinas d ON d.id = o.disciplina_id
              WHERE f.escola_id = ? AND f.aluno_id = ? AND f.presente = 0 AND o.turma_id = ?
              ORDER BY au.data DESC',
            [Context::escolaId(), $aluno['id'], $boletim['turma']['id']]
        );
        foreach ($faltas as &$f) {
            $f['justificada'] = (bool) $f['justificada'];
        }
        return Response::data([
            'aluno' => ['id' => (int) $aluno['id'], 'nome' => $aluno['nome']],
            'ano_letivo' => $boletim['ano_letivo'],
            'frequencia_minima' => $boletim['regras']['frequencia_minima'],
            'frequencia_geral' => $boletim['resumo']['frequencia_geral'],
            'disciplinas' => array_map(fn ($d) => [
                'disciplina' => $d['disciplina'],
                'aulas' => $d['aulas'],
                'faltas' => $d['faltas'],
                'faltas_justificadas' => $d['faltas_justificadas'],
                'frequencia' => $d['frequencia'],
            ], $boletim['disciplinas']),
            'faltas' => $faltas,
        ]);
    }

    /** Histórico escolar: anos encerrados (resultado consolidado) + ano em curso. */
    public function historico(Request $req): Response
    {
        $aluno = Acesso::alunoAlvo($req);
        $linhas = Db::select(
            'SELECT ano, turma_nome AS turma, disciplina_nome AS disciplina, forma_avaliacao, media_final, conceito_final, frequencia, carga_horaria, situacao
               FROM resultados_finais WHERE escola_id = ? AND aluno_id = ? ORDER BY ano DESC, disciplina_nome',
            [Context::escolaId(), $aluno['id']]
        );
        $anos = [];
        foreach ($linhas as $l) {
            $ano = (int) $l['ano'];
            $anos[$ano] ??= ['ano' => $ano, 'turma' => $l['turma'], 'situacao' => 'aprovado', 'disciplinas' => []];
            $l['media_final'] = $l['media_final'] !== null ? (float) $l['media_final'] : null;
            $l['frequencia'] = $l['frequencia'] !== null ? (float) $l['frequencia'] : null;
            unset($l['ano'], $l['turma']);
            $anos[$ano]['disciplinas'][] = $l;
            if (str_starts_with($l['situacao'], 'reprovado')) {
                $anos[$ano]['situacao'] = 'reprovado';
            }
        }

        $emCurso = null;
        $anoAtual = Boletim::anoAtual();
        if ($anoAtual && Boletim::matricula((int) $aluno['id'], (int) $anoAtual['id'])) {
            $b = Boletim::calcular((int) $aluno['id'], (int) $anoAtual['id']);
            $emCurso = [
                'ano' => $b['ano_letivo']['ano'],
                'turma' => $b['turma']['nome'],
                'situacao' => $b['resumo']['situacao'],
                'media_geral' => $b['resumo']['media_geral'],
                'frequencia_geral' => $b['resumo']['frequencia_geral'],
            ];
        }
        return Response::data([
            'aluno' => ['id' => (int) $aluno['id'], 'nome' => $aluno['nome'], 'rm' => $aluno['rm']],
            'em_curso' => $emCurso,
            'anos' => array_values($anos),
        ]);
    }

    /** Mapa da oferta para o professor: médias por período, frequência e situação de cada aluno (via visões). */
    public function mapaDaOferta(Request $req): Response
    {
        $oferta = Acesso::ofertaParaLeitura($req->id());
        $ano = Diario::anoDaOferta($oferta);
        $periodos = Db::table('periodos')->where('ano_letivo_id', $ano['id'])->orderBy('ordem')->get();
        $escola = Context::escolaId();
        $etapa = Etapas::daTurma((int) $oferta['turma_id']);

        $linhas = Db::select(
            "SELECT b.*, a.nome FROM vw_boletim b JOIN alunos a ON a.id = b.aluno_id
              WHERE b.escola_id = ? AND b.oferta_id = ? AND b.status_matricula = 'ativa' ORDER BY a.nome",
            [$escola, $oferta['id']]
        );
        $medias = [];
        foreach (Db::select('SELECT aluno_id, periodo_id, media FROM vw_media_periodo WHERE escola_id = ? AND oferta_id = ?', [$escola, $oferta['id']]) as $m) {
            $medias[$m['aluno_id']][$m['periodo_id']] = (float) $m['media'];
        }
        return Response::data([
            'regras' => Etapas::regras($etapa),
            'periodos' => array_map(fn ($p) => ['id' => (int) $p['id'], 'nome' => $p['nome'], 'fechado' => (bool) $p['fechado']], $periodos),
            'alunos' => array_map(fn ($l) => ['aluno_id' => (int) $l['aluno_id'], 'nome' => $l['nome']]
                + Boletim::linha($l, $etapa)
                + ['periodos' => array_map(fn ($p) => [
                    'periodo_id' => (int) $p['id'],
                    'media' => $medias[$l['aluno_id']][$p['id']] ?? null,
                    'conceito' => Etapas::conceitoDe($medias[$l['aluno_id']][$p['id']] ?? null, $etapa),
                ], $periodos)], $linhas),
        ]);
    }
}
