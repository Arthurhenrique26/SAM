<?php

declare(strict_types=1);

namespace Sam\Core;

use PDO;

/**
 * Acesso ao banco via PDO com prepared statements nativos.
 *
 * Para tabelas de negócio use Db::table(), que aplica o filtro de escola
 * (tenant) automaticamente. As funções select/first/executar recebem SQL
 * escrito à mão: nesses casos o filtro "escola_id = ?" é obrigação de quem
 * escreve a consulta, e os testes de isolamento cobrem esses pontos.
 */
final class Db
{
    /** Tabelas da plataforma, sem coluna escola_id (ou com escola_id opcional). */
    public const GLOBAIS = [
        'escolas', 'usuarios', 'tokens', 'rate_limits', 'jobs', 'migrations', 'dispositivos',
    ];

    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            // DB_SOCKET: Cloud SQL no Cloud Run (/cloudsql/PROJETO:REGIAO:INSTANCIA).
            $socket = (string) Env::get('DB_SOCKET', '');
            $dsn = $socket !== ''
                ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $socket, Env::exigir('DB_DATABASE'))
                : sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', Env::get('DB_HOST', '127.0.0.1'), Env::get('DB_PORT', '3306'), Env::exigir('DB_DATABASE'));
            self::$pdo = new PDO($dsn, (string) Env::get('DB_USERNAME', 'root'), (string) Env::get('DB_PASSWORD', ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            self::$pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            // Mesmo fuso do PHP (APP_TIMEZONE), para NOW() e datas gravadas pelo PHP baterem.
            self::$pdo->exec("SET time_zone = '" . (new \DateTimeImmutable())->format('P') . "'");
            self::definirSessao(null, null);
        }
        return self::$pdo;
    }

    public static function conectado(): bool
    {
        return self::$pdo !== null;
    }

    /**
     * Variáveis de sessão lidas pelos triggers de auditoria (0007_gatilhos.sql)
     * para saber quem fez a alteração.
     */
    public static function definirSessao(?int $usuarioId, ?string $ip): void
    {
        self::pdo()->prepare('SET @sam_usuario_id = ?, @sam_ip = ?')->execute([$usuarioId, $ip]);
    }

    public static function desconectar(): void
    {
        self::$pdo = null;
    }

    public static function select(string $sql, array $params = []): array
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute(array_values($params));
        return $stmt->fetchAll();
    }

    public static function first(string $sql, array $params = []): ?array
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute(array_values($params));
        $linha = $stmt->fetch();
        return $linha === false ? null : $linha;
    }

    public static function valor(string $sql, array $params = []): mixed
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute(array_values($params));
        $valor = $stmt->fetchColumn();
        return $valor === false ? null : $valor;
    }

    public static function executar(string $sql, array $params = []): int
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute(array_values($params));
        return $stmt->rowCount();
    }

    /** Insert direto, sem escopo de tenant. Prefira Db::table()->insert(). */
    public static function inserir(string $tabela, array $dados): int
    {
        Query::validarIdentificador($tabela);
        $colunas = array_keys($dados);
        array_walk($colunas, [Query::class, 'validarIdentificador']);
        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $tabela,
            implode('`, `', $colunas),
            implode(', ', array_fill(0, count($colunas), '?')),
        );
        self::executar($sql, array_map([self::class, 'normalizar'], array_values($dados)));
        return (int) self::pdo()->lastInsertId();
    }

    public static function table(string $tabela): Query
    {
        return new Query($tabela);
    }

    /**
     * Executa $fn dentro de uma transação. Transações aninhadas reaproveitam
     * a transação externa.
     */
    public static function transacao(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $resultado = $fn();
            $pdo->commit();
            return $resultado;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function normalizar(mixed $valor): mixed
    {
        return match (true) {
            is_bool($valor) => $valor ? 1 : 0,
            is_array($valor) => json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $valor instanceof \DateTimeInterface => $valor->format('Y-m-d H:i:s'),
            default => $valor,
        };
    }

    public static function agora(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** Lista de "?" para usar em IN (...). */
    public static function marcadores(array $valores): string
    {
        return $valores ? implode(',', array_fill(0, count($valores), '?')) : 'NULL';
    }
}
