<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Erro que vira resposta HTTP com corpo JSON padronizado:
 * {"erro": {"codigo": "...", "mensagem": "...", "detalhes": {...}}}
 */
class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $mensagem,
        public readonly string $codigo = 'erro',
        public readonly array $detalhes = [],
    ) {
        parent::__construct($mensagem, $status);
    }

    public static function naoAutenticado(string $mensagem = 'Autenticação necessária.'): self
    {
        return new self(401, $mensagem, 'nao_autenticado');
    }

    public static function proibido(string $mensagem = 'Você não tem permissão para esta ação.'): self
    {
        return new self(403, $mensagem, 'proibido');
    }

    public static function naoEncontrado(string $mensagem = 'Registro não encontrado.'): self
    {
        return new self(404, $mensagem, 'nao_encontrado');
    }

    public static function conflito(string $mensagem, array $detalhes = []): self
    {
        return new self(409, $mensagem, 'conflito', $detalhes);
    }

    public static function invalido(array $erros, string $mensagem = 'Dados inválidos.'): self
    {
        return new self(422, $mensagem, 'dados_invalidos', $erros);
    }

    /** Regra de negócio violada (ex.: período fechado, fora do prazo). */
    public static function regra(string $mensagem, string $codigo = 'regra_de_negocio', array $detalhes = []): self
    {
        return new self(422, $mensagem, $codigo, $detalhes);
    }

    public static function muitasTentativas(int $segundos): self
    {
        return new self(429, 'Muitas tentativas. Tente novamente mais tarde.', 'muitas_tentativas', ['tentar_em_segundos' => $segundos]);
    }
}
