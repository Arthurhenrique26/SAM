<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Trilha de auditoria: quem fez o quê, quando, e o valor antes e depois.
 * Obrigatória para notas, frequência, matrículas, usuários e configurações.
 */
final class Auditoria
{
    private const OCULTOS = ['senha_hash', 'cpf_enc', 'cpf_hash', 'token_hash'];

    public static function registrar(string $acao, string $entidade, ?int $entidadeId, ?array $antes = null, ?array $depois = null): void
    {
        Db::inserir('audit_logs', [
            'escola_id' => Context::escolaIdOuNull(),
            'usuario_id' => Context::usuarioIdOuNull(),
            'acao' => $acao,
            'entidade' => $entidade,
            'entidade_id' => $entidadeId,
            'antes' => $antes !== null ? self::limpar($antes) : null,
            'depois' => $depois !== null ? self::limpar($depois) : null,
            'ip' => Context::ip(),
            'created_at' => Db::agora(),
        ]);
    }

    private static function limpar(array $dados): array
    {
        foreach (self::OCULTOS as $campo) {
            if (array_key_exists($campo, $dados)) {
                $dados[$campo] = '***';
            }
        }
        return $dados;
    }
}
