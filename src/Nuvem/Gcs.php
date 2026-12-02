<?php

declare(strict_types=1);

namespace Sam\Nuvem;

use Sam\Core\Env;

/**
 * Google Cloud Storage via API JSON (o bucket do Firebase Storage é um bucket GCS).
 * O bucket deve ser PRIVADO: o download sempre passa pela API, que checa permissão.
 */
final class Gcs
{
    private static function bucket(): string
    {
        $bucket = (string) Env::get('GCS_BUCKET', '');
        if ($bucket === '' || !preg_match('/^[a-z0-9._-]{3,222}$/', $bucket)) {
            throw new \RuntimeException('Defina GCS_BUCKET com o nome do bucket.');
        }
        return $bucket;
    }

    public static function gravar(string $caminho, string $conteudo, string $mime): void
    {
        $url = 'https://storage.googleapis.com/upload/storage/v1/b/' . self::bucket() . '/o?uploadType=media&name=' . rawurlencode($caminho);
        [$status, $corpo] = Http::requisitar('POST', $url, [
            'Authorization: Bearer ' . GoogleAuth::token(),
            'Content-Type: ' . $mime,
        ], $conteudo, 60);
        if ($status >= 300) {
            throw new \RuntimeException("Falha ao gravar no Cloud Storage (HTTP {$status}): " . mb_substr($corpo, 0, 200));
        }
    }

    public static function ler(string $caminho): ?string
    {
        $url = 'https://storage.googleapis.com/storage/v1/b/' . self::bucket() . '/o/' . rawurlencode($caminho) . '?alt=media';
        [$status, $corpo] = Http::requisitar('GET', $url, ['Authorization: Bearer ' . GoogleAuth::token()], null, 60);
        if ($status === 404) {
            return null;
        }
        if ($status >= 300) {
            throw new \RuntimeException("Falha ao ler do Cloud Storage (HTTP {$status}).");
        }
        return $corpo;
    }

    public static function remover(string $caminho): void
    {
        $url = 'https://storage.googleapis.com/storage/v1/b/' . self::bucket() . '/o/' . rawurlencode($caminho);
        [$status] = Http::requisitar('DELETE', $url, ['Authorization: Bearer ' . GoogleAuth::token()]);
        if ($status >= 300 && $status !== 404) {
            throw new \RuntimeException("Falha ao remover do Cloud Storage (HTTP {$status}).");
        }
    }
}
