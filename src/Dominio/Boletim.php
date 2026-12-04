<?php

declare(strict_types=1);

namespace Sam\Dominio;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;

/**
 * Boletim do aluno. Os números (médias, frequência, situação) vêm das visões
 * vw_media_periodo, vw_boletim e vw_frequencia (migration 0006): a regra de
 * cálculo existe num lugar só, no banco. Aqui só se monta a resposta.
 * Antes a média vinha do navegador e o critério era 5 numa tela e 7 em outra.
 *
 * As regras vêm da etapa da turma: em "conceito" cada média também sai como
 * conceito (A..E); em "parecer" não há média, e o boletim traz os pareceres.
 */
final class Boletim
{
    public static function anoAtual(): ?array
    {
        return Db::table('anos_letivos')->where('status', 'em_andamento')->orderBy('ano', 'DESC')->first()
            ?? Db::table('anos_letivos')->whereRaw('status <> ?', ['encerrado'])->orderBy('ano', 'DESC')->first();
    }

    /** Matrícula do aluno no ano (a ativa; senão a mais recente). */
    public static function matricula(int $alunoId, int $anoLetivoId): ?array
    {
        return Db::table('matriculas')->where('aluno_id', $alunoId)->where('ano_letivo_id', $anoLetivoId)->where('status', 'ativa')->first()
            ?? Db::table('matriculas')->where('aluno_id', $alunoId)->where('ano_letivo_id', $anoLetivoId)->orderBy('id', 'DESC')->first();
    }

