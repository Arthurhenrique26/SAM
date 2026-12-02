<?php

declare(strict_types=1);

namespace Sam\Core;

/** Formatação de saída: remove colunas internas e converte tipos. */
final class Saida
{
    private const INTERNOS = ['escola_id', 'cpf_enc', 'cpf_hash', 'senha_hash', 'caminho'];

    public static function item(?array $linha, array $bools = []): ?array
    {
        if ($linha === null) {
            return null;
        }
        foreach (self::INTERNOS as $campo) {
            unset($linha[$campo]);
        }
        foreach ($bools as $campo) {
            if (array_key_exists($campo, $linha)) {
                $linha[$campo] = (bool) $linha[$campo];
            }
        }
        foreach (['preferencias', 'payload', 'antes', 'depois'] as $json) {
            if (isset($linha[$json]) && is_string($linha[$json])) {
                $linha[$json] = json_decode($linha[$json], true);
            }
        }
        return $linha;
    }

    public static function lista(array $linhas, array $bools = []): array
    {
        return array_map(fn ($l) => self::item($l, $bools), $linhas);
    }

    /** Converte colunas DECIMAL (que o PDO devolve como texto) em número. */
    public static function numeros(array $linha, string ...$campos): array
    {
        foreach ($campos as $c) {
            if (isset($linha[$c])) {
                $linha[$c] = (float) $linha[$c];
            }
        }
        return $linha;
    }
}
