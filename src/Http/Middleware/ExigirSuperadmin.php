<?php

declare(strict_types=1);

namespace Sam\Http\Middleware;

use Sam\Core\Context;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;

final class ExigirSuperadmin
{
    public function handle(Request $req, \Closure $proximo): Response
    {
        if (!Context::superadmin()) {
            throw HttpException::proibido('Acesso restrito à administração da plataforma.');
        }
        return $proximo($req);
    }
}