    public static function calcular(int $alunoId, ?int $anoLetivoId = null): array
    {
        $ano = $anoLetivoId
            ? Db::table('anos_letivos')->findOrFail($anoLetivoId, 'Ano letivo não encontrado.')
            : (self::anoAtual() ?? throw HttpException::naoEncontrado('Nenhum ano letivo cadastrado.'));
        $matricula = self::matricula($alunoId, (int) $ano['id'])
            ?? throw HttpException::naoEncontrado("O aluno não tem matrícula em {$ano['ano']}.");
        $turma = Db::table('turmas')->findOrFail((int) $matricula['turma_id']);
        $etapa = Etapas::daTurma((int) $turma['id']);
        $periodos = Db::table('periodos')->where('ano_letivo_id', $ano['id'])->orderBy('ordem')->get();
        $escola = Context::escolaId();

        $linhas = Db::select(
            'SELECT b.*, u.nome AS professor FROM vw_boletim b LEFT JOIN usuarios u ON u.id = b.professor_id
              WHERE b.escola_id = ? AND b.matricula_id = ? ORDER BY b.disciplina',
            [$escola, $matricula['id']]
        );
        $ofertaIds = array_column($linhas, 'oferta_id');

        $medias = [];
        $avaliacoes = [];
        if ($ofertaIds) {
            $in = Db::marcadores($ofertaIds);
            foreach (Db::select("SELECT oferta_id, periodo_id, media FROM vw_media_periodo WHERE escola_id = ? AND aluno_id = ? AND oferta_id IN ({$in})", [$escola, $alunoId, ...$ofertaIds]) as $m) {
                $medias[$m['oferta_id']][$m['periodo_id']] = (float) $m['media'];
            }
            $avaliacoes = Db::select(
                "SELECT av.id, av.oferta_id, av.periodo_id, av.titulo, av.tipo, av.peso, av.nota_maxima, av.data, n.valor, n.conceito
                   FROM avaliacoes av LEFT JOIN notas n ON n.avaliacao_id = av.id AND n.aluno_id = ?
                  WHERE av.escola_id = ? AND av.oferta_id IN ({$in}) ORDER BY av.data, av.id",
                [$alunoId, $escola, ...$ofertaIds]
            );
        }

        // Pareceres do aluno: por disciplina (oferta) e gerais da turma (oferta NULL).
        $pareceres = [];
        foreach (Db::select(
            'SELECT periodo_id, oferta_id, texto, updated_at, created_at FROM pareceres WHERE escola_id = ? AND matricula_id = ?',
            [$escola, $matricula['id']]
        ) as $p) {
            $pareceres[(int) ($p['oferta_id'] ?? 0)][(int) $p['periodo_id']] = $p['texto'];
        }

        $disciplinas = [];
        $aulas = 0;
        $faltas = 0;
        foreach ($linhas as $l) {
            $porPeriodo = [];
            foreach ($periodos as $p) {
                $porPeriodo[] = [
                    'periodo_id' => (int) $p['id'],
                    'periodo' => $p['nome'],
                    'media' => $medias[$l['oferta_id']][$p['id']] ?? null,
                    'conceito' => Etapas::conceitoDe($medias[$l['oferta_id']][$p['id']] ?? null, $etapa),
                    'parecer' => $pareceres[(int) $l['oferta_id']][(int) $p['id']] ?? null,
                    'avaliacoes' => array_values(array_map(fn ($a) => [
                        'id' => (int) $a['id'],
                        'titulo' => $a['titulo'],
                        'tipo' => $a['tipo'],
                        'peso' => (float) $a['peso'],
                        'nota_maxima' => (float) $a['nota_maxima'],
                        'data' => $a['data'],
                        'nota' => $a['valor'] !== null ? (float) $a['valor'] : null,
                        'conceito' => $a['conceito'],
                    ], array_filter($avaliacoes, fn ($a) => (int) $a['oferta_id'] === (int) $l['oferta_id'] && (int) $a['periodo_id'] === (int) $p['id']))),
                ];
            }
            $aulas += (int) $l['aulas'];
            $faltas += (int) $l['faltas'];
            $disciplinas[] = self::linha($l, $etapa) + ['periodos' => $porPeriodo];
        }

        $mediasFinais = array_filter(array_column($disciplinas, 'media_final'), fn ($m) => $m !== null);
        $final = (bool) ($linhas[0]['final'] ?? false);
        return [
            'aluno_id' => $alunoId,
            'matricula_id' => (int) $matricula['id'],
            'ano_letivo' => ['id' => (int) $ano['id'], 'ano' => (int) $ano['ano'], 'status' => $ano['status']],
            'turma' => ['id' => (int) $turma['id'], 'nome' => $turma['nome'], 'serie' => $turma['serie'], 'turno' => $turma['turno']],
            'regras' => Etapas::regras($etapa),
            'periodos' => array_map(fn ($p) => [
                'id' => (int) $p['id'],
                'nome' => $p['nome'],
                'fechado' => (bool) $p['fechado'],
                'parecer_geral' => $pareceres[0][(int) $p['id']] ?? null,
            ], $periodos),
            'disciplinas' => $disciplinas,
            'resumo' => [
                'media_geral' => $mediaGeral = ($mediasFinais ? round(array_sum($mediasFinais) / count($mediasFinais), 2) : null),
                'conceito_geral' => Etapas::conceitoDe($mediaGeral, $etapa),
                'frequencia_geral' => $aulas > 0 ? round(($aulas - $faltas) / $aulas * 100, 2) : null,
                'situacao' => self::situacaoGeral(array_column($disciplinas, 'situacao'), $final),
            ],
        ];
    }

    /** Formata uma linha de vw_boletim (com a etapa, converte a média em conceito). */
    public static function linha(array $l, ?array $etapa = null): array
    {
        $media = $l['media_final'] !== null ? (float) $l['media_final'] : null;
        return [
            'oferta_id' => (int) $l['oferta_id'],
            'disciplina' => $l['disciplina'],
            'professor' => $l['professor'] ?? null,
            'carga_horaria' => $l['carga_horaria'] !== null ? (int) $l['carga_horaria'] : null,
            'media_final' => $media,
            'conceito_final' => $etapa ? Etapas::conceitoDe($media, $etapa) : null,
            'aulas' => (int) $l['aulas'],
            'faltas' => (int) $l['faltas'],
            'faltas_justificadas' => (int) $l['faltas_justificadas'],
            'frequencia' => $l['frequencia'] !== null ? (float) $l['frequencia'] : null,
            'situacao' => $l['situacao'],
            'em_risco' => (bool) $l['em_risco'],
        ];
    }

