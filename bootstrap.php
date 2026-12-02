<?php

declare(strict_types=1);

use Sam\Core\App;
use Sam\Core\Env;
use Sam\Core\Router;

$raiz = __DIR__;

if (is_file($raiz . '/vendor/autoload.php')) {
    require $raiz . '/vendor/autoload.php';
} else {
    // Funciona sem Composer (só o envio SMTP exige o PHPMailer).
    spl_autoload_register(static function (string $classe) use ($raiz): void {
        if (str_starts_with($classe, 'Sam\\')) {
            $arquivo = $raiz . '/src/' . str_replace('\\', '/', substr($classe, 4)) . '.php';
            if (is_file($arquivo)) {
                require $arquivo;
            }
        }
    });
}

$arquivoEnv = getenv('APP_ENV') === 'testing' && is_file($raiz . '/.env.testing') ? '/.env.testing' : '/.env';
Env::carregar($raiz . $arquivoEnv);

date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'America/Sao_Paulo'));
mb_internal_encoding('UTF-8');
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(static function (int $nivel, string $mensagem, string $arquivo, int $linha): bool {
    if (!(error_reporting() & $nivel)) {
        return false;
    }
    throw new ErrorException($mensagem, 0, $nivel, $arquivo, $linha);
});

$router = new Router();
(require $raiz . '/routes.php')($router);

return new App($router);
