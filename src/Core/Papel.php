<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Papéis de um usuário dentro de uma escola (um papel por vínculo).
 * O superadmin é da plataforma e não tem papel em escola.
 */
final class Papel
{
    public const DIRETOR = 'diretor';
    public const COORDENADOR = 'coordenador';
    public const SECRETARIA = 'secretaria';
    public const PROFESSOR = 'professor';
    public const ALUNO = 'aluno';
    public const RESPONSAVEL = 'responsavel';

    public const TODOS = [self::DIRETOR, self::COORDENADOR, self::SECRETARIA, self::PROFESSOR, self::ALUNO, self::RESPONSAVEL];

    /** Direção pedagógica: configura a escola, estrutura acadêmica e acompanha tudo. */
    public const GESTAO = [self::DIRETOR, self::COORDENADOR];

    /** Equipe administrativa: gestão + secretaria (cadastros, matrículas, documentos). */
    public const EQUIPE = [self::DIRETOR, self::COORDENADOR, self::SECRETARIA];

    /** Quem pode ser professor de uma oferta (turma + disciplina). */
    public const DOCENTES = [self::PROFESSOR, self::COORDENADOR, self::DIRETOR];

    /** Funcionários (todos menos aluno e responsável). */
    public const FUNCIONARIOS = [self::DIRETOR, self::COORDENADOR, self::SECRETARIA, self::PROFESSOR];

    /** Papéis que cada papel pode criar ou gerenciar. Ninguém altera o próprio papel. */
    public static function podeGerenciar(string $quem, string $alvo): bool
    {
        return match ($quem) {
            self::DIRETOR => true,
            self::COORDENADOR => in_array($alvo, [self::SECRETARIA, self::PROFESSOR, self::ALUNO, self::RESPONSAVEL], true),
            self::SECRETARIA => in_array($alvo, [self::ALUNO, self::RESPONSAVEL], true),
            default => false,
        };
    }

    public static function lista(): string
    {
        return implode(',', self::TODOS);
    }
}
