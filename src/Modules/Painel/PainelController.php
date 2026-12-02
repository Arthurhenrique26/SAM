<?php

declare(strict_types=1);

namespace Sam\Modules\Painel;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Dominio\Acesso;
use Sam\Dominio\Boletim;

/** Tela inicial de cada papel, com números calculados a partir dos dados reais. */
final class PainelController
{
    public function painel(Request $req): Response
    {
        $base = [
            'papel' => Context::papel(),
            'notificacoes_nao_lidas' => Db::table('notificacoes')->where('usuario_id', Context::usuarioId())->whereNull('lida_em')->count(),
            'proximos_eventos' => $this->proximosEventos(),
        ];
        return Response::data($base + match (Context::papel()) {
            Papel::ALUNO => $this->aluno(),
            Papel::RESPONSAVEL => $this->responsavel(),
            Papel::PROFESSOR => $this->professor(),
            default => $this->equipe(),
        });
    }

    private function aluno(): array
    {
        $aluno = Acesso::alunoLogado();
        return ['aluno' => ['id' => (int) $aluno['id'], 'nome' => $aluno['nome'], 'rm' => $aluno['rm']]] + $this->resumoDoAluno((int) $aluno['id']) + [
            'aulas_hoje' => $this->aulasHoje('o.turma_id IN (SELECT turma_id FROM matriculas WHERE aluno_id = ? AND status = \'ativa\')', [(int) $aluno['id']]),
        ];
    }

    private function responsavel(): array
    {
        $filhos = [];
        foreach (Acesso::filhosIds() as $id) {
            $a = Db::table('alunos')->find($id);
            $filhos[] = ['aluno' => ['id' => $id, 'nome' => $a['nome'], 'rm' => $a['rm']]] + $this->resumoDoAluno($id);
        }
        return ['alunos' => $filhos];
    }

    private function resumoDoAluno(int $alunoId): array
    {
        $resumo = ['turma' => null, 'media_geral' => null, 'maior_media' => null, 'menor_media' => null, 'frequencia_geral' => null, 'disciplinas_em_risco' => []];
        try {
            $b = Boletim::calcular($alunoId);
            $medias = array_filter(array_column($b['disciplinas'], 'media_final', 'disciplina'), fn ($m) => $m !== null);
            $resumo = [
                'turma' => $b['turma'],
                'media_geral' => $b['resumo']['media_geral'],
                'maior_media' => $medias ? ['disciplina' => array_search(max($medias), $medias, true), 'media' => max($medias)] : null,
                'menor_media' => $medias ? ['disciplina' => array_search(min($medias), $medias, true), 'media' => min($medias)] : null,
                'frequencia_geral' => $b['resumo']['frequencia_geral'],
                'disciplinas_em_risco' => array_values(array_map(fn ($d) => $d['disciplina'], array_filter($b['disciplinas'], fn ($d) => $d['em_risco']))),
            ];
        } catch (HttpException) {
            // aluno sem matrícula no ano atual: painel sai sem números
        }

        $turmas = Acesso::turmasDoAluno($alunoId);
        $pendentes = $turmas ? Db::select(
            'SELECT at.id, at.titulo, at.prazo, d.nome AS disciplina
               FROM atividades at
               JOIN ofertas o ON o.id = at.oferta_id
               JOIN disciplinas d ON d.id = o.disciplina_id
              WHERE at.escola_id = ? AND o.turma_id IN (' . Db::marcadores($turmas) . ') AND at.aceita_entrega = 1
                AND (at.prazo IS NULL OR at.prazo >= ?)
                AND NOT EXISTS (SELECT 1 FROM entregas e WHERE e.atividade_id = at.id AND e.aluno_id = ?)
              ORDER BY at.prazo IS NULL, at.prazo
              LIMIT 10',
            [Context::escolaId(), ...$turmas, Db::agora(), $alunoId]
        ) : [];
        return $resumo + ['atividades_pendentes' => $pendentes];
    }

