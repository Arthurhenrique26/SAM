<?php

declare(strict_types=1);

namespace Sam\Modules\Escola;

use Sam\Core\Db;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;

/** Consulta da trilha de auditoria da escola (só diretor). */
final class AuditoriaController
{
    public function listar(Request $req): Response
    {
        $q = Db::table('audit_logs')->orderBy('id', 'DESC');
        foreach (['entidade', 'acao'] as $filtro) {
            if ($req->query($filtro)) {
                $q->where($filtro, $req->query($filtro));
            }
        }
        foreach (['entidade_id', 'usuario_id'] as $filtro) {
            if ($req->queryInt($filtro) !== null) {
                $q->where($filtro, $req->queryInt($filtro));
            }
        }
        if ($req->query('de')) {
            $q->where('created_at', '>=', $req->query('de') . ' 00:00:00');
        }
        if ($req->query('ate')) {
            $q->where('created_at', '<=', $req->query('ate') . ' 23:59:59');
        }
        [$itens, $meta] = $q->paginar($req, 50);
        return Response::data(Saida::lista($itens), 200, $meta);
    }
}
