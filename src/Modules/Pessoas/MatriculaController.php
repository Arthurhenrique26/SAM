<?php

declare(strict_types=1);

namespace Sam\Modules\Pessoas;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;

/**
 * Matrícula = aluno numa turma num ano letivo. Regras:
 * - uma matrícula ativa por aluno por ano letivo;
 * - não matricula em ano encerrado, turma inativa ou lotada;
 * - transferência interna encerra a matrícula atual e abre outra no mesmo ano.
 */
final class MatriculaController
{
    public function listar(Request $req): Response
    {
        $where = ['m.escola_id = ?'];
        $params = [Context::escolaId()];
        foreach (['ano_letivo_id', 'turma_id', 'aluno_id'] as $filtro) {
            if ($req->queryInt($filtro) !== null) {
                $where[] = "m.{$filtro} = ?";
                $params[] = $req->queryInt($filtro);
            }
        }
        if ($req->query('status')) {
            $where[] = 'm.status = ?';
            $params[] = $req->query('status');
        }
        return Response::data($this->consulta(implode(' AND ', $where), $params));
    }

    public function doAluno(Request $req): Response
    {
        $aluno = Acesso::aluno($req->id());
        return Response::data($this->consulta('m.escola_id = ? AND m.aluno_id = ?', [Context::escolaId(), $aluno['id']]));
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'aluno_id' => 'required|int',
            'turma_id' => 'required|int',
            'data_inicio' => 'date',
        ]);
        $id = Db::transacao(fn () => self::matricular($d['aluno_id'], $d['turma_id'], $d['data_inicio'] ?? date('Y-m-d')));
        return Response::criado($this->consulta('m.escola_id = ? AND m.id = ?', [Context::escolaId(), $id])[0]);
    }

    public static function matricular(int $alunoId, int $turmaId, string $dataInicio, ?string $observacao = null): int
    {
        $aluno = Acesso::exigirNaEscola('alunos', $alunoId, 'aluno_id');
        $turma = Acesso::exigirNaEscola('turmas', $turmaId, 'turma_id');
        if ($aluno['status'] !== 'ativo') {
            throw HttpException::regra("O aluno está com status \"{$aluno['status']}\" e não pode ser matriculado.");
        }
        if (!(int) $turma['ativo']) {
            throw HttpException::regra('A turma está inativa.');
        }
        $ano = Db::table('anos_letivos')->find((int) $turma['ano_letivo_id']);
        if ($ano['status'] === 'encerrado') {
            throw HttpException::regra('O ano letivo desta turma já foi encerrado.');
        }
        $ativa = Db::table('matriculas')->where('aluno_id', $alunoId)->where('ano_letivo_id', $ano['id'])->where('status', 'ativa')->first();
        if ($ativa) {
            throw HttpException::conflito('O aluno já tem matrícula ativa neste ano letivo. Use a transferência de turma.', ['matricula_id' => (int) $ativa['id']]);
        }
        if ($turma['capacidade'] !== null) {
            $ocupadas = Db::table('matriculas')->where('turma_id', $turmaId)->where('status', 'ativa')->count();
            if ($ocupadas >= (int) $turma['capacidade']) {
                throw HttpException::regra("A turma está lotada ({$ocupadas}/{$turma['capacidade']}).", 'turma_lotada');
            }
        }
        $id = Db::table('matriculas')->insert([
            'aluno_id' => $alunoId,
            'turma_id' => $turmaId,
            'ano_letivo_id' => $ano['id'],
            'status' => 'ativa',
            'data_inicio' => $dataInicio,
            'observacao' => $observacao,
            'created_at' => Db::agora(),
        ]);
        return $id;
    }

    /** Troca de turma dentro do mesmo ano letivo. */
    public function transferir(Request $req): Response
    {
        $matricula = Db::table('matriculas')->findOrFail($req->id(), 'Matrícula não encontrada.');
        $d = Validator::validar($req->all(), [
            'turma_id' => 'required|int',
            'data' => 'date',
        ]);
        if ($matricula['status'] !== 'ativa') {
            throw HttpException::regra('Só é possível transferir uma matrícula ativa.');
        }
        $destino = Acesso::exigirNaEscola('turmas', $d['turma_id'], 'turma_id');
        if ((int) $destino['ano_letivo_id'] !== (int) $matricula['ano_letivo_id']) {
            throw HttpException::regra('A turma de destino é de outro ano letivo. Use a rematrícula.');
        }
        if ((int) $destino['id'] === (int) $matricula['turma_id']) {
            throw HttpException::regra('O aluno já está nesta turma.');
        }
        $data = $d['data'] ?? date('Y-m-d');
        $novaId = Db::transacao(function () use ($matricula, $destino, $data) {
            Db::table('matriculas')->where('id', $matricula['id'])->update(['status' => 'transferida', 'data_fim' => $data, 'observacao' => 'Transferência interna']);
            return self::matricular((int) $matricula['aluno_id'], (int) $destino['id'], $data, 'Transferida da matrícula #' . $matricula['id']);
        });
        return Response::criado($this->consulta('m.escola_id = ? AND m.id = ?', [Context::escolaId(), $novaId])[0]);
    }

    /** Trancamento, cancelamento ou saída da escola (transferência externa). */
    public function encerrar(Request $req): Response
    {
        $matricula = Db::table('matriculas')->findOrFail($req->id(), 'Matrícula não encontrada.');
        $d = Validator::validar($req->all(), [
            'status' => 'required|in:trancada,cancelada,transferida',
            'data_fim' => 'date',
            'observacao' => 'nullable|string|max:255',
        ]);
        if ($matricula['status'] !== 'ativa') {
            throw HttpException::regra('A matrícula não está ativa.');
        }
        Db::transacao(function () use ($matricula, $d) {
            Db::table('matriculas')->where('id', $matricula['id'])->update([
                'status' => $d['status'],
                'data_fim' => $d['data_fim'] ?? date('Y-m-d'),
                'observacao' => $d['observacao'] ?? null,
            ]);
            if ($d['status'] === 'transferida') {
                Db::table('alunos')->where('id', $matricula['aluno_id'])->update(['status' => 'transferido']);
            }
        });
        return Response::data($this->consulta('m.escola_id = ? AND m.id = ?', [Context::escolaId(), $matricula['id']])[0]);
    }

    private function consulta(string $where, array $params): array
    {
        return Db::select(
            "SELECT m.id, m.aluno_id, a.nome AS aluno, a.rm, m.turma_id, t.nome AS turma, m.ano_letivo_id, al.ano,
                    m.status, m.data_inicio, m.data_fim, m.observacao
               FROM matriculas m
               JOIN alunos a ON a.id = m.aluno_id
               JOIN turmas t ON t.id = m.turma_id
               JOIN anos_letivos al ON al.id = m.ano_letivo_id
              WHERE {$where}
              ORDER BY al.ano DESC, a.nome",
            $params
        );
    }
}
