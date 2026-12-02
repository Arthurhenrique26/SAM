<?php

declare(strict_types=1);

namespace Sam\Modules\Comunicacao;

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
 * Calendário escolar (escola/turma) e agenda pessoal no mesmo lugar.
 * Antes o calendário do diretor salvava só no localStorage do navegador.
 */
final class EventoController
{
    public function listar(Request $req): Response
    {
        $inicio = $req->query('inicio') ?? date('Y-m-01');
        $fim = $req->query('fim') ?? date('Y-m-t');
        Validator::validar(['inicio' => $inicio, 'fim' => $fim], ['inicio' => 'date', 'fim' => 'date']);
        return Response::data(self::visiveis("{$inicio} 00:00:00", "{$fim} 23:59:59"));
    }

    /** Eventos da escola, das turmas visíveis e os pessoais do usuário no intervalo. */
    public static function visiveis(string $de, string $ate): array
    {
        $turmas = Acesso::turmasVisiveis();
        $sql = "SELECT e.id, e.titulo, e.descricao, e.tipo, e.escopo, e.turma_id, t.nome AS turma, e.inicio, e.fim, e.dia_inteiro, e.criado_por
                  FROM eventos e LEFT JOIN turmas t ON t.id = e.turma_id
                 WHERE e.escola_id = ? AND e.inicio <= ? AND COALESCE(e.fim, e.inicio) >= ?
                   AND (e.escopo = 'escola' OR (e.escopo = 'pessoal' AND e.usuario_id = ?)";
        $params = [Context::escolaId(), $ate, $de, Context::usuarioId()];
        if ($turmas) {
            $sql .= " OR (e.escopo = 'turma' AND e.turma_id IN (" . Db::marcadores($turmas) . '))';
            array_push($params, ...$turmas);
        }
        $sql .= ') ORDER BY e.inicio';
        return Saida::lista(Db::select($sql, $params), ['dia_inteiro']);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'titulo' => 'required|string|min:2|max:150',
            'descricao' => 'nullable|string|max:5000',
            'tipo' => 'in:feriado,recesso,prova,reuniao,evento,pessoal',
            'escopo' => 'required|in:escola,turma,pessoal',
            'turma_id' => 'nullable|int',
            'inicio' => 'required|datetime',
            'fim' => 'nullable|datetime',
            'dia_inteiro' => 'bool',
        ]);
        if (isset($d['fim']) && $d['fim'] < $d['inicio']) {
            throw HttpException::invalido(['fim' => ['O fim deve ser depois do início.']]);
        }
        $this->exigirPodeEditar($d['escopo'], $d['turma_id'] ?? null, null);
        if ($d['escopo'] === 'pessoal') {
            $d['usuario_id'] = Context::usuarioId();
            $d['tipo'] = 'pessoal';
            $d['turma_id'] = null;
        } elseif ($d['escopo'] === 'escola') {
            $d['turma_id'] = null;
        }
        $id = Db::table('eventos')->insert($d + ['criado_por' => Context::usuarioId(), 'created_at' => Db::agora()]);
        return Response::criado(Saida::item(Db::table('eventos')->find($id), ['dia_inteiro']));
    }

    public function atualizar(Request $req): Response
    {
        $evento = Db::table('eventos')->findOrFail($req->id(), 'Evento não encontrado.');
        $this->exigirPodeEditar($evento['escopo'], $evento['turma_id'] !== null ? (int) $evento['turma_id'] : null, $evento);
        $d = Validator::validar($req->all(), [
            'titulo' => 'string|min:2|max:150',
            'descricao' => 'nullable|string|max:5000',
            'tipo' => 'in:feriado,recesso,prova,reuniao,evento',
            'inicio' => 'datetime',
            'fim' => 'nullable|datetime',
            'dia_inteiro' => 'bool',
        ]);
        if ($evento['escopo'] === 'pessoal') {
            unset($d['tipo']);
        }
        Db::table('eventos')->where('id', $evento['id'])->update($d);
        return Response::data(Saida::item(Db::table('eventos')->find((int) $evento['id']), ['dia_inteiro']));
    }

    public function remover(Request $req): Response
    {
        $evento = Db::table('eventos')->findOrFail($req->id(), 'Evento não encontrado.');
        $this->exigirPodeEditar($evento['escopo'], $evento['turma_id'] !== null ? (int) $evento['turma_id'] : null, $evento);
        Db::table('eventos')->where('id', $evento['id'])->delete();
        return Response::vazio();
    }

    private function exigirPodeEditar(string $escopo, ?int $turmaId, ?array $evento): void
    {
        $ok = match ($escopo) {
            'pessoal' => $evento === null || (int) $evento['usuario_id'] === Context::usuarioId(),
            'escola' => Context::e(...Papel::EQUIPE),
            'turma' => $turmaId !== null && (Context::e(...Papel::EQUIPE)
                || (Context::e(Papel::PROFESSOR) && Acesso::podeVerTurma($turmaId) && ($evento === null || (int) $evento['criado_por'] === Context::usuarioId()))),
            default => false,
        };
        if ($escopo === 'turma' && $turmaId === null) {
            throw HttpException::invalido(['turma_id' => ['Informe a turma.']]);
        }
        if ($escopo === 'turma') {
            Acesso::exigirNaEscola('turmas', $turmaId, 'turma_id');
        }
        if (!$ok) {
            throw HttpException::proibido('Você não pode alterar eventos deste tipo.');
        }
    }
}
