<?php

declare(strict_types=1);

namespace Sam\Modules\Diario;

use Sam\Core\Db;
use Sam\Core\HttpException;

/** Regras comuns do diário: período correto e período aberto. */
final class Diario
{
    public static function anoDaOferta(array $oferta): array
    {
        return Db::first(
            'SELECT al.* FROM turmas t JOIN anos_letivos al ON al.id = t.ano_letivo_id WHERE t.escola_id = ? AND t.id = ?',
            [$oferta['escola_id'], $oferta['turma_id']]
        );
    }

    /** Período do ano da oferta que contém a data. */
    public static function periodoDaData(array $oferta, string $data): array
    {
        $ano = self::anoDaOferta($oferta);
        $periodo = Db::table('periodos')
            ->where('ano_letivo_id', $ano['id'])
            ->whereRaw('inicio <= ? AND fim >= ?', [$data, $data])
            ->first();
        if (!$periodo) {
            throw HttpException::invalido(['data' => ["A data não está em nenhum período do ano letivo {$ano['ano']}."]]);
        }
        return $periodo;
    }

    public static function periodoDaOferta(array $oferta, int $periodoId): array
    {
        $ano = self::anoDaOferta($oferta);
        return Db::table('periodos')->where('ano_letivo_id', $ano['id'])->where('id', $periodoId)->first()
            ?? throw HttpException::invalido(['periodo_id' => ['Período não pertence ao ano letivo desta turma.']]);
    }

    public static function exigirAberto(array $periodo): void
    {
        if ((int) $periodo['fechado']) {
            throw HttpException::regra("O período \"{$periodo['nome']}\" está fechado. Notas e chamada não podem ser alterados.", 'periodo_fechado');
        }
    }

    /** IDs dos alunos que podem constar no diário da turma (ativos + quem já tem registro). */
    public static function alunosDaTurma(int $turmaId): array
    {
        return array_map('intval', array_column(Db::select(
            "SELECT DISTINCT aluno_id FROM matriculas WHERE turma_id = ? AND status IN ('ativa','concluida')",
            [$turmaId]
        ), 'aluno_id'));
    }
}
