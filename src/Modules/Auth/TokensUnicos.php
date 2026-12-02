<?php

declare(strict_types=1);

namespace Sam\Modules\Auth;

use Sam\Core\Crypto;
use Sam\Core\Db;
use Sam\Core\Env;
use Sam\Core\Fila;
use Sam\Core\HttpException;

/** Tokens de uso único enviados por e-mail: convite e redefinição de senha. */
final class TokensUnicos
{
    public const CONVITE = 'convite';
    public const RESET = 'reset_senha';

    public static function criar(int $usuarioId, ?int $escolaId, string $tipo, int $validadeHoras): string
    {
        // Um token ativo por tipo (convite: por escola). Uma escola não invalida o convite de outra.
        Db::executar(
            'DELETE FROM tokens WHERE usuario_id = ? AND tipo = ? AND usado_em IS NULL AND escola_id <=> ?',
            [$usuarioId, $tipo, $tipo === self::CONVITE ? $escolaId : null]
        );
        $token = Crypto::token(32);
        Db::inserir('tokens', [
            'usuario_id' => $usuarioId,
            'escola_id' => $escolaId,
            'tipo' => $tipo,
            'token_hash' => hash('sha256', $token),
            'expira_em' => date('Y-m-d H:i:s', time() + 3600 * $validadeHoras),
            'created_at' => Db::agora(),
        ]);
        return $token;
    }

    /** Busca um token válido sem consumir. */
    public static function buscar(string $token, string $tipo): array
    {
        $linha = Db::first(
            'SELECT * FROM tokens WHERE token_hash = ? AND tipo = ? AND usado_em IS NULL AND expira_em > ?',
            [hash('sha256', $token), $tipo, Db::agora()]
        );
        return $linha ?? throw HttpException::regra('Link inválido ou expirado. Peça um novo.', 'token_invalido');
    }

    public static function consumir(string $token, string $tipo): array
    {
        $linha = self::buscar($token, $tipo);
        $marcou = Db::executar('UPDATE tokens SET usado_em = ? WHERE id = ? AND usado_em IS NULL', [Db::agora(), $linha['id']]);
        if ($marcou === 0) {
            throw HttpException::regra('Link inválido ou expirado. Peça um novo.', 'token_invalido');
        }
        return $linha;
    }

    /** Gera o convite e enfileira o e-mail. */
    public static function enviarConvite(array $usuario, array $escola, string $papel): void
    {
        $token = self::criar((int) $usuario['id'], (int) $escola['id'], self::CONVITE, 72);
        $link = rtrim((string) Env::get('FRONTEND_URL', ''), '/') . '/convite?token=' . $token;
        Fila::email(
            $usuario['email'],
            "Convite para acessar {$escola['nome']}",
            "Olá, {$usuario['nome']}!\n\nVocê foi cadastrado(a) como {$papel} em {$escola['nome']}.\n"
            . "Para criar sua senha e acessar, use o link abaixo (válido por 72 horas):\n\n{$link}\n\n"
            . "Se você não esperava este e-mail, ignore-o."
        );
    }
}
