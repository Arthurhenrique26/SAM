<?php

declare(strict_types=1);

namespace Sam\Modules\Escola;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Validator;

final class EscolaController
{
    public function saude(Request $req): Response
    {
        $banco = true;
        try {
            Db::valor('SELECT 1');
        } catch (\Throwable) {
            $banco = false;
        }
        return Response::data(['status' => $banco ? 'ok' : 'degradado', 'banco' => $banco, 'hora' => date('c')], $banco ? 200 : 503);
    }

    public function mostrar(Request $req): Response
    {
        return Response::data(Db::first(
            'SELECT id, slug, nome, cnpj, email, telefone, endereco, cidade, uf, plano FROM escolas WHERE id = ?',
            [Context::escolaId()]
        ));
    }

    /** Dados cadastrais da escola. Slug, plano e status são da plataforma. */
    public function atualizar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'nome' => 'string|min:3|max:150',
            'email' => 'nullable|email|max:190',
            'telefone' => 'nullable|telefone',
            'endereco' => 'nullable|string|max:255',
            'cidade' => 'nullable|string|max:100',
            'uf' => 'nullable|string|min:2|max:2',
        ]);
        $antes = Db::first('SELECT * FROM escolas WHERE id = ?', [Context::escolaId()]);
        Db::table('escolas')->where('id', Context::escolaId())->update($d);
        Auditoria::registrar('atualizar', 'escola', Context::escolaId(), $antes, $d);
        return $this->mostrar($req);
    }
}
