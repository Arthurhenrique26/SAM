<?php

declare(strict_types=1);

namespace Sam\Dominio;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;

/**
 * Etapas de ensino e formas de avaliar. As regras (escala, média, frequência,
 * conceitos) moram na etapa da turma; as visões calculam tudo em número e
 * aqui só se converte a média para conceito na hora de mostrar.
 */
final class Etapas
{
    public const NIVEIS = ['infantil', 'fundamental_1', 'fundamental_2', 'medio', 'tecnico', 'outro'];
    public const FORMAS = ['nota', 'conceito', 'parecer'];

    /** Escala padrão de conceitos (sobre nota máxima 10). "minimo" converte a média; "valor" entra no cálculo. */
    public const CONCEITOS_PADRAO = [
        ['codigo' => 'A', 'descricao' => 'Excelente', 'valor' => 10, 'minimo' => 9],
        ['codigo' => 'B', 'descricao' => 'Bom', 'valor' => 8, 'minimo' => 7],
        ['codigo' => 'C', 'descricao' => 'Satisfatório', 'valor' => 6, 'minimo' => 5],
        ['codigo' => 'D', 'descricao' => 'Insuficiente', 'valor' => 4, 'minimo' => 3],
        ['codigo' => 'E', 'descricao' => 'Não atingiu', 'valor' => 2, 'minimo' => 0],
    ];

    /** Etapas criadas para toda escola nova (a escola ajusta ou desativa as que não usa). */
    public const PADRAO_ESCOLA = [
        ['nome' => 'Educação Infantil', 'nivel' => 'infantil', 'forma_avaliacao' => 'parecer', 'frequencia_minima' => 60, 'ordem' => 1],
        ['nome' => 'Ensino Fundamental - Anos Iniciais', 'nivel' => 'fundamental_1', 'forma_avaliacao' => 'conceito', 'media_aprovacao' => 5, 'ordem' => 2],
        ['nome' => 'Ensino Fundamental - Anos Finais', 'nivel' => 'fundamental_2', 'forma_avaliacao' => 'nota', 'ordem' => 3],
        ['nome' => 'Ensino Médio', 'nivel' => 'medio', 'forma_avaliacao' => 'nota', 'ordem' => 4],
    ];

    public static function criarPadroes(int $escolaId): void
    {
        foreach (self::PADRAO_ESCOLA as $e) {
            Db::inserir('etapas', $e + [
                'escola_id' => $escolaId,
                'conceitos' => $e['forma_avaliacao'] === 'conceito' ? self::CONCEITOS_PADRAO : null,
                'created_at' => Db::agora(),
            ]);
        }
    }

    public static function daTurma(int $turmaId): array
    {
        return Db::first(
            'SELECT e.* FROM turmas t JOIN etapas e ON e.id = t.etapa_id WHERE t.escola_id = ? AND t.id = ?',
            [Context::escolaId(), $turmaId]
        ) ?? throw HttpException::naoEncontrado('Turma não encontrada.');
    }

    public static function conceitos(array $etapa): array
    {
        $lista = is_array($etapa['conceitos']) ? $etapa['conceitos'] : (json_decode((string) $etapa['conceitos'], true) ?: []);
        usort($lista, fn ($a, $b) => $b['minimo'] <=> $a['minimo']);
        return $lista;
    }

    /** Conceito correspondente a uma média (o de maior "minimo" que a média alcança). */
    public static function conceitoDe(?float $media, array $etapa): ?string
    {
        if ($media === null || $etapa['forma_avaliacao'] !== 'conceito') {
            return null;
        }
        foreach (self::conceitos($etapa) as $c) {
            if ($media + 1e-9 >= (float) $c['minimo']) {
                return $c['codigo'];
            }
        }
        return null;
    }

    /** Valor numérico de um conceito lançado pelo professor (null se não existir na escala). */
    public static function valorDe(string $codigo, array $etapa): ?float
    {
        foreach (self::conceitos($etapa) as $c) {
            if (strcasecmp($c['codigo'], $codigo) === 0) {
                return (float) $c['valor'];
            }
        }
        return null;
    }

    /** Regras públicas da etapa (vão no boletim e no mapa da turma). */
    public static function regras(array $etapa): array
    {
        return [
            'etapa_id' => (int) $etapa['id'],
            'etapa' => $etapa['nome'] ?? null,
            'forma_avaliacao' => $etapa['forma_avaliacao'],
            'nota_maxima' => (float) $etapa['nota_maxima'],
            'media_aprovacao' => (float) $etapa['media_aprovacao'],
            'frequencia_minima' => (float) $etapa['frequencia_minima'],
            'conceitos' => $etapa['forma_avaliacao'] === 'conceito' ? self::conceitos($etapa) : null,
        ];
    }
}
