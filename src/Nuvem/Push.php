<?php

declare(strict_types=1);

namespace Sam\Nuvem;

use Sam\Core\Db;
use Sam\Core\Env;
use Sam\Core\Log;

/**
 * Notificações push pelo Firebase Cloud Messaging (API HTTP v1).
 * PUSH_DRIVER: fcm | log | array (testes) | desligado.
 * Tokens inválidos (app desinstalado) são removidos automaticamente.
 */
final class Push
{
    /** @var list<array{token:string,titulo:string,corpo:?string,dados:array}> */
    public static array $enviados = [];

    public static function ativo(): bool
    {
        return self::driver() !== 'desligado';
    }

    private static function driver(): string
    {
        return Env::testes() ? 'array' : (string) Env::get('PUSH_DRIVER', 'desligado');
    }

    /** Envia para todos os dispositivos dos usuários. Chamado pela fila (tarefa 'push'). */
    public static function enviar(array $usuarioIds, string $titulo, ?string $corpo, array $dados = []): int
    {
        $usuarioIds = array_values(array_filter(array_map('intval', $usuarioIds)));
        if (!$usuarioIds || !self::ativo()) {
            return 0;
        }
        $dispositivos = Db::select(
            'SELECT d.id, d.token FROM dispositivos d JOIN usuarios u ON u.id = d.usuario_id
              WHERE u.ativo = 1 AND d.usuario_id IN (' . Db::marcadores($usuarioIds) . ')',
            $usuarioIds
        );
        // Dados do FCM só aceitam strings.
        $dados = array_map('strval', array_filter($dados, fn ($v) => $v !== null));
        $enviados = 0;
        foreach ($dispositivos as $d) {
            if (self::enviarPara($d, $titulo, $corpo, $dados)) {
                $enviados++;
            }
        }
        return $enviados;
    }

    private static function enviarPara(array $dispositivo, string $titulo, ?string $corpo, array $dados): bool
    {
        switch (self::driver()) {
            case 'array':
                self::$enviados[] = ['token' => $dispositivo['token'], 'titulo' => $titulo, 'corpo' => $corpo, 'dados' => $dados];
                return true;
            case 'log':
                Log::info('push', ['dispositivo_id' => $dispositivo['id'], 'titulo' => $titulo]);
                return true;
        }

        [$status, $json] = Http::json(
            'POST',
            'https://fcm.googleapis.com/v1/projects/' . rawurlencode(GoogleAuth::projeto()) . '/messages:send',
            ['Authorization: Bearer ' . GoogleAuth::token()],
            ['message' => [
                'token' => $dispositivo['token'],
                'notification' => ['title' => mb_substr($titulo, 0, 150), 'body' => mb_substr((string) $corpo, 0, 500)],
                'data' => (object) $dados,
            ]]
        );
        if ($status === 200) {
            Db::executar('UPDATE dispositivos SET ultimo_envio_em = ? WHERE id = ?', [Db::agora(), $dispositivo['id']]);
            return true;
        }
        $codigo = $json['error']['details'][0]['errorCode'] ?? $json['error']['status'] ?? '';
        if ($status === 404 || in_array($codigo, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
            Db::executar('DELETE FROM dispositivos WHERE id = ?', [$dispositivo['id']]);
            return false;
        }
        // Falha de um aparelho não derruba (nem reenvia) o lote inteiro.
        Log::erro('push_falhou', ['dispositivo_id' => $dispositivo['id'], 'status' => $status, 'codigo' => $codigo]);
        return false;
    }
}
