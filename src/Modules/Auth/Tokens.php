<?php

declare(strict_types=1);

namespace Sam\Modules\Auth;

use Sam\Core\Crypto;
use Sam\Core\Db;
use Sam\Core\Env;
use Sam\Core\Request;

/**
 * Tokens de acesso à API (Bearer). Só o hash SHA-256 fica no banco.
 * O papel NÃO fica no token: é lido do vínculo a cada requisição, então
 * desativar um vínculo ou mudar um papel vale na hora.
 */
final class Tokens
{
    public static function emitir(int $usuarioId, ?int $escolaId, Request $req): array
    {
        $token = Crypto::token(32);
        $expira = date('Y-m-d H:i:s', time() + 3600 * (int) Env::get('TOKEN_TTL_HORAS', 12));
        Db::inserir('tokens', [
            'tipo' => 'api',
            'usuario_id' => $usuarioId,
            'escola_id' => $escolaId,
            'token_hash' => hash('sha256', $token),
            'ip' => $req->ip,
            'user_agent' => mb_substr((string) $req->header('user-agent'), 0, 255) ?: null,
            'expira_em' => $expira,
            'created_at' => Db::agora(),
        ]);
        return ['token' => $token, 'tipo' => 'Bearer', 'expira_em' => $expira];
    }

    /** @return array{usuario: array, escola_id: ?int, papel: ?string, token_id: int}|null */
    public static function validar(string $token): ?array
    {
        $linha = Db::first(
            "SELECT t.id AS token_id, t.escola_id AS token_escola, t.expira_em, t.usado_em AS ultimo_uso_em,
                    u.id, u.nome, u.email, u.superadmin, u.ativo
               FROM tokens t
               JOIN usuarios u ON u.id = t.usuario_id
              WHERE t.token_hash = ? AND t.tipo = 'api'",
            [hash('sha256', $token)]
        );
        if (!$linha) {
            return null;
        }
        if (strtotime($linha['expira_em']) <= time()) {
            Db::executar('DELETE FROM tokens WHERE id = ?', [$linha['token_id']]);
            return null;
        }
        if (!(int) $linha['ativo']) {
            return null;
        }

        $escolaId = $linha['token_escola'] !== null ? (int) $linha['token_escola'] : null;
        $papel = null;
        if ($escolaId !== null) {
            $papel = Db::valor(
                "SELECT v.papel FROM vinculos v JOIN escolas e ON e.id = v.escola_id
                  WHERE v.escola_id = ? AND v.usuario_id = ? AND v.status = 'ativo' AND e.status = 'ativa'",
                [$escolaId, $linha['id']]
            );
            if ($papel === null) {
                return null; // vínculo desativado ou escola suspensa depois do login
            }
        } elseif (!(int) $linha['superadmin']) {
            return null;
        }

        if ($linha['ultimo_uso_em'] === null || strtotime($linha['ultimo_uso_em']) < time() - 300) {
            Db::executar('UPDATE tokens SET usado_em = ? WHERE id = ?', [Db::agora(), $linha['token_id']]);
        }

        return [
            'usuario' => [
                'id' => (int) $linha['id'],
                'nome' => $linha['nome'],
                'email' => $linha['email'],
                'superadmin' => (bool) $linha['superadmin'],
            ],
            'escola_id' => $escolaId,
            'papel' => $papel,
            'token_id' => (int) $linha['token_id'],
        ];
    }

    public static function revogar(int $tokenId): void
    {
        Db::executar("DELETE FROM tokens WHERE id = ? AND tipo = 'api'", [$tokenId]);
    }

    /** Encerra todas as sessões do usuário (opcionalmente mantendo uma). */
    public static function revogarTodos(int $usuarioId, ?int $excetoTokenId = null): void
    {
        Db::executar("DELETE FROM tokens WHERE tipo = 'api' AND usuario_id = ? AND id <> ?", [$usuarioId, $excetoTokenId ?? 0]);
    }

    /** Encerra as sessões do usuário em uma escola (ex.: vínculo desativado). */
    public static function revogarNaEscola(int $usuarioId, int $escolaId): void
    {
        Db::executar("DELETE FROM tokens WHERE tipo = 'api' AND usuario_id = ? AND escola_id = ?", [$usuarioId, $escolaId]);
    }
}
