<?php

declare(strict_types=1);

namespace Sam\Modules\Me;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Validator;

/**
 * Registro do aparelho para push (token do FCM gerado pelo app/navegador).
 * Um token pertence a um só usuário: se outra pessoa logar no mesmo aparelho,
 * o token passa para ela (o anterior deixa de receber).
 */
final class DispositivoController
{
    private const MAXIMO_POR_USUARIO = 10;

    public function registrar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'token' => 'required|string|min:20|max:512',
            'plataforma' => 'required|in:android,ios,web',
            'descricao' => 'nullable|string|max:100',
        ]);
        Db::transacao(function () use ($d) {
            Db::executar(
                'INSERT INTO dispositivos (usuario_id, token, plataforma, descricao, created_at) VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE usuario_id = VALUES(usuario_id), plataforma = VALUES(plataforma), descricao = VALUES(descricao)',
                [Context::usuarioId(), $d['token'], $d['plataforma'], $d['descricao'] ?? null, Db::agora()]
            );
            // Limita aparelhos por pessoa (remove os mais antigos).
            $excedentes = Db::select(
                'SELECT id FROM dispositivos WHERE usuario_id = ? ORDER BY COALESCE(updated_at, created_at) DESC LIMIT 1000 OFFSET ' . self::MAXIMO_POR_USUARIO,
                [Context::usuarioId()]
            );
            if ($excedentes) {
                $ids = array_column($excedentes, 'id');
                Db::executar('DELETE FROM dispositivos WHERE id IN (' . Db::marcadores($ids) . ')', $ids);
            }
        });
        return Response::vazio();
    }

    /** Chamado no logout do app. */
    public function remover(Request $req): Response
    {
        $d = Validator::validar($req->all(), ['token' => 'required|string|max:512']);
        Db::executar('DELETE FROM dispositivos WHERE usuario_id = ? AND token_hash = SHA2(?, 256)', [Context::usuarioId(), $d['token']]);
        return Response::vazio();
    }
}