    private static function situacaoGeral(array $situacoes, bool $final): string
    {
        if (!$final) {
            return 'cursando';
        }
        foreach (['reprovado_frequencia', 'reprovado_nota'] as $reprovacao) {
            if (in_array($reprovacao, $situacoes, true)) {
                return $reprovacao;
            }
        }
        return in_array('aprovado', $situacoes, true) ? 'aprovado' : 'sem_avaliacao';
    }

    /**
     * Encerra o ano letivo: grava o resultado de cada matrícula em cada
     * disciplina (histórico oficial) e conclui as matrículas ativas.
     */
    public static function encerrarAno(int $anoLetivoId): array
    {
        $ano = Db::table('anos_letivos')->findOrFail($anoLetivoId, 'Ano letivo não encontrado.');
        if ($ano['status'] === 'encerrado') {
            throw HttpException::regra('Este ano letivo já foi encerrado.');
        }
        $abertos = Db::table('periodos')->where('ano_letivo_id', $anoLetivoId)->where('fechado', 0)->count();
        if ($abertos > 0) {
            throw HttpException::regra("Feche todos os períodos antes de encerrar o ano ({$abertos} em aberto).", 'periodos_abertos');
        }

        return Db::transacao(function () use ($ano, $anoLetivoId) {
            $escola = Context::escolaId();
            $agora = Db::agora();
            Db::table('anos_letivos')->where('id', $anoLetivoId)->update(['status' => 'encerrado', 'encerrado_em' => $agora]);

            // Foto do boletim direto da visão (já com situação final).
            Db::executar(
                "INSERT INTO resultados_finais (escola_id, aluno_id, matricula_id, ano_letivo_id, oferta_id, ano, turma_nome, disciplina_nome,
                                                forma_avaliacao, media_final, frequencia, carga_horaria, situacao, consolidado_em)
                 SELECT b.escola_id, b.aluno_id, b.matricula_id, b.ano_letivo_id, b.oferta_id, ?, t.nome, b.disciplina,
                        b.forma_avaliacao, b.media_final, b.frequencia, b.carga_horaria, b.situacao, ?
                   FROM vw_boletim b JOIN turmas t ON t.id = b.turma_id
                  WHERE b.escola_id = ? AND b.ano_letivo_id = ? AND b.status_matricula = 'ativa'",
                [$ano['ano'], $agora, $escola, $anoLetivoId]
            );
            // Etapas por conceito: o conceito final também fica na foto do histórico.
            foreach (Db::select(
                "SELECT DISTINCT e.* FROM turmas t JOIN etapas e ON e.id = t.etapa_id
                  WHERE t.escola_id = ? AND t.ano_letivo_id = ? AND e.forma_avaliacao = 'conceito'",
                [$escola, $anoLetivoId]
            ) as $etapa) {
                $linhas = Db::select(
                    'SELECT r.id, r.media_final FROM resultados_finais r JOIN matriculas m ON m.id = r.matricula_id JOIN turmas t ON t.id = m.turma_id
                      WHERE r.escola_id = ? AND r.ano_letivo_id = ? AND t.etapa_id = ?',
                    [$escola, $anoLetivoId, $etapa['id']]
                );
                foreach ($linhas as $r) {
                    $conceito = Etapas::conceitoDe($r['media_final'] !== null ? (float) $r['media_final'] : null, $etapa);
                    Db::executar('UPDATE resultados_finais SET conceito_final = ? WHERE id = ?', [$conceito, $r['id']]);
                }
            }
            $resumo = Db::first(
                "SELECT COUNT(DISTINCT matricula_id) AS matriculas,
                        COUNT(DISTINCT CASE WHEN situacao LIKE 'reprovado%' THEN matricula_id END) AS reprovados
                   FROM resultados_finais WHERE escola_id = ? AND ano_letivo_id = ?",
                [$escola, $anoLetivoId]
            );
            Db::executar(
                "UPDATE matriculas SET status = 'concluida', data_fim = ? WHERE escola_id = ? AND ano_letivo_id = ? AND status = 'ativa'",
                [$ano['fim'], $escola, $anoLetivoId]
            );
            return [
                'matriculas' => (int) $resumo['matriculas'],
                'aprovados' => (int) $resumo['matriculas'] - (int) $resumo['reprovados'],
                'reprovados' => (int) $resumo['reprovados'],
            ];
        });
    }
}
