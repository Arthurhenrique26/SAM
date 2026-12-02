<?php

declare(strict_types=1);

namespace Sam\Dominio;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;

/**
 * Regras de acesso por recurso (policies), aplicadas depois do papel:
 * - equipe (direção, coordenação, secretaria) vê tudo da escola;
 * - professor vê as próprias ofertas e os alunos das turmas onde dá aula;
 * - aluno vê só os próprios dados e as turmas em que está matriculado;
 * - responsável vê só os dados dos alunos vinculados a ele.
 * Todas as consultas já estão limitadas à escola do token.
 */
final class Acesso
{
    /** Registro de aluno do usuário logado (papel aluno). */
    public static function alunoLogado(): array
    {
        return Db::table('alunos')->where('usuario_id', Context::usuarioId())->first()
            ?? throw HttpException::proibido('Seu usuário não está ligado a um cadastro de aluno.');
    }

    /** IDs dos alunos vinculados ao responsável logado (só vínculos pedagógicos veem notas e frequência). */
    public static function filhosIds(): array
    {
        return array_map('intval', array_column(Db::select(
            'SELECT ar.aluno_id FROM aluno_responsavel ar
               JOIN responsaveis r ON r.id = ar.responsavel_id
              WHERE r.escola_id = ? AND r.usuario_id = ? AND ar.pedagogico = 1',
            [Context::escolaId(), Context::usuarioId()]
        ), 'aluno_id'));
    }

    /** IDs das turmas em que o aluno tem matrícula ativa. */
    public static function turmasDoAluno(int $alunoId, bool $somenteAtivas = true): array
    {
        $q = Db::table('matriculas')->where('aluno_id', $alunoId);
        if ($somenteAtivas) {
            $q->where('status', 'ativa');
        }
        return array_map('intval', $q->pluck('turma_id'));
    }

    /** IDs das ofertas do professor logado. */
    public static function ofertasDoProfessor(): array
    {
        return array_map('intval', Db::table('ofertas')->where('professor_id', Context::usuarioId())->pluck('id'));
    }

    public static function podeVerAluno(int $alunoId): bool
    {
        if (Context::e(...Papel::EQUIPE)) {
            return true;
        }
        return match (Context::papel()) {
            Papel::ALUNO => (int) (Db::table('alunos')->where('usuario_id', Context::usuarioId())->first()['id'] ?? 0) === $alunoId,
            Papel::RESPONSAVEL => in_array($alunoId, self::filhosIds(), true),
            Papel::PROFESSOR => (bool) Db::valor(
                // Só alunos atuais da turma (ou do ano encerrado há pouco, para fechamento e documentos).
                "SELECT 1 FROM matriculas m JOIN ofertas o ON o.turma_id = m.turma_id JOIN anos_letivos al ON al.id = m.ano_letivo_id
                  WHERE m.escola_id = ? AND m.aluno_id = ? AND o.professor_id = ?
                    AND (m.status = 'ativa' OR (m.status = 'concluida' AND al.encerrado_em >= NOW() - INTERVAL 180 DAY)) LIMIT 1",
                [Context::escolaId(), $alunoId, Context::usuarioId()]
            ),
            default => false,
        };
    }

    /** Busca o aluno na escola e confere se o usuário pode vê-lo. */
    public static function aluno(int $alunoId): array
    {
        $aluno = Db::table('alunos')->findOrFail($alunoId, 'Aluno não encontrado.');
        if (!self::podeVerAluno($alunoId)) {
            throw HttpException::proibido('Você não tem acesso a este aluno.');
        }
        return $aluno;
    }

    /**
     * Para telas "do aluno" (boletim, frequência, atividades): o aluno vê a si
     * mesmo; o responsável informa ?aluno_id= (ou é usado o único filho);
     * equipe e professor informam ?aluno_id=.
     */
    public static function alunoAlvo(Request $req): array
    {
        $informado = $req->queryInt('aluno_id');
        if (Context::e(Papel::ALUNO)) {
            $proprio = self::alunoLogado();
            if ($informado !== null && $informado !== (int) $proprio['id']) {
                throw HttpException::proibido('Você só pode consultar os próprios dados.');
            }
            return $proprio;
        }
        if (Context::e(Papel::RESPONSAVEL) && $informado === null) {
            $filhos = self::filhosIds();
            if (count($filhos) !== 1) {
                throw HttpException::invalido(['aluno_id' => ['Informe qual aluno deseja consultar.']]);
            }
            $informado = $filhos[0];
        }
        if ($informado === null) {
            throw HttpException::invalido(['aluno_id' => ['Informe o aluno.']]);
        }
        return self::aluno($informado);
    }

