<?php

declare(strict_types=1);

namespace Sam\Core;

final class Response
{
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
        /** Arquivo a ser transmitido em vez de $body. */
        public ?string $arquivo = null,
    ) {
    }

    public static function json(mixed $dados, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'], json_encode(
            $dados,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        ));
    }

    /** Resposta de sucesso no envelope padrão {"data": ...}. */
    public static function data(mixed $dados, int $status = 200, array $meta = []): self
    {
        $corpo = ['data' => $dados];
        if ($meta) {
            $corpo['meta'] = $meta;
        }
        return self::json($corpo, $status);
    }

    public static function criado(mixed $dados): self
    {
        return self::data($dados, 201);
    }

    public static function vazio(): self
    {
        return new self(204);
    }

    public static function erro(HttpException $e): self
    {
        $erro = ['codigo' => $e->codigo, 'mensagem' => $e->getMessage()];
        if ($e->detalhes) {
            $erro['detalhes'] = $e->detalhes;
        }
        return self::json(['erro' => $erro], $e->status);
    }

    public static function arquivo(string $caminho, string $nome, string $mime, bool $inline = false): self
    {
        $nomeSeguro = preg_replace('/[^\w.\- ]+/u', '_', $nome) ?: 'arquivo';
        return new self(200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) filesize($caminho),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $nomeSeguro . '"',
            'Cache-Control' => 'private, no-store',
        ], '', $caminho);
    }

    /** Download de conteúdo em memória (ex.: arquivo lido do Cloud Storage). */
    public static function conteudo(string $conteudo, string $nome, string $mime, bool $inline = false): self
    {
        $nomeSeguro = preg_replace('/[^\w.\- ]+/u', '_', $nome) ?: 'arquivo';
        return new self(200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($conteudo),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $nomeSeguro . '"',
            'Cache-Control' => 'private, no-store',
        ], $conteudo);
    }

    public function comStatus(int $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function comHeader(string $nome, string $valor): self
    {
        $this->headers[$nome] = $valor;
        return $this;
    }

    public function enviar(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $nome => $valor) {
            header("{$nome}: {$valor}");
        }
        if ($this->arquivo !== null) {
            readfile($this->arquivo);
            return;
        }
        echo $this->body;
    }

    /** Corpo decodificado (usado nos testes). */
    public function json_decode(): mixed
    {
        return $this->body === '' ? null : json_decode($this->body, true);
    }
}
