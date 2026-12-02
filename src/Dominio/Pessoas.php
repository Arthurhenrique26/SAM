<?php

declare(strict_types=1);

namespace Sam\Dominio;

use Sam\Core\Context;
use Sam\Core\Crypto;
use Sam\Core\Db;
use Sam\Core\Fila;
use Sam\Core\HttpException;
use Sam\Modules\Auth\TokensUnicos;

/** Cadastro de pessoas e contas (usuário global + vínculo com a escola). */
final class Pessoas
{
    /**
     * Cria (ou reaproveita, pelo e-mail) a conta e o vínculo com a escola atual.
     * Conta nova recebe convite por e-mail para criar a senha. Quem já tem conta
     * em outra escola recebe só um aviso, e o vínculo já nasce ativo.
     */
    public static function vincularUsuario(array $dados, string $papel): int
    {
        $escola = Db::first('SELECT id, nome FROM escolas WHERE id = ?', [Context::escolaId()]);
        $usuario = Db::first('SELECT * FROM usuarios WHERE email = ?', [$dados['email']]);

        if ($usuario && Db::table('vinculos')->where('usuario_id', $usuario['id'])->exists()) {
            throw HttpException::conflito('Já existe um usuário com este e-mail nesta escola.');
        }

        if (!$usuario) {
            $cpf = $dados['cpf'] ?? null;
            $id = Db::inserir('usuarios', [
                'nome' => $dados['nome'],
                'email' => $dados['email'],
                'telefone' => $dados['telefone'] ?? null,
                'data_nascimento' => $dados['data_nascimento'] ?? null,
                'cpf_enc' => Crypto::cifrar($cpf),
                'cpf_hash' => Crypto::indice($cpf),
                'created_at' => Db::agora(),
            ]);
            $usuario = Db::first('SELECT * FROM usuarios WHERE id = ?', [$id]);
        }

        $jaTemSenha = $usuario['senha_hash'] !== null;
        Db::table('vinculos')->insert([
            'usuario_id' => $usuario['id'],
            'papel' => $papel,
            'status' => $jaTemSenha ? 'ativo' : 'convidado',
            'created_at' => Db::agora(),
        ]);

        if ($jaTemSenha) {
            Fila::email($usuario['email'], "Você agora tem acesso a {$escola['nome']}", "Olá, {$usuario['nome']}!\n\nSua conta foi vinculada a {$escola['nome']} como {$papel}. Use seu e-mail e senha de sempre para entrar e escolha a escola.");
        } else {
            TokensUnicos::enviarConvite($usuario, $escola, $papel);
        }
        return (int) $usuario['id'];
    }

    /** RM automático: ano + sequência de 5 dígitos, único por escola. */
    public static function gerarRm(): string
    {
        $prefixo = date('Y');
        $ultimo = Db::valor(
            'SELECT MAX(CAST(SUBSTRING(rm, 5) AS UNSIGNED)) FROM alunos WHERE escola_id = ? AND rm LIKE ? AND LENGTH(rm) = 9',
            [Context::escolaId(), $prefixo . '%']
        );
        return $prefixo . str_pad((string) (((int) $ultimo) + 1), 5, '0', STR_PAD_LEFT);
    }

    /** Converte o CPF dos dados para colunas cifradas. */
    public static function colunasCpf(array &$dados): void
    {
        if (array_key_exists('cpf', $dados)) {
            $dados['cpf_enc'] = Crypto::cifrar($dados['cpf']);
            $dados['cpf_hash'] = Crypto::indice($dados['cpf']);
            unset($dados['cpf']);
        }
    }

    /** Remove colunas internas e mostra o CPF mascarado. */
    public static function publico(array $registro, bool $cpfCompleto = false): array
    {
        if (array_key_exists('cpf_enc', $registro)) {
            $cpf = Crypto::decifrar($registro['cpf_enc']);
            $registro['cpf'] = $cpfCompleto ? $cpf : Crypto::mascararCpf($cpf);
        }
        unset($registro['cpf_enc'], $registro['cpf_hash'], $registro['senha_hash'], $registro['escola_id']);
        return $registro;
    }

    public static function protocolo(string $tabela): string
    {
        for ($i = 0; $i < 5; $i++) {
            $protocolo = date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
            if (!Db::table($tabela)->where('protocolo', $protocolo)->exists()) {
                return $protocolo;
            }
        }
        throw new \RuntimeException('Não foi possível gerar protocolo único.');
    }
}
