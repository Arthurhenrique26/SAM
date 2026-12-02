<?php

declare(strict_types=1);

namespace Sam\Nuvem;

use Sam\Core\Env;

/**
 * Token OAuth2 para as APIs do Google (Cloud Storage, FCM), sem SDK:
 * - No Cloud Run / GCE: pede ao metadata server (conta de serviço do serviço,
 *   nenhuma chave em arquivo — é o modo recomendado).
 * - Fora do Google: usa o JSON da conta de serviço em GOOGLE_APPLICATION_CREDENTIALS
 *   (JWT assinado com RS256).
 */
final class GoogleAuth
{
    public const ESCOPO = 'https://www.googleapis.com/auth/cloud-platform';

    /** @var array{token:string,expira:int}|null */
    private static ?array $cache = null;

    public static function token(): string
    {
        if (self::$cache && self::$cache['expira'] > time() + 60) {
            return self::$cache['token'];
        }
        $credenciais = (string) Env::get('GOOGLE_APPLICATION_CREDENTIALS', '');
        [$token, $duracao] = $credenciais !== '' ? self::contaDeServico($credenciais) : self::metadata();
        self::$cache = ['token' => $token, 'expira' => time() + $duracao];
        return $token;
    }

    /** Projeto do Google Cloud/Firebase. */
    public static function projeto(): string
    {
        $projeto = (string) Env::get('FIREBASE_PROJECT_ID', Env::get('GOOGLE_CLOUD_PROJECT', ''));
        if ($projeto === '') {
            throw new \RuntimeException('Defina FIREBASE_PROJECT_ID (ou GOOGLE_CLOUD_PROJECT).');
        }
        return $projeto;
    }

    private static function metadata(): array
    {
        [$status, $corpo] = Http::requisitar(
            'GET',
            'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token',
            ['Metadata-Flavor: Google'],
            null,
            5
        );
        $json = json_decode($corpo, true);
        if ($status !== 200 || empty($json['access_token'])) {
            throw new \RuntimeException('Sem credenciais do Google: rode no Cloud Run ou defina GOOGLE_APPLICATION_CREDENTIALS.');
        }
        return [$json['access_token'], (int) $json['expires_in']];
    }

    private static function contaDeServico(string $arquivo): array
    {
        $sa = is_file($arquivo) ? json_decode((string) file_get_contents($arquivo), true) : null;
        if (!is_array($sa) || empty($sa['private_key']) || empty($sa['client_email'])) {
            throw new \RuntimeException('GOOGLE_APPLICATION_CREDENTIALS não aponta para um JSON de conta de serviço válido.');
        }
        $agora = time();
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $cabecalho = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $b64(json_encode([
            'iss' => $sa['client_email'],
            'scope' => self::ESCOPO,
            'aud' => $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            'iat' => $agora,
            'exp' => $agora + 3600,
        ]));
        if (!openssl_sign("{$cabecalho}.{$claims}", $assinatura, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Não foi possível assinar o JWT da conta de serviço.');
        }
        [$status, $corpo] = Http::requisitar(
            'POST',
            $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => "{$cabecalho}.{$claims}." . $b64($assinatura),
            ])
        );
        $json = json_decode($corpo, true);
        if ($status !== 200 || empty($json['access_token'])) {
            throw new \RuntimeException("Falha ao obter token do Google (HTTP {$status}).");
        }
        return [$json['access_token'], (int) $json['expires_in']];
    }
}
