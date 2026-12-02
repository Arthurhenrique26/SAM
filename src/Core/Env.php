<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Lê o arquivo .env uma vez e expõe os valores. Variáveis de ambiente reais
 * (definidas no servidor) têm prioridade sobre o arquivo.
 */
final class Env
{
    private static array $valores = [];

    public static function carregar(string $arquivo): void
    {
        if (!is_file($arquivo)) {
            return;
        }
        foreach (file($arquivo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linha) {
            $linha = trim($linha);
            if ($linha === '' || str_starts_with($linha, '#') || !str_contains($linha, '=')) {
                continue;
            }
            [$chave, $valor] = array_map('trim', explode('=', $linha, 2));
            if (preg_match('/^"(.*)"$/s', $valor, $m) || preg_match("/^'(.*)'$/s", $valor, $m)) {
                $valor = $m[1];
            }
            self::$valores[$chave] = $valor;
        }
    }

    public static function definir(string $chave, string $valor): void
    {
        self::$valores[$chave] = $valor;
    }

    public static function get(string $chave, mixed $padrao = null): mixed
    {
        $real = getenv($chave);
        $valor = $real !== false ? $real : (self::$valores[$chave] ?? null);
        if ($valor === null || $valor === '') {
            return $padrao;
        }
        return match (strtolower((string) $valor)) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $valor,
        };
    }

    public static function exigir(string $chave): string
    {
        $valor = self::get($chave);
        if ($valor === null || $valor === '') {
            throw new \RuntimeException("Variável de ambiente obrigatória ausente: {$chave}");
        }
        return (string) $valor;
    }

    public static function producao(): bool
    {
        return self::get('APP_ENV', 'production') === 'production';
    }

    public static function testes(): bool
    {
        return self::get('APP_ENV') === 'testing';
    }
}
