<?php

declare(strict_types=1);

namespace Sam\Http\Middleware;

use Sam\Core\Context;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;

final class ExigirPapel
{
    public function __construct(private readonly array $papeis)
    {
    }

    public function handle(Request $req, \Closure $proximo): Response
    {
        if (!Context::e(...$this->papeis)) {
            throw HttpException::proibido();
        }
        return $proximo($req);
    }
}
