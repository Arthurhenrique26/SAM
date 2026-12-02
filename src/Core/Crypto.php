<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Criptografia de dados pessoais sensíveis (LGPD), como o CPF.
 * - cifrar/decifrar: AES-256-GCM com a APP_KEY.
 * - indice: HMAC-SHA256 determinístico, para buscar e garantir unicidade sem
 *   guardar o valor em claro.
 */
final class Crypto
{
    private static function chave(): string
    {
        $chave = Env::exigir('APP_KEY');
        if (str_starts_with($chave, 'base64:')) {
            $chave = base64_decode(substr($chave, 7), true) ?: '';
        }
        if (strlen($chave) !== 32) {
            throw new \RuntimeException('APP_KEY inválida. Gere uma com: php bin/sam key:generate');
        }
        return $chave;
    }

    public static function gerarChave(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    public static function cifrar(?string $texto): ?string
    {
        if ($texto === null || $texto === '') {
            return null;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cifrado = openssl_encrypt($texto, 'aes-256-gcm', self::chave(), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $cifrado);
    }

    public static function decifrar(?string $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $bruto = base64_decode($valor, true);
        if ($bruto === false || strlen($bruto) < 29) {
            return null;
        }
        $texto = openssl_decrypt(substr($bruto, 28), 'aes-256-gcm', self::chave(), OPENSSL_RAW_DATA, substr($bruto, 0, 12), substr($bruto, 12, 16));
        return $texto === false ? null : $texto;
    }

    public static function indice(?string $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        return hash_hmac('sha256', $valor, self::chave());
    }

    /** Token aleatório seguro para URLs (convite, reset, API). */
    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function mascararCpf(?string $cpf): ?string
    {
        return $cpf && strlen($cpf) === 11 ? '***.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-**' : null;
    }
}
