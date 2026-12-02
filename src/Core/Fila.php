<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Fila de tarefas em banco (tabela jobs), processada por `php bin/sam worker`.
 * Hoje processa e-mails. Para escalar, troque por Redis/SQS mantendo a interface.
 */
final class Fila
{
    private const MAX_TENTATIVAS = 3;

    public static function email(string $para, string $assunto, string $texto): void
    {
        self::enfileirar('email', compact('para', 'assunto', 'texto'));
    }

    public static function enfileirar(string $tipo, array $payload, int $atrasoSegundos = 0): void
    {
        Db::inserir('jobs', [
            'tipo' => $tipo,
            'payload' => $payload,
            'tentativas' => 0,
            'disponivel_em' => date('Y-m-d H:i:s', time() + $atrasoSegundos),
            'created_at' => Db::agora(),
        ]);
    }

    /** Processa até $limite tarefas. Retorna quantas foram concluídas. */
    public static function processar(int $limite = 50): int
    {
        $concluidas = 0;
        for ($i = 0; $i < $limite; $i++) {
            $reserva = Crypto::token(12);
            $agora = Db::agora();
            $reservou = Db::executar(
                'UPDATE jobs SET reservado_em = ?, reserva = ?
                 WHERE reservado_em IS NULL AND concluido_em IS NULL AND falhou_em IS NULL AND disponivel_em <= ?
                 ORDER BY id LIMIT 1',
                [$agora, $reserva, $agora]
            );
            if ($reservou === 0) {
                break;
            }
            $job = Db::first('SELECT * FROM jobs WHERE reserva = ?', [$reserva]);
            try {
                self::executar($job['tipo'], json_decode($job['payload'], true) ?? []);
                // O conteúdo (e-mails com links de convite/senha) não fica guardado depois de enviado.
                Db::executar("UPDATE jobs SET concluido_em = ?, payload = JSON_OBJECT('redigido', TRUE) WHERE id = ?", [Db::agora(), $job['id']]);
                $concluidas++;
            } catch (\Throwable $e) {
                Log::excecao($e);
                $tentativas = (int) $job['tentativas'] + 1;
                if ($tentativas >= self::MAX_TENTATIVAS) {
                    Db::executar("UPDATE jobs SET tentativas = ?, erro = ?, falhou_em = ?, payload = JSON_OBJECT('redigido', TRUE) WHERE id = ?", [$tentativas, mb_substr($e->getMessage(), 0, 1000), Db::agora(), $job['id']]);
                } else {
                    Db::executar(
                        'UPDATE jobs SET tentativas = ?, erro = ?, reservado_em = NULL, reserva = NULL, disponivel_em = ? WHERE id = ?',
                        [$tentativas, mb_substr($e->getMessage(), 0, 1000), date('Y-m-d H:i:s', time() + 60 * $tentativas ** 2), $job['id']]
                    );
                }
            }
        }
        return $concluidas;
    }

    /**
     * Faxina periódica (chamada pelo worker): tarefas antigas, tokens vencidos
     * e contadores de tentativas expirados não ficam acumulando no banco.
     */
    public static function manutencao(): void
    {
        $agora = Db::agora();
        Db::executar('DELETE FROM jobs WHERE (concluido_em IS NOT NULL OR falhou_em IS NOT NULL) AND created_at < ? LIMIT 5000', [date('Y-m-d H:i:s', strtotime('-14 days'))]);
        Db::executar('DELETE FROM tokens WHERE expira_em < ? LIMIT 5000', [date('Y-m-d H:i:s', strtotime('-1 day'))]);
        Db::executar('DELETE FROM rate_limits WHERE expira_em < ? LIMIT 5000', [$agora]);
    }

    private static function executar(string $tipo, array $payload): void
    {
        match ($tipo) {
            'email' => Mailer::enviar($payload['para'], $payload['assunto'], $payload['texto']),
            'push' => \Sam\Nuvem\Push::enviar($payload['usuarios'], $payload['titulo'], $payload['corpo'] ?? null, $payload['dados'] ?? []),
            default => throw new \RuntimeException("Tipo de tarefa desconhecido: {$tipo}"),
        };
    }
}
