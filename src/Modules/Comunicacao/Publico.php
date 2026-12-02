<?php

declare(strict_types=1);

namespace Sam\Modules\Comunicacao;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Dominio\Acesso;

/** Público-alvo (escola, papel ou turma) de comunicados e enquetes. */
final class Publico
{
    public const REGRAS = [
        'publico' => 'required|in:escola,papel,turma',
        'papel' => 'nullable|in:diretor,coordenador,secretaria,professor,aluno,responsavel',
        'turma_id' => 'nullable|int',
    ];

    /** Valida o público e quem pode publicar para ele. Professor só publica para turmas onde dá aula. */
    public static function validar(array &$d): void
    {
        if ($d['publico'] === 'papel' && empty($d['papel'])) {
            throw HttpException::invalido(['papel' => ['Informe o papel do público.']]);
        }
        if ($d['publico'] === 'turma') {
            if (empty($d['turma_id'])) {
                throw HttpException::invalido(['turma_id' => ['Informe a turma.']]);
            }
            Acesso::exigirNaEscola('turmas', $d['turma_id'], 'turma_id');
        }
        if ($d['publico'] !== 'papel') {
            $d['papel'] = null;
        }
        if ($d['publico'] !== 'turma') {
            $d['turma_id'] = null;
        }
        if (Context::e(Papel::PROFESSOR) && ($d['publico'] !== 'turma' || !Acesso::podeVerTurma((int) $d['turma_id']))) {
            throw HttpException::proibido('Professores só podem publicar para turmas em que dão aula.');
        }
    }

    /** Filtro SQL: itens visíveis para o usuário logado (alias da tabela em $t). */
    public static function filtroSql(string $t): array
    {
        if (Context::e(...Papel::EQUIPE)) {
            return ['1 = 1', []];
        }
        $turmas = Acesso::turmasVisiveis();
        $sql = "({$t}.publico = 'escola' OR ({$t}.publico = 'papel' AND {$t}.papel = ?)";
        $params = [Context::papel()];
        if ($turmas) {
            $sql .= " OR ({$t}.publico = 'turma' AND {$t}.turma_id IN (" . Db::marcadores($turmas) . '))';
            array_push($params, ...$turmas);
        }
        // Autor sempre vê o que publicou
        $sql .= " OR {$t}." . ($t === 'c' ? 'autor_id' : 'criado_por') . ' = ?)';
        $params[] = Context::usuarioId();
        return [$sql, $params];
    }
}
