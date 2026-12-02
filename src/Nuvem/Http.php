<?php

declare(strict_types=1);

namespace Sam\Nuvem;

/** Cliente HTTP mínimo (cURL) para as APIs do Google. Sempre com TLS verificado e timeout. */
final class Http
{
    /** @return array{0:int,1:string} [status, corpo] */
    public static function requisitar(string $metodo, string $url, array $headers = [], ?string $corpo = null, int $timeout = 15): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($corpo !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
        }
        $resposta = curl_exec($ch);
        if ($resposta === false) {
            $erro = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("Falha HTTP ({$metodo} " . parse_url($url, PHP_URL_HOST) . "): {$erro}");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$status, (string) $resposta];
    }

    public static function json(string $metodo, string $url, array $headers = [], ?array $corpo = null): array
    {
        $headers[] = 'Accept: application/json';
        if ($corpo !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        [$status, $resposta] = self::requisitar($metodo, $url, $headers, $corpo !== null ? json_encode($corpo, JSON_UNESCAPED_UNICODE) : null);
        return [$status, json_decode($resposta, true) ?? []];
    }
}
