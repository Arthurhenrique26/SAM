<?php

declare(strict_types=1);

namespace Sam\Modules\Academico;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;

/**
 * Turmas, ofertas (disciplina + professor na turma) e grade horária.
 * Corrige: turma com "aluno_id" (agora alunos entram por matrícula),
 * professor que via todas as matérias da escola e cronograma global.
 */
final class TurmaController
{
    private const DIAS = [1 => 'segunda', 2 => 'terça', 3 => 'quarta', 4 => 'quinta', 5 => 'sexta', 6 => 'sábado', 7 => 'domingo'];

    public function listar(Request $req): Response
    {
        $q = Db::table('turmas')->busca($req->query('busca'), 'nome', 'serie')->orderBy('nome');
        if ($req->queryInt('ano_letivo_id') !== null) {
            $q->where('ano_letivo_id', $req->queryInt('ano_letivo_id'));
        }
        if ($req->queryInt('curso_id') !== null) {
            $q->where('curso_id', $req->queryInt('curso_id'));
        }
        if (!Context::e(...Papel::EQUIPE)) {
            $q->whereIn('id', $this->turmasVisiveis());
        }
        [$itens, $meta] = $q->paginar($req, 50);

        $ids = array_column($itens, 'id');
        $contagem = $ids ? array_column(Db::select(
            "SELECT turma_id, COUNT(*) AS total FROM matriculas WHERE escola_id = ? AND status = 'ativa' AND turma_id IN (" . Db::marcadores($ids) . ') GROUP BY turma_id',
            [Context::escolaId(), ...$ids]
        ), 'total', 'turma_id') : [];
        foreach ($itens as &$t) {
            $t['alunos_ativos'] = (int) ($contagem[$t['id']] ?? 0);
        }
        return Response::data(Saida::lista($itens, ['ativo']), 200, $meta);
    }

