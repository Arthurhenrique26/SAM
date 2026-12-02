<?php

declare(strict_types=1);

use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;

/** @var \Sam\Core\App $app */
$app = require __DIR__ . '/../bootstrap.php';

try {
    $request = Request::fromGlobals();
} catch (HttpException $e) {
    Response::erro($e)->enviar();
    return;
}

$app->handle($request)->enviar();
