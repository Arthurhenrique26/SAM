<?php

declare(strict_types=1);

namespace Sam\Core;

use Sam\Http\Middleware\Autenticar;
use Sam\Http\Middleware\ExigirEscola;
use Sam\Http\Middleware\ExigirPapel;
use Sam\Http\Middleware\ExigirSuperadmin;

/**
 * Kernel HTTP: resolve a rota, passa pelos middlewares, chama o controller e
 * converte qualquer erro em JSON. Nenhum detalhe interno vaza em produção.
 */
final class App
{
    public function __construct(private readonly Router $router)
    {
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(Request $req): Response
    {
        Context::limpar();
        Context::definirIp($req->ip);
        if (Db::conectado()) {
            Db::definirSessao(null, $req->ip); // conexão reaproveitada: limpa o usuário anterior
        }

        try {
            if ($req->method === 'OPTIONS') {
                $resposta = Response::vazio();
            } else {
                [$handler, $middlewares, $params] = $this->router->resolver($req);
                $req->params = $params;
                $resposta = $this->pipeline($middlewares, $handler)($req);
            }
        } catch (HttpException $e) {
            $resposta = Response::erro($e);
        } catch (\PDOException $e) {
            $resposta = $this->erroDeBanco($e);
        } catch (\Throwable $e) {
            Log::excecao($e);
            $mensagem = Env::get('APP_DEBUG', false) && !Env::producao()
                ? $e::class . ': ' . $e->getMessage() . ' em ' . basename($e->getFile()) . ':' . $e->getLine()
                : 'Erro interno. Tente novamente mais tarde.';
            $resposta = Response::erro(new HttpException(500, $mensagem, 'erro_interno'));
        }

        return $this->cabecalhos($req, $resposta);
    }

    private function pipeline(array $middlewares, array $handler): \Closure
    {
        $destino = function (Request $req) use ($handler): Response {
            [$classe, $metodo] = $handler;
            $resultado = (new $classe())->$metodo($req);
            return $resultado instanceof Response ? $resultado : Response::data($resultado);
        };
        foreach (array_reverse($middlewares) as $definicao) {
            $proximo = $destino;
            $mw = $this->middleware($definicao);
            $destino = fn (Request $req) => $mw->handle($req, $proximo);
        }
        return $destino;
    }

    private function middleware(string $definicao): object
    {
        [$nome, $args] = array_pad(explode(':', $definicao, 2), 2, '');
        return match ($nome) {
            'auth' => new Autenticar(),
            'escola' => new ExigirEscola(),
            'papel' => new ExigirPapel(explode(',', $args)),
            'superadmin' => new ExigirSuperadmin(),
            default => throw new \LogicException("Middleware desconhecido: {$nome}"),
        };
    }

    private function erroDeBanco(\PDOException $e): Response
    {
        $codigo = (int) ($e->errorInfo[1] ?? 0);
        // SIGNAL dos triggers: "CODIGO: mensagem"
        if ($codigo === 1644 && preg_match('/^([A-Z_]+):\s*(.+)$/u', (string) ($e->errorInfo[2] ?? ''), $m)) {
            return Response::erro(HttpException::regra($m[2], strtolower($m[1])));
        }
        $http = match ($codigo) {
            1062 => HttpException::conflito('Já existe um registro com esses dados.'),
            1451 => HttpException::conflito('Este registro está em uso por outros dados e não pode ser removido.'),
            1452 => HttpException::regra('Referência inválida: um dos registros informados não existe.', 'referencia_invalida'),
            default => null,
        };
        if ($http) {
            return Response::erro($http);
        }
        Log::excecao($e);
        $mensagem = Env::get('APP_DEBUG', false) && !Env::producao() ? 'Erro de banco: ' . $e->getMessage() : 'Erro interno. Tente novamente mais tarde.';
        return Response::erro(new HttpException(500, $mensagem, 'erro_interno'));
    }

    private function cabecalhos(Request $req, Response $resp): Response
    {
        $resp->comHeader('X-Content-Type-Options', 'nosniff')
            ->comHeader('X-Frame-Options', 'DENY')
            ->comHeader('Referrer-Policy', 'no-referrer')
            // API não serve HTML: nenhum script/estilo/frame, mesmo que um arquivo seja aberto no navegador.
            ->comHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; sandbox")
            ->comHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->comHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if (!isset($resp->headers['Cache-Control'])) {
            // Respostas autenticadas nunca podem ficar em cache de CDN/proxy (Firebase Hosting).
            $resp->comHeader('Cache-Control', 'no-store');
        }
        if (Env::producao()) {
            $resp->comHeader('Strict-Transport-Security', 'max-age=63072000; includeSubDomains');
        }

        $origem = $req->header('origin');
        if ($origem) {
            $permitidas = array_map('trim', explode(',', (string) Env::get('CORS_ORIGINS', '')));
            $curinga = in_array('*', $permitidas, true) && !Env::producao();
            if ($curinga || in_array($origem, $permitidas, true)) {
                $resp->comHeader('Access-Control-Allow-Origin', $origem)
                    ->comHeader('Vary', 'Origin')
                    ->comHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                    ->comHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type')
                    ->comHeader('Access-Control-Max-Age', '600');
            }
        }
        return $resp;
    }
}