    private function professor(): array
    {
        $uid = Context::usuarioId();
        return [
            'ofertas' => Db::table('ofertas')->where('professor_id', $uid)->count(),
            'aulas_hoje' => $this->aulasHoje('o.professor_id = ?', [$uid]),
            'entregas_para_corrigir' => (int) Db::valor(
                'SELECT COUNT(*) FROM entregas e JOIN atividades at ON at.id = e.atividade_id JOIN ofertas o ON o.id = at.oferta_id
                  WHERE e.escola_id = ? AND o.professor_id = ? AND e.corrigido_em IS NULL',
                [Context::escolaId(), $uid]
            ),
            'aulas_sem_chamada' => Db::select(
                'SELECT au.id, au.data, t.nome AS turma, d.nome AS disciplina
                   FROM aulas au
                   JOIN ofertas o ON o.id = au.oferta_id
                   JOIN turmas t ON t.id = o.turma_id
                   JOIN disciplinas d ON d.id = o.disciplina_id
                   JOIN periodos p ON p.id = au.periodo_id AND p.fechado = 0
                  WHERE au.escola_id = ? AND o.professor_id = ? AND au.data <= ?
                    AND NOT EXISTS (SELECT 1 FROM frequencias f WHERE f.aula_id = au.id)
                  ORDER BY au.data DESC LIMIT 20',
                [Context::escolaId(), $uid, date('Y-m-d')]
            ),
        ];
    }

    private function equipe(): array
    {
        $escola = Context::escolaId();
        $ano = Boletim::anoAtual();
        $contaPapel = fn (array $papeis) => Db::table('vinculos')->whereIn('papel', $papeis)->where('status', 'ativo')->count();
        return [
            'ano_letivo' => $ano ? ['id' => (int) $ano['id'], 'ano' => (int) $ano['ano'], 'status' => $ano['status']] : null,
            'totais' => [
                'alunos_ativos' => Db::table('alunos')->where('status', 'ativo')->count(),
                'matriculas_ativas' => $ano ? Db::table('matriculas')->where('ano_letivo_id', $ano['id'])->where('status', 'ativa')->count() : 0,
                'professores' => $contaPapel([Papel::PROFESSOR]),
                'funcionarios' => $contaPapel([Papel::DIRETOR, Papel::COORDENADOR, Papel::SECRETARIA]),
                'turmas' => $ano ? Db::table('turmas')->where('ano_letivo_id', $ano['id'])->where('ativo', 1)->count() : 0,
                'cursos' => Db::table('cursos')->where('ativo', 1)->count(),
            ],
            'convites_pendentes' => Db::table('vinculos')->where('status', 'convidado')->count(),
            'solicitacoes_pendentes' => Db::table('solicitacoes')->whereIn('status', ['pendente', 'em_analise'])->where('tipo', '!=', 'suporte')->count(),
            'suporte_aberto' => Db::table('solicitacoes')->where('tipo', 'suporte')->whereIn('status', ['pendente', 'em_analise'])->count(),
            'usuarios_recentes' => Db::select(
                'SELECT u.id, u.nome, v.papel, v.status, v.created_at FROM vinculos v JOIN usuarios u ON u.id = v.usuario_id
                  WHERE v.escola_id = ? ORDER BY v.id DESC LIMIT 5',
                [$escola]
            ),
        ];
    }

    private function aulasHoje(string $filtro, array $params): array
    {
        return Db::select(
            "SELECT h.inicio, h.fim, COALESCE(h.sala, t.sala) AS sala, d.nome AS disciplina, t.nome AS turma, u.nome AS professor, o.id AS oferta_id
               FROM horarios h
               JOIN ofertas o ON o.id = h.oferta_id
               JOIN turmas t ON t.id = o.turma_id AND t.ativo = 1
               JOIN disciplinas d ON d.id = o.disciplina_id
               LEFT JOIN usuarios u ON u.id = o.professor_id
              WHERE h.escola_id = ? AND h.dia_semana = ? AND {$filtro}
              ORDER BY h.inicio",
            [Context::escolaId(), (int) date('N'), ...$params]
        );
    }

    private function proximosEventos(): array
    {
        return array_slice(\Sam\Modules\Comunicacao\EventoController::visiveis(date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59', strtotime('+30 days'))), 0, 5);
    }
}
