<?php

declare(strict_types=1);

namespace Sam\Modules\Academico;

use Sam\Core\Auditoria;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;

/** Disciplinas da escola (substitui as tabelas duplicadas "disciplina" e "materias"). */
final class DisciplinaController
{
    private const CAMPOS = [
        'nome' => 'string|min:2|max:120',
        'codigo' => 'nullable|string|max:20',
        'carga_horaria' => 'nullable|int|min:0|max:5000',
        'ementa' => 'nullable|string|max:5000',
        'ativo' => 'bool',
    ];

    public function listar(Request $req): Response
    {
        $q = Db::table('disciplinas')->busca($req->query('busca'), 'nome', 'codigo')->orderBy('nome');
        if ($req->query('ativo') !== null) {
            $q->where('ativo', filter_var($req->query('ativo'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        }
        [$itens, $meta] = $q->paginar($req, 100);
        return Response::data(Saida::lista($itens, ['ativo']), 200, $meta);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), ['nome' => 'required|string|min:2|max:120'] + self::CAMPOS);
        $id = Db::table('disciplinas')->insert($d + ['created_at' => Db::agora()]);
        Auditoria::registrar('criar', 'disciplina', $id, null, $d);
        return Response::criado(Saida::item(Db::table('disciplinas')->find($id), ['ativo']));
    }

    public function atualizar(Request $req): Response
    {
        $disciplina = Db::table('disciplinas')->findOrFail($req->id(), 'Disciplina não encontrada.');
        $d = Validator::validar($req->all(), self::CAMPOS);
        Db::table('disciplinas')->where('id', $disciplina['id'])->update($d);
        Auditoria::registrar('atualizar', 'disciplina', (int) $disciplina['id'], $disciplina, $d);
        return Response::data(Saida::item(Db::table('disciplinas')->find((int) $disciplina['id']), ['ativo']));
    }

    public function remover(Request $req): Response
    {
        $disciplina = Db::table('disciplinas')->findOrFail($req->id(), 'Disciplina não encontrada.');
        if (Db::table('ofertas')->where('disciplina_id', $disciplina['id'])->exists()) {
            throw HttpException::conflito('A disciplina é usada em turmas e não pode ser removida. Desative-a (ativo = false).');
        }
        Db::table('curso_disciplinas')->where('disciplina_id', $disciplina['id'])->delete();
        Db::table('disciplinas')->where('id', $disciplina['id'])->delete();
        Auditoria::registrar('remover', 'disciplina', (int) $disciplina['id'], $disciplina);
        return Response::vazio();
    }
}
