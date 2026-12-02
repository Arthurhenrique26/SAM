<?php

declare(strict_types=1);

namespace Sam\Http\Middleware;

use Sam\Core\Context;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;

/** Rotas de negócio só rodam com uma escola (tenant) definida pelo token. */
final class ExigirEscola
{
    public function handle(Request $req, \Closure $proximo): Response
    {
        if (Context::escolaIdOuNull() === null || Context::papel() === null) {
            throw new HttpException(403, 'Esta sessão não está ligada a nenhuma escola.', 'escola_nao_selecionada');
        }
        return $proximo($req);
    }
}
