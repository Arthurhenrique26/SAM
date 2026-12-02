<?php

declare(strict_types=1);

namespace Sam\Modules\Auth;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\Env;
use Sam\Core\Fila;
use Sam\Core\HttpException;
use Sam\Core\RateLimiter;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Validator;

/**
 * Não existe cadastro público: contas nascem por convite da escola
 * (ou pelo superadmin, para o primeiro diretor de uma escola nova).
 */
final class AuthController
{
    private const MAX_FALHAS = 5;          // por IP + e-mail
    private const MAX_FALHAS_CONTA = 20;   // por e-mail, de qualquer IP (ataque distribuído)
    private const MAX_FALHAS_IP = 100;     // por IP (escolas atrás de um mesmo NAT)
    private const JANELA = 900; // 15 min

    public function login(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'email' => 'required|email|max:190',
            'senha' => 'required|string|max:200',
            'escola' => 'slug|max:60',
        ]);
        $email = strtolower($d['email']);
        $chave = "login:{$req->ip}:{$email}";
        $chaveConta = "login-conta:{$email}";
        RateLimiter::verificar("login-ip:{$req->ip}", self::MAX_FALHAS_IP);
        // Conta a tentativa ANTES de conferir a senha (rajadas paralelas não escapam do limite).
        RateLimiter::tentar($chave, self::MAX_FALHAS, self::JANELA);
        RateLimiter::tentar($chaveConta, self::MAX_FALHAS_CONTA, self::JANELA);

        $usuario = Db::first('SELECT * FROM usuarios WHERE email = ?', [$d['email']]);
        // Hash falso para que o tempo de resposta não revele se o e-mail existe.
        $hash = $usuario['senha_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!password_verify($d['senha'], $hash) || !$usuario || $usuario['senha_hash'] === null) {
            RateLimiter::registrar("login-ip:{$req->ip}", self::JANELA);
            if ($usuario) {
                \Sam\Core\Log::aviso('login_falhou', ['usuario_id' => (int) $usuario['id'], 'ip' => $req->ip]);
            }
            throw HttpException::naoAutenticado('E-mail ou senha incorretos.');
        }
        if (!(int) $usuario['ativo']) {
            // Mesma resposta da senha errada: não confirma que a senha de uma conta desativada está certa.
            throw HttpException::naoAutenticado('E-mail ou senha incorretos.');
        }
        RateLimiter::limpar($chave);
        RateLimiter::limpar($chaveConta);
        if (password_needs_rehash($usuario['senha_hash'], PASSWORD_DEFAULT)) {
            Db::executar('UPDATE usuarios SET senha_hash = ? WHERE id = ?', [password_hash($d['senha'], PASSWORD_DEFAULT), $usuario['id']]);
        }

        $vinculos = self::vinculosAtivos((int) $usuario['id']);
        $escolhido = null;
        if (isset($d['escola'])) {
            $escolhido = array_values(array_filter($vinculos, fn ($v) => $v['slug'] === $d['escola']))[0]
                ?? throw HttpException::proibido('Você não tem acesso a esta escola.');
        } elseif (count($vinculos) === 1) {
            $escolhido = $vinculos[0];
        } elseif (count($vinculos) > 1) {
            throw new HttpException(409, 'Você tem acesso a mais de uma escola. Informe qual deseja acessar.', 'escola_obrigatoria', [
                'escolas' => array_map(fn ($v) => ['slug' => $v['slug'], 'nome' => $v['nome'], 'papel' => $v['papel']], $vinculos),
            ]);
        } elseif (!(int) $usuario['superadmin']) {
            throw HttpException::proibido('Sua conta não está vinculada a nenhuma escola ativa.');
        }

        return Response::data($this->abrirSessao($usuario, $escolhido, $req));
    }

    /** Troca a escola da sessão atual (para quem tem vínculo com mais de uma). */
    public function trocarEscola(Request $req): Response
    {
        $d = Validator::validar($req->all(), ['escola' => 'required|slug|max:60']);
        $usuario = Db::first('SELECT * FROM usuarios WHERE id = ?', [Context::usuarioId()]);
        $vinculo = array_values(array_filter(self::vinculosAtivos((int) $usuario['id']), fn ($v) => $v['slug'] === $d['escola']))[0]
            ?? throw HttpException::proibido('Você não tem acesso a esta escola.');
        Tokens::revogar((int) Context::tokenId());
        return Response::data($this->abrirSessao($usuario, $vinculo, $req));
    }

    public function logout(Request $req): Response
    {
        Tokens::revogar((int) Context::tokenId());
        return Response::vazio();
    }

    /** Encerra a sessão em todos os dispositivos. */
    public function logoutTodos(Request $req): Response
    {
        Tokens::revogarTodos(Context::usuarioId());
        return Response::vazio();
    }

    /** Sempre responde igual, exista ou não o e-mail (não revela quem tem conta). */
    public function esqueciSenha(Request $req): Response
    {
        $d = Validator::validar($req->all(), ['email' => 'required|email|max:190']);
        RateLimiter::tentar("reset-ip:{$req->ip}", 20, 3600);
        RateLimiter::tentar("reset:{$d['email']}", 3, 3600);

        $usuario = Db::first('SELECT id, nome, email, ativo, senha_hash FROM usuarios WHERE email = ?', [$d['email']]);
        if ($usuario && (int) $usuario['ativo'] && $usuario['senha_hash'] !== null) {
            $token = TokensUnicos::criar((int) $usuario['id'], null, TokensUnicos::RESET, 1);
            $link = rtrim((string) Env::get('FRONTEND_URL', ''), '/') . '/redefinir-senha?token=' . $token;
            Fila::email(
                $usuario['email'],
                'Redefinição de senha',
                "Olá, {$usuario['nome']}!\n\nRecebemos um pedido para redefinir sua senha. Use o link abaixo (válido por 1 hora):\n\n{$link}\n\n"
                . 'Se não foi você, ignore este e-mail. Sua senha atual continua valendo.'
            );
        }
        return Response::data(['mensagem' => 'Se o e-mail estiver cadastrado, enviaremos as instruções para redefinir a senha.'], 202);
    }

    public function redefinirSenha(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'token' => 'required|string|max:100',
            'senha' => 'required|senha|max:200',
        ]);
        $token = TokensUnicos::consumir($d['token'], TokensUnicos::RESET);
        Db::executar('UPDATE usuarios SET senha_hash = ?, senha_alterada_em = ? WHERE id = ?', [
            password_hash($d['senha'], PASSWORD_DEFAULT), Db::agora(), $token['usuario_id'],
        ]);
        Tokens::revogarTodos((int) $token['usuario_id']);
        Auditoria::registrar('senha_redefinida', 'usuario', (int) $token['usuario_id']);
        return Response::data(['mensagem' => 'Senha alterada. Faça login com a nova senha.']);
    }

    /** Dados do convite, para a tela de "criar senha" mostrar nome e escola. */
    public function verConvite(Request $req): Response
    {
        $token = TokensUnicos::buscar((string) $req->param('token'), TokensUnicos::CONVITE);
        $info = Db::first(
            'SELECT u.nome, u.email, e.nome AS escola, v.papel, u.senha_hash IS NOT NULL AS conta_existente
               FROM usuarios u
               JOIN vinculos v ON v.usuario_id = u.id AND v.escola_id = ?
               JOIN escolas e ON e.id = v.escola_id
              WHERE u.id = ?',
            [$token['escola_id'], $token['usuario_id']]
        ) ?? throw HttpException::regra('Convite inválido.', 'token_invalido');
        $info['conta_existente'] = (bool) $info['conta_existente'];
        return Response::data($info);
    }

    public function aceitarConvite(Request $req): Response
    {
        $token = TokensUnicos::buscar((string) $req->param('token'), TokensUnicos::CONVITE);
        $contaExistente = Db::valor('SELECT senha_hash IS NOT NULL FROM usuarios WHERE id = ?', [$token['usuario_id']]);
        // Conta nova define a senha aqui; quem já tem conta só aceita (a senha dela não muda).
        $d = $contaExistente ? [] : Validator::validar($req->all(), ['senha' => 'required|senha|max:200']);
        $token = TokensUnicos::consumir((string) $req->param('token'), TokensUnicos::CONVITE);

        $usuario = Db::transacao(function () use ($token, $d) {
            if (isset($d['senha'])) {
                Db::executar('UPDATE usuarios SET senha_hash = ?, senha_alterada_em = ?, ativo = 1 WHERE id = ?', [
                    password_hash($d['senha'], PASSWORD_DEFAULT), Db::agora(), $token['usuario_id'],
                ]);
            }
            Db::executar("UPDATE vinculos SET status = 'ativo', aceito_em = NOW() WHERE usuario_id = ? AND escola_id = ? AND status = 'convidado'", [
                $token['usuario_id'], $token['escola_id'],
            ]);
            return Db::first('SELECT * FROM usuarios WHERE id = ?', [$token['usuario_id']]);
        });

        $vinculo = array_values(array_filter(self::vinculosAtivos((int) $usuario['id']), fn ($v) => (int) $v['escola_id'] === (int) $token['escola_id']))[0] ?? null;
        if (!$vinculo) {
            throw HttpException::proibido('A escola deste convite não está ativa.');
        }
        return Response::data($this->abrirSessao($usuario, $vinculo, $req), 201);
    }

    private function abrirSessao(array $usuario, ?array $vinculo, Request $req): array
    {
        $escolaId = $vinculo ? (int) $vinculo['escola_id'] : null;
        $token = Tokens::emitir((int) $usuario['id'], $escolaId, $req);
        Db::executar('UPDATE usuarios SET ultimo_login_em = ? WHERE id = ?', [Db::agora(), $usuario['id']]);

        Context::definir(['id' => (int) $usuario['id']], $escolaId, $vinculo['papel'] ?? null);
        Db::definirSessao((int) $usuario['id'], $req->ip);
        Auditoria::registrar('login', 'usuario', (int) $usuario['id']);

        return $token + [
            'usuario' => ['id' => (int) $usuario['id'], 'nome' => $usuario['nome'], 'email' => $usuario['email'], 'superadmin' => (bool) $usuario['superadmin']],
            'escola' => $vinculo ? ['id' => (int) $vinculo['escola_id'], 'slug' => $vinculo['slug'], 'nome' => $vinculo['nome']] : null,
            'papel' => $vinculo['papel'] ?? null,
        ];
    }

    public static function vinculosAtivos(int $usuarioId): array
    {
        return Db::select(
            "SELECT v.escola_id, v.papel, e.slug, e.nome
               FROM vinculos v JOIN escolas e ON e.id = v.escola_id
              WHERE v.usuario_id = ? AND v.status = 'ativo' AND e.status = 'ativa'
              ORDER BY e.nome",
            [$usuarioId]
        );
    }
}
