<?php

declare(strict_types=1);

namespace Sam\Modules\Secretaria;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;

/**
 * FAQ, informações da secretaria e regulamentos (tabela publicacoes, categorias
 * faq/secretaria/regulamento). Antes o formulário "adicionar informações" caía
 * no validar.php e nunca salvava.
 */
final class InformacaoController
{
    private const CATEGORIAS = 'faq,secretaria,regulamento';

    public function listar(Request $req): Response
    {
        $q = Db::table('publicacoes')->whereIn('categoria', explode(',', self::CATEGORIAS))->orderBy('categoria')->orderBy('ordem')->orderBy('id');
        if ($req->query('categoria')) {
            $q->where('categoria', $req->query('categoria'));
        }
        if (!Context::e(...Papel::EQUIPE)) {
            $q->where('publicado', 1);
        }
        $itens = $q->select('id', 'categoria', 'titulo', 'corpo', 'ordem', 'publicado', 'updated_at', 'created_at')->get();
        return Response::data(Saida::lista($itens, ['publicado']));
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'categoria' => 'required|in:' . self::CATEGORIAS,
            'titulo' => 'required|string|min:3|max:200',
            'corpo' => 'required|string|max:20000',
            'ordem' => 'int|min:0|max:1000',
            'publicado' => 'bool',
        ]);
        $id = Db::table('publicacoes')->insert($d + [
            'publico' => 'escola',
            'autor_id' => Context::usuarioId(),
            'publicado_em' => Db::agora(),
            'created_at' => Db::agora(),
        ]);
        return Response::criado($this->item($id));
    }

    public function atualizar(Request $req): Response
    {
        $info = $this->buscar($req->id());
        $d = Validator::validar($req->all(), [
            'categoria' => 'in:' . self::CATEGORIAS,
            'titulo' => 'string|min:3|max:200',
            'corpo' => 'string|max:20000',
            'ordem' => 'int|min:0|max:1000',
            'publicado' => 'bool',
        ]);
        Db::table('publicacoes')->where('id', $info['id'])->update($d);
        return Response::data($this->item((int) $info['id']));
    }

    public function remover(Request $req): Response
    {
        $info = $this->buscar($req->id());
        Db::table('publicacoes')->where('id', $info['id'])->delete();
        return Response::vazio();
    }

    private function buscar(int $id): array
    {
        return Db::table('publicacoes')->whereIn('categoria', explode(',', self::CATEGORIAS))->findOrFail($id, 'Informação não encontrada.');
    }

    private function item(int $id): array
    {
        $i = $this->buscar($id);
        return Saida::item(array_intersect_key($i, array_flip(['id', 'categoria', 'titulo', 'corpo', 'ordem', 'publicado', 'created_at', 'updated_at'])), ['publicado']);
    }
}
