<?php

declare(strict_types=1);

namespace Sam\Core;

final class Router
{
    private array $rotas = [];
    private string $prefixo = '';
    private array $middlewares = [];

    public function get(string $caminho, array $handler, array $mw = []): void
    {
        $this->adicionar('GET', $caminho, $handler, $mw);
    }

    public function post(string $caminho, array $handler, array $mw = []): void
    {
        $this->adicionar('POST', $caminho, $handler, $mw);
    }

    public function put(string $caminho, array $handler, array $mw = []): void
    {
        $this->adicionar('PUT', $caminho, $handler, $mw);
    }

    public function patch(string $caminho, array $handler, array $mw = []): void
    {
        $this->adicionar('PATCH', $caminho, $handler, $mw);
    }

    public function delete(string $caminho, array $handler, array $mw = []): void
    {
        $this->adicionar('DELETE', $caminho, $handler, $mw);
    }

    public function grupo(string $prefixo, array $mw, callable $definir): void
    {
        $prefixoAnterior = $this->prefixo;
        $mwAnterior = $this->middlewares;
        $this->prefixo .= $prefixo;
        $this->middlewares = [...$this->middlewares, ...$mw];
        $definir($this);
        $this->prefixo = $prefixoAnterior;
        $this->middlewares = $mwAnterior;
    }

    private function adicionar(string $metodo, string $caminho, array $handler, array $mw): void
    {
        $completo = rtrim($this->prefixo . $caminho, '/') ?: '/';
        $regex = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) {
            $nome = $m[1];
            $padrao = ($nome === 'id' || str_ends_with($nome, '_id')) ? '\d+' : '[^/]+';
            return "(?P<{$nome}>{$padrao})";
        }, $completo);
        $this->rotas[] = [
            'metodo' => $metodo,
            'caminho' => $completo,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'mw' => [...$this->middlewares, ...$mw],
        ];
    }

    /** @return array{0: array, 1: array, 2: array} handler, middlewares, parâmetros */
    public function resolver(Request $req): array
    {
        $metodosPermitidos = [];
        foreach ($this->rotas as $rota) {
            if (!preg_match($rota['regex'], $req->path, $m)) {
                continue;
            }
            if ($rota['metodo'] !== $req->method) {
                $metodosPermitidos[] = $rota['metodo'];
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return [$rota['handler'], $rota['mw'], array_map('urldecode', $params)];
        }
        if ($metodosPermitidos) {
            throw new HttpException(405, 'Método não permitido.', 'metodo_nao_permitido', ['permitidos' => array_values(array_unique($metodosPermitidos))]);
        }
        throw HttpException::naoEncontrado('Rota não encontrada.');
    }

    public function listar(): array
    {
        return array_map(fn ($r) => [
            'metodo' => $r['metodo'],
            'caminho' => $r['caminho'],
            'acao' => basename(str_replace('\\', '/', $r['handler'][0])) . '@' . $r['handler'][1],
            'middleware' => implode(',', $r['mw']),
        ], $this->rotas);
    }
}