    public function mostrar(Request $req): Response
    {
        $turma = Saida::item(Acesso::turma($req->id()), ['ativo']);
        $turma['ano_letivo'] = Db::table('anos_letivos')->select('id', 'ano', 'status')->find((int) $turma['ano_letivo_id']);
        $turma['curso'] = $turma['curso_id'] ? Db::table('cursos')->select('id', 'nome')->find((int) $turma['curso_id']) : null;
        $turma['ofertas'] = $this->ofertasDaTurma((int) $turma['id']);
        $turma['alunos_ativos'] = count(Acesso::alunosAtivosDaTurma((int) $turma['id']));
        return Response::data($turma);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'ano_letivo_id' => 'required|int',
            'etapa_id' => 'required|int',
            'curso_id' => 'nullable|int',
            'nome' => 'required|string|max:60',
            'serie' => 'nullable|string|max:30',
            'turno' => 'required|in:manha,tarde,noite,integral',
            'sala' => 'nullable|string|max:50',
            'capacidade' => 'nullable|int|min:1|max:1000',
        ]);
        $ano = Acesso::exigirNaEscola('anos_letivos', $d['ano_letivo_id'], 'ano_letivo_id');
        if ($ano['status'] === 'encerrado') {
            throw HttpException::regra('Não é possível criar turma em ano letivo encerrado.');
        }
        Acesso::exigirNaEscola('cursos', $d['curso_id'] ?? null, 'curso_id');
        $this->exigirEtapaAtiva($d['etapa_id']);
        $id = Db::table('turmas')->insert($d + ['created_at' => Db::agora()]);
        Auditoria::registrar('criar', 'turma', $id, null, $d);
        $req->params['id'] = (string) $id;
        return $this->mostrar($req)->comStatus(201);
    }

    public function atualizar(Request $req): Response
    {
        $turma = Db::table('turmas')->findOrFail($req->id(), 'Turma não encontrada.');
        $d = Validator::validar($req->all(), [
            'etapa_id' => 'int',
            'curso_id' => 'nullable|int',
            'nome' => 'string|max:60',
            'serie' => 'nullable|string|max:30',
            'turno' => 'in:manha,tarde,noite,integral',
            'sala' => 'nullable|string|max:50',
            'capacidade' => 'nullable|int|min:1|max:1000',
            'ativo' => 'bool',
        ]);
        if (array_key_exists('curso_id', $d)) {
            Acesso::exigirNaEscola('cursos', $d['curso_id'], 'curso_id');
        }
        if (isset($d['etapa_id']) && (int) $d['etapa_id'] !== (int) $turma['etapa_id']) {
            $this->exigirEtapaAtiva($d['etapa_id']);
            $temRegistros = Db::valor(
                'SELECT 1 FROM avaliacoes a JOIN ofertas o ON o.id = a.oferta_id WHERE o.escola_id = ? AND o.turma_id = ?
                 UNION SELECT 1 FROM pareceres p JOIN matriculas m ON m.id = p.matricula_id WHERE p.escola_id = ? AND m.turma_id = ? LIMIT 1',
                [Context::escolaId(), $turma['id'], Context::escolaId(), $turma['id']]
            );
            if ($temRegistros) {
                throw HttpException::regra('A turma já tem avaliações ou pareceres: a etapa não pode mais ser trocada.', 'etapa_em_uso');
            }
        }
        Db::table('turmas')->where('id', $turma['id'])->update($d);
        Auditoria::registrar('atualizar', 'turma', (int) $turma['id'], $turma, $d);
        return $this->mostrar($req);
    }

    private function exigirEtapaAtiva(int $etapaId): void
    {
        $etapa = Acesso::exigirNaEscola('etapas', $etapaId, 'etapa_id');
        if (!(int) $etapa['ativo']) {
            throw HttpException::invalido(['etapa_id' => ['Esta etapa está desativada.']]);
        }
    }

    public function remover(Request $req): Response
    {
        $turma = Db::table('turmas')->findOrFail($req->id(), 'Turma não encontrada.');
        if (Db::table('matriculas')->where('turma_id', $turma['id'])->exists()) {
            throw HttpException::conflito('A turma tem matrículas e não pode ser removida. Desative-a (ativo = false).');
        }
        Db::table('turmas')->where('id', $turma['id'])->delete();
        Auditoria::registrar('remover', 'turma', (int) $turma['id'], $turma);
        return Response::vazio();
    }

    public function alunos(Request $req): Response
    {
        $turma = Acesso::turma($req->id());
        return Response::data(Db::select(
            "SELECT a.id, a.nome, a.nome_social, a.rm, a.usuario_id, m.id AS matricula_id, m.data_inicio
               FROM matriculas m JOIN alunos a ON a.id = m.aluno_id
              WHERE m.escola_id = ? AND m.turma_id = ? AND m.status = 'ativa'
              ORDER BY a.nome",
            [Context::escolaId(), $turma['id']]
        ));
    }

    public function ofertas(Request $req): Response
    {
        $turma = Acesso::turma($req->id());
        return Response::data($this->ofertasDaTurma((int) $turma['id']));
    }

    public function criarOferta(Request $req): Response
    {
        $turma = Db::table('turmas')->findOrFail($req->id(), 'Turma não encontrada.');
        $d = Validator::validar($req->all(), [
            'disciplina_id' => 'required|int',
            'professor_id' => 'nullable|int',
            'carga_horaria' => 'nullable|int|min:0|max:5000',
        ]);
        Acesso::exigirNaEscola('disciplinas', $d['disciplina_id'], 'disciplina_id');
        if (!empty($d['professor_id'])) {
            Acesso::exigirMembro($d['professor_id'], 'professor_id', Papel::DOCENTES);
        }
        $id = Db::table('ofertas')->insert($d + ['turma_id' => $turma['id'], 'created_at' => Db::agora()]);
        Auditoria::registrar('criar', 'oferta', $id, null, $d + ['turma_id' => $turma['id']]);
        return Response::criado($this->detalheOferta($id));
    }

    public function listarOfertas(Request $req): Response
    {
        $where = ['o.escola_id = ?'];
        $params = [Context::escolaId()];

        if (Context::e(Papel::PROFESSOR)) {
            $where[] = 'o.professor_id = ?';
            $params[] = Context::usuarioId();
        } elseif (Context::e(Papel::ALUNO, Papel::RESPONSAVEL)) {
            $turmas = $this->turmasVisiveis();
            $where[] = $turmas ? 'o.turma_id IN (' . Db::marcadores($turmas) . ')' : '1 = 0';
            array_push($params, ...$turmas);
        } else {
            if ($req->queryInt('professor_id') !== null) {
                $where[] = 'o.professor_id = ?';
                $params[] = $req->queryInt('professor_id');
            }
            if ($req->query('minhas')) {
                $where[] = 'o.professor_id = ?';
                $params[] = Context::usuarioId();
            }
        }
        if ($req->queryInt('turma_id') !== null) {
            $where[] = 'o.turma_id = ?';
            $params[] = $req->queryInt('turma_id');
        }
        if ($req->queryInt('ano_letivo_id') !== null) {
            $where[] = 't.ano_letivo_id = ?';
            $params[] = $req->queryInt('ano_letivo_id');
        }
        return Response::data(Db::select(
            'SELECT o.id, o.turma_id, t.nome AS turma, t.ano_letivo_id, o.disciplina_id, d.nome AS disciplina,
                    o.professor_id, u.nome AS professor, o.carga_horaria
               FROM ofertas o
               JOIN turmas t ON t.id = o.turma_id
               JOIN disciplinas d ON d.id = o.disciplina_id
               LEFT JOIN usuarios u ON u.id = o.professor_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY t.nome, d.nome',
            $params
        ));
    }

    public function mostrarOferta(Request $req): Response
    {
        Acesso::ofertaParaLeitura($req->id());
        return Response::data($this->detalheOferta($req->id()));
    }

    public function atualizarOferta(Request $req): Response
    {
        $oferta = Db::table('ofertas')->findOrFail($req->id(), 'Oferta não encontrada.');
        $d = Validator::validar($req->all(), [
            'professor_id' => 'nullable|int',
            'carga_horaria' => 'nullable|int|min:0|max:5000',
        ]);
        if (!empty($d['professor_id'])) {
            Acesso::exigirMembro($d['professor_id'], 'professor_id', Papel::DOCENTES);
        }
        Db::table('ofertas')->where('id', $oferta['id'])->update($d);
        Auditoria::registrar('atualizar', 'oferta', (int) $oferta['id'], $oferta, $d);
        return Response::data($this->detalheOferta((int) $oferta['id']));
    }

    public function removerOferta(Request $req): Response
    {
        $oferta = Db::table('ofertas')->findOrFail($req->id(), 'Oferta não encontrada.');
        if (Db::table('aulas')->where('oferta_id', $oferta['id'])->exists() || Db::table('avaliacoes')->where('oferta_id', $oferta['id'])->exists()) {
            throw HttpException::conflito('Esta disciplina já tem aulas ou avaliações registradas e não pode ser removida da turma.');
        }
        Db::table('ofertas')->where('id', $oferta['id'])->delete();
        Auditoria::registrar('remover', 'oferta', (int) $oferta['id'], $oferta);
        return Response::vazio();
    }

    public function horarios(Request $req): Response
    {
        Acesso::ofertaParaLeitura($req->id());
        return Response::data(Saida::lista(Db::table('horarios')->where('oferta_id', $req->id())->orderBy('dia_semana')->orderBy('inicio')->get()));
    }

    public function criarHorario(Request $req): Response
    {
        $oferta = Db::table('ofertas')->findOrFail($req->id(), 'Oferta não encontrada.');
        $d = Validator::validar($req->all(), [
            'dia_semana' => 'required|int|min:1|max:7',
            'inicio' => 'required|time',
            'fim' => 'required|time',
            'sala' => 'nullable|string|max:50',
        ]);
        if ($d['inicio'] >= $d['fim']) {
            throw HttpException::invalido(['fim' => ['O fim deve ser depois do início.']]);
        }
        $conflitoTurma = Db::first(
            'SELECT d.nome FROM horarios h JOIN ofertas o ON o.id = h.oferta_id JOIN disciplinas d ON d.id = o.disciplina_id
              WHERE h.escola_id = ? AND o.turma_id = ? AND h.dia_semana = ? AND h.inicio < ? AND h.fim > ? LIMIT 1',
            [Context::escolaId(), $oferta['turma_id'], $d['dia_semana'], $d['fim'], $d['inicio']]
        );
        if ($conflitoTurma) {
            throw HttpException::regra("A turma já tem aula de {$conflitoTurma['nome']} nesse horário.", 'conflito_horario');
        }
        if ($oferta['professor_id']) {
            $conflitoProf = Db::first(
                'SELECT t.nome FROM horarios h JOIN ofertas o ON o.id = h.oferta_id JOIN turmas t ON t.id = o.turma_id
                  WHERE h.escola_id = ? AND o.professor_id = ? AND h.dia_semana = ? AND h.inicio < ? AND h.fim > ? LIMIT 1',
                [Context::escolaId(), $oferta['professor_id'], $d['dia_semana'], $d['fim'], $d['inicio']]
            );
            if ($conflitoProf) {
                throw HttpException::regra("O professor já dá aula na turma {$conflitoProf['nome']} nesse horário.", 'conflito_horario');
            }
        }
        $id = Db::table('horarios')->insert($d + ['oferta_id' => $oferta['id']]);
        return Response::criado(Saida::item(Db::table('horarios')->find($id)));
    }

    public function removerHorario(Request $req): Response
    {
        Db::table('horarios')->findOrFail($req->id(), 'Horário não encontrado.');
        Db::table('horarios')->where('id', $req->id())->delete();
        return Response::vazio();
    }

    /**
     * Grade semanal: aluno vê a da própria turma, responsável a do filho,
     * professor a dele; equipe informa ?turma_id= ou ?professor_id=.
     */
    public function grade(Request $req): Response
    {
        $where = ['h.escola_id = ?'];
        $params = [Context::escolaId()];
        if (Context::e(Papel::ALUNO, Papel::RESPONSAVEL)) {
            $aluno = Acesso::alunoAlvo($req);
            $turmas = Acesso::turmasDoAluno((int) $aluno['id']);
            $where[] = $turmas ? 'o.turma_id IN (' . Db::marcadores($turmas) . ')' : '1 = 0';
            array_push($params, ...$turmas);
        } elseif (Context::e(Papel::PROFESSOR) || ($req->queryInt('turma_id') === null && $req->queryInt('professor_id') === null)) {
            $where[] = 'o.professor_id = ?';
            $params[] = Context::e(Papel::PROFESSOR) ? Context::usuarioId() : ($req->queryInt('professor_id') ?? Context::usuarioId());
        } else {
            if ($req->queryInt('turma_id') !== null) {
                $where[] = 'o.turma_id = ?';
                $params[] = $req->queryInt('turma_id');
            }
            if ($req->queryInt('professor_id') !== null) {
                $where[] = 'o.professor_id = ?';
                $params[] = $req->queryInt('professor_id');
            }
        }
        $linhas = Db::select(
            'SELECT h.id, h.dia_semana, h.inicio, h.fim, COALESCE(h.sala, t.sala) AS sala, h.oferta_id,
                    d.nome AS disciplina, t.id AS turma_id, t.nome AS turma, u.nome AS professor
               FROM horarios h
               JOIN ofertas o ON o.id = h.oferta_id
               JOIN turmas t ON t.id = o.turma_id
               JOIN disciplinas d ON d.id = o.disciplina_id
               LEFT JOIN usuarios u ON u.id = o.professor_id
              WHERE ' . implode(' AND ', $where) . " AND t.ativo = 1
              ORDER BY h.dia_semana, h.inicio",
            $params
        );
        foreach ($linhas as &$l) {
            $l['dia'] = self::DIAS[(int) $l['dia_semana']];
        }
        return Response::data($linhas);
    }

    private function turmasVisiveis(): array
    {
        return Acesso::turmasVisiveis();
    }

    private function ofertasDaTurma(int $turmaId): array
    {
        return Db::select(
            'SELECT o.id, o.disciplina_id, d.nome AS disciplina, o.professor_id, u.nome AS professor, o.carga_horaria
               FROM ofertas o JOIN disciplinas d ON d.id = o.disciplina_id LEFT JOIN usuarios u ON u.id = o.professor_id
              WHERE o.escola_id = ? AND o.turma_id = ?
              ORDER BY d.nome',
            [Context::escolaId(), $turmaId]
        );
    }

    private function detalheOferta(int $id): array
    {
        return Db::first(
            'SELECT o.id, o.turma_id, t.nome AS turma, t.ano_letivo_id, o.disciplina_id, d.nome AS disciplina,
                    o.professor_id, u.nome AS professor, o.carga_horaria
               FROM ofertas o
               JOIN turmas t ON t.id = o.turma_id
               JOIN disciplinas d ON d.id = o.disciplina_id
               LEFT JOIN usuarios u ON u.id = o.professor_id
              WHERE o.escola_id = ? AND o.id = ?',
            [Context::escolaId(), $id]
        ) ?? throw HttpException::naoEncontrado('Oferta não encontrada.');
    }
}
