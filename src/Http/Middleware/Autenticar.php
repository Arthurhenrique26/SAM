<?php

declare(strict_types=1);

namespace Sam\Http\Middleware;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\RateLimiter;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Modules\Auth\Tokens;

/** Exige token Bearer válido e preenche o Context (usuário, escola, papel). */
final class Autenticar
{
    public function handle(Request $req, \Closure $proximo): Response
    {
        $token = $req->bearerToken() ?? throw HttpException::naoAutenticado();
        $sessao = Tokens::validar($token) ?? throw HttpException::naoAutenticado('Sessão inválida ou expirada. Faça login novamente.');
        Context::definir($sessao['usuario'], $sessao['escola_id'], $sessao['papel'], $sessao['token_id']);
        Db::definirSessao($sessao['usuario']['id'], $req->ip);
        if (!in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            // Escritas por usuário: 120/min e 2000/h. Barra robôs e abuso sem atrapalhar o uso normal.
            RateLimiter::tentar('escrita-min:' . $sessao['usuario']['id'], 120, 60);
            RateLimiter::tentar('escrita-h:' . $sessao['usuario']['id'], 2000, 3600);
            if ($req->files) {
                RateLimiter::tentar('upload-h:' . $sessao['usuario']['id'], 60, 3600);
            }
        }
        return $proximo($req);
    }
}
