<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Estado da requisição atual: quem está autenticado, em qual escola (tenant)
 * e com qual papel. É preenchido só pelo middleware de autenticação, a partir
 * do token. O tenant nunca vem de parâmetro enviado pelo cliente.
 */
final class Context
{
    private static ?array $usuario = null;
    private static ?int $escolaId = null;
    private static ?string $papel = null;
    private static ?int $tokenId = null;
    private static string $ip = '0.0.0.0';

    public static function definir(array $usuario, ?int $escolaId, ?string $papel, ?int $tokenId = null): void
    {
        self::$usuario = $usuario;
        self::$escolaId = $escolaId;
        self::$papel = $papel;
        self::$tokenId = $tokenId;
    }

    public static function definirIp(string $ip): void
    {
        self::$ip = $ip;
    }

    /** Usado por tarefas de sistema (worker, seeds) que agem em nome de uma escola. */
    public static function comoEscola(int $escolaId): void
    {
        self::$escolaId = $escolaId;
    }

    public static function limpar(): void
    {
        self::$usuario = null;
        self::$escolaId = null;
        self::$papel = null;
        self::$tokenId = null;
        self::$ip = '0.0.0.0';
    }

    public static function autenticado(): bool
    {
        return self::$usuario !== null;
    }

    public static function usuario(): array
    {
        return self::$usuario ?? throw HttpException::naoAutenticado();
    }

    public static function usuarioId(): int
    {
        return (int) self::usuario()['id'];
    }

    public static function usuarioIdOuNull(): ?int
    {
        return self::$usuario ? (int) self::$usuario['id'] : null;
    }

    /** ID da escola atual. Falha fechado: sem tenant, nenhuma consulta de negócio roda. */
    public static function escolaId(): int
    {
        if (self::$escolaId === null) {
            throw new \LogicException('Operação de tenant sem escola definida no contexto.');
        }
        return self::$escolaId;
    }

    public static function escolaIdOuNull(): ?int
    {
        return self::$escolaId;
    }

    public static function papel(): ?string
    {
        return self::$papel;
    }

    public static function e(string ...$papeis): bool
    {
        return self::$papel !== null && in_array(self::$papel, $papeis, true);
    }

    public static function superadmin(): bool
    {
        return (bool) (self::$usuario['superadmin'] ?? false);
    }

    public static function tokenId(): ?int
    {
        return self::$tokenId;
    }

    public static function ip(): string
    {
        return self::$ip;
    }
}