    public static function podeVerOferta(array $oferta): bool
    {
        if (Context::e(...Papel::EQUIPE) || (int) $oferta['professor_id'] === Context::usuarioId()) {
            return true;
        }
        $turma = (int) $oferta['turma_id'];
        return match (Context::papel()) {
            Papel::ALUNO => in_array($turma, self::turmasDoAluno((int) self::alunoLogado()['id']), true),
            Papel::RESPONSAVEL => (bool) array_filter(self::filhosIds(), fn ($id) => in_array($turma, self::turmasDoAluno($id), true)),
            default => false,
        };
    }

    public static function ofertaParaLeitura(int $ofertaId): array
    {
        $oferta = Db::table('ofertas')->findOrFail($ofertaId, 'Oferta (turma/disciplina) não encontrada.');
        if (!self::podeVerOferta($oferta)) {
            throw HttpException::proibido('Você não tem acesso a esta turma/disciplina.');
        }
        return $oferta;
    }

    /** Diário (aulas, chamada, notas, atividades): professor da oferta ou direção/coordenação. */
    public static function ofertaParaEscrita(int $ofertaId): array
    {
        $oferta = Db::table('ofertas')->findOrFail($ofertaId, 'Oferta (turma/disciplina) não encontrada.');
        if (!Context::e(...Papel::GESTAO) && (int) $oferta['professor_id'] !== Context::usuarioId()) {
            throw HttpException::proibido('Apenas o professor desta disciplina ou a coordenação pode alterar o diário.');
        }
        return $oferta;
    }

    /** Turmas que o usuário logado enxerga (equipe: todas). */
    public static function turmasVisiveis(): array
    {
        return match (Context::papel()) {
            Papel::PROFESSOR => array_values(array_unique(array_map('intval', Db::table('ofertas')->where('professor_id', Context::usuarioId())->pluck('turma_id')))),
            Papel::ALUNO => self::turmasDoAluno((int) self::alunoLogado()['id']),
            Papel::RESPONSAVEL => array_values(array_unique(array_merge([], ...array_map(fn ($id) => self::turmasDoAluno($id), self::filhosIds())))),
            default => array_map('intval', Db::table('turmas')->pluck('id')),
        };
    }

    public static function podeVerTurma(int $turmaId): bool
    {
        if (Context::e(...Papel::EQUIPE)) {
            return true;
        }
        return match (Context::papel()) {
            Papel::PROFESSOR => Db::table('ofertas')->where('turma_id', $turmaId)->where('professor_id', Context::usuarioId())->exists(),
            Papel::ALUNO => in_array($turmaId, self::turmasDoAluno((int) self::alunoLogado()['id']), true),
            Papel::RESPONSAVEL => (bool) array_filter(self::filhosIds(), fn ($id) => in_array($turmaId, self::turmasDoAluno($id), true)),
            default => false,
        };
    }

    public static function turma(int $turmaId): array
    {
        $turma = Db::table('turmas')->findOrFail($turmaId, 'Turma não encontrada.');
        if (!self::podeVerTurma($turmaId)) {
            throw HttpException::proibido('Você não tem acesso a esta turma.');
        }
        return $turma;
    }

    /** Alunos com matrícula ativa na turma: [aluno_id => nome]. */
    public static function alunosAtivosDaTurma(int $turmaId): array
    {
        $linhas = Db::select(
            "SELECT a.id, a.nome FROM matriculas m JOIN alunos a ON a.id = m.aluno_id
              WHERE m.escola_id = ? AND m.turma_id = ? AND m.status = 'ativa'
              ORDER BY a.nome",
            [Context::escolaId(), $turmaId]
        );
        return array_column($linhas, 'nome', 'id');
    }

    /** Garante que um ID enviado pelo cliente existe nesta escola (evita referência a outro tenant). */
    public static function exigirNaEscola(string $tabela, ?int $id, string $campo): ?array
    {
        if ($id === null) {
            return null;
        }
        return Db::table($tabela)->find($id) ?? throw HttpException::invalido([$campo => ['Registro não encontrado nesta escola.']]);
    }

    /** Usuário com vínculo ativo nesta escola, opcionalmente com um dos papéis. */
    public static function exigirMembro(int $usuarioId, string $campo, array $papeis = []): array
    {
        $q = Db::table('vinculos')->where('usuario_id', $usuarioId)->where('status', 'ativo');
        if ($papeis) {
            $q->whereIn('papel', $papeis);
        }
        return $q->first() ?? throw HttpException::invalido([$campo => ['Usuário não encontrado nesta escola' . ($papeis ? ' com o papel exigido' : '') . '.']]);
    }
}
