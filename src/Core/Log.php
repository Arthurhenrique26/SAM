<?php

declare(strict_types=1);

namespace Sam\Core;

/** Log estruturado (uma linha JSON por evento) em storage/logs. */
final class Log
{
    public static string $diretorio = __DIR__ . '/../../storage/logs';

    public static function info(string $mensagem, array $contexto = []): void
    {
        self::escrever('info', $mensagem, $contexto);
    }

    public static function erro(string $mensagem, array $contexto = []): void
    {
        self::escrever('erro', $mensagem, $contexto);
    }

    public static function excecao(\Throwable $e): void
    {
        self::erro($e->getMessage(), [
            'tipo' => $e::class,
            'arquivo' => $e->getFile() . ':' . $e->getLine(),
            'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 15),
        ]);
    }

    private static function escrever(string $nivel, string $mensagem, array $contexto): void
    {
        if (!is_dir(self::$diretorio)) {
            @mkdir(self::$diretorio, 0750, true);
        }
        $linha = json_encode([
            'em' => date('c'),
            'nivel' => $nivel,
            'mensagem' => $mensagem,
            'escola_id' => Context::escolaIdOuNull(),
            'usuario_id' => Context::usuarioIdOuNull(),
            'contexto' => $contexto,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        @file_put_contents(self::$diretorio . '/app-' . date('Y-m-d') . '.log', $linha . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
