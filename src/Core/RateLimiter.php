<?php

declare(strict_types=1);

namespace Sam\Core;

/** Limite de tentativas por chave (ex.: login por IP + e-mail), guardado no banco. */
final class RateLimiter
{
    /** Lança 429 se a chave já passou do limite, sem contar nova tentativa. */
    public static function verificar(string $chave, int $maximo): void
    {
        $linha = Db::first('SELECT tentativas, expira_em FROM rate_limits WHERE chave = ?', [self::chave($chave)]);
        if ($linha && strtotime($linha['expira_em']) > time() && (int) $linha['tentativas'] >= $maximo) {
            throw HttpException::muitasTentativas(strtotime($linha['expira_em']) - time());
        }
    }

    /** Conta uma tentativa dentro da janela (em segundos). */
    public static function registrar(string $chave, int $janela): void
    {
        $agora = Db::agora();
        Db::executar(
            'INSERT INTO rate_limits (chave, tentativas, expira_em) VALUES (?, 1, ?)
             ON DUPLICATE KEY UPDATE
                tentativas = IF(expira_em < ?, 1, tentativas + 1),
                expira_em = IF(expira_em < ?, VALUES(expira_em), expira_em)',
            [self::chave($chave), date('Y-m-d H:i:s', time() + $janela), $agora, $agora]
        );
    }

    /**
     * Conta a tentativa e só então confere o limite. Atômico: requisições
     * paralelas não passam do máximo (o upsert serializa na linha).
     */
    public static function tentar(string $chave, int $maximo, int $janela): void
    {
        self::registrar($chave, $janela);
        self::verificar($chave, $maximo + 1);
    }

    public static function limpar(string $chave): void
    {
        Db::executar('DELETE FROM rate_limits WHERE chave = ?', [self::chave($chave)]);
    }

    private static function chave(string $chave): string
    {
        return hash('sha256', $chave);
    }
}
