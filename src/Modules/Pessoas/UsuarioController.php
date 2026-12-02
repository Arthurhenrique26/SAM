<?php

declare(strict_types=1);

namespace Sam\Modules\Pessoas;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;
use Sam\Dominio\Pessoas;
use Sam\Modules\Auth\Tokens;
use Sam\Modules\Auth\TokensUnicos;
use Sam\Modules\Me\MeController;

/**
 * Gestão de contas da escola. Substitui o cadastro público com escolha de
 * cargo: aqui só a equipe cria contas, e cada papel só gerencia papéis abaixo
 * dele (Papel::podeGerenciar). Ninguém muda o próprio papel.
 * Alunos e responsáveis são criados por /alunos, porque têm cadastro próprio.
 */
final class UsuarioController
{
    public function listar(Request $req): Response
    {
        $where = ['v.escola_id = ?'];
        $params = [Context::escolaId()];
        if ($req->query('papel')) {
            $where[] = 'v.papel = ?';
            $params[] = $req->query('papel');
        }
        if ($req->query('status')) {
            $where[] = 'v.status = ?';
            $params[] = $req->query('status');
        }
        if ($req->query('busca')) {
            $where[] = '(u.nome LIKE ? OR u.email LIKE ?)';
            $like = '%' . addcslashes((string) $req->query('busca'), '%_\\') . '%';
            array_push($params, $like, $like);
        }
        $porPagina = min(100, max(1, (int) ($req->query('por_pagina') ?? 20)));
        $pagina = max(1, (int) ($req->query('pagina') ?? 1));
        $filtro = implode(' AND ', $where);
        $total = (int) Db::valor("SELECT COUNT(*) FROM vinculos v JOIN usuarios u ON u.id = v.usuario_id WHERE {$filtro}", $params);
        $itens = Db::select(
            "SELECT u.id, u.nome, u.email, u.telefone, v.papel, v.status, u.ultimo_login_em, v.created_at
               FROM vinculos v JOIN usuarios u ON u.id = v.usuario_id
              WHERE {$filtro}
              ORDER BY u.nome
              LIMIT {$porPagina} OFFSET " . (($pagina - 1) * $porPagina),
            $params
        );
        return Response::data($itens, 200, ['pagina' => $pagina, 'por_pagina' => $porPagina, 'total' => $total, 'paginas' => (int) ceil($total / $porPagina)]);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'nome' => 'required|string|min:3|max:150',
            'email' => 'required|email|max:190',
            'papel' => 'required|in:' . Papel::lista(),
            'telefone' => 'nullable|telefone',
            'cpf' => 'nullable|cpf',
            'data_nascimento' => 'nullable|date',
        ]);
        if (in_array($d['papel'], [Papel::ALUNO, Papel::RESPONSAVEL], true)) {
            throw HttpException::regra('Alunos e responsáveis são cadastrados em /alunos (cadastro escolar completo).', 'use_cadastro_de_alunos');
        }
        $this->exigirPodeGerenciar($d['papel']);
        $papel = $d['papel'];
        unset($d['papel']);
        $id = Db::transacao(fn () => Pessoas::vincularUsuario($d, $papel));
        Auditoria::registrar('criar', 'usuario', $id, null, ['papel' => $papel, 'email' => $d['email']]);
        return Response::criado($this->detalhe($id));
    }

    public function mostrar(Request $req): Response
    {
        return Response::data($this->detalhe($req->id()));
    }

    public function atualizar(Request $req): Response
    {
        $vinculo = $this->vinculo($req->id());
        $this->exigirPodeGerenciar($vinculo['papel']);
        $d = Validator::validar($req->all(), [
            'nome' => 'string|min:3|max:150',
            'telefone' => 'nullable|telefone',
            'email' => 'email|max:190',
            'papel' => 'in:' . implode(',', Papel::FUNCIONARIOS),
        ]);

        if (isset($d['papel']) && $d['papel'] !== $vinculo['papel']) {
            if ((int) $vinculo['usuario_id'] === Context::usuarioId()) {
                throw HttpException::proibido('Você não pode alterar o próprio papel.');
            }
            if (!in_array($vinculo['papel'], Papel::FUNCIONARIOS, true)) {
                throw HttpException::regra('O papel de alunos e responsáveis não pode ser alterado.');
            }
            $this->exigirPodeGerenciar($d['papel']);
            Db::table('vinculos')->where('id', $vinculo['id'])->update(['papel' => $d['papel']]);
        }
        unset($d['papel']);

        // Nome, telefone e e-mail são da PESSOA (valem em todas as escolas dela).
        // A escola só corrige enquanto a conta é exclusiva dela e nunca foi acessada.
        if ($d && !Pessoas::contaExclusiva((int) $vinculo['usuario_id'])) {
            throw HttpException::regra('Os dados pessoais desta conta são mantidos pelo próprio usuário (em Meu perfil).', 'dados_do_usuario');
        }
        if ($d) {
            $antes = Db::first('SELECT nome, telefone, email FROM usuarios WHERE id = ?', [$vinculo['usuario_id']]);
            Db::table('usuarios')->where('id', $vinculo['usuario_id'])->update($d);
            Auditoria::registrar('atualizar', 'usuario', (int) $vinculo['usuario_id'], $antes, $d);
        }
        return Response::data($this->detalhe((int) $vinculo['usuario_id']));
    }

    public function desativar(Request $req): Response
    {
        $vinculo = $this->vinculo($req->id());
        if ((int) $vinculo['usuario_id'] === Context::usuarioId()) {
            throw HttpException::proibido('Você não pode desativar a si mesmo.');
        }
        $this->exigirPodeGerenciar($vinculo['papel']);
        Db::table('vinculos')->where('id', $vinculo['id'])->update(['status' => 'inativo']);
        Tokens::revogarNaEscola((int) $vinculo['usuario_id'], Context::escolaId());
        return Response::data($this->detalhe((int) $vinculo['usuario_id']));
    }

    public function reativar(Request $req): Response
    {
        $vinculo = $this->vinculo($req->id());
        $this->exigirPodeGerenciar($vinculo['papel']);
        // Só volta a "ativo" quem já tinha aceitado o vínculo alguma vez.
        Db::table('vinculos')->where('id', $vinculo['id'])->update(['status' => $vinculo['aceito_em'] !== null ? 'ativo' : 'convidado']);
        return Response::data($this->detalhe((int) $vinculo['usuario_id']));
    }

    public function reenviarConvite(Request $req): Response
    {
        $vinculo = $this->vinculo($req->id());
        $this->exigirPodeGerenciar($vinculo['papel']);
        if ($vinculo['status'] !== 'convidado') {
            throw HttpException::regra('Este usuário já ativou a conta.');
        }
        $usuario = Db::first('SELECT id, nome, email FROM usuarios WHERE id = ?', [$vinculo['usuario_id']]);
        $escola = Db::first('SELECT id, nome FROM escolas WHERE id = ?', [Context::escolaId()]);
        TokensUnicos::enviarConvite($usuario, $escola, $vinculo['papel']);
        return Response::data(['mensagem' => 'Convite reenviado.'], 202);
    }

    /** Foto de qualquer membro da escola (para chat, listas etc.). */
    public function foto(Request $req): Response
    {
        $vinculo = $this->vinculo($req->id());
        if ($vinculo['status'] === 'convidado' && !Pessoas::contaExclusiva($req->id())) {
            throw HttpException::naoEncontrado('Foto não encontrada.');
        }
        return MeController::respostaFoto($req->id());
    }

    private function vinculo(int $usuarioId): array
    {
        return Db::table('vinculos')->where('usuario_id', $usuarioId)->first()
            ?? throw HttpException::naoEncontrado('Usuário não encontrado nesta escola.');
    }

    private function exigirPodeGerenciar(string $papelAlvo): void
    {
        if (!Papel::podeGerenciar((string) Context::papel(), $papelAlvo)) {
            throw HttpException::proibido("Seu papel não permite gerenciar usuários do tipo {$papelAlvo}.");
        }
    }

    private function detalhe(int $usuarioId): array
    {
        $u = Db::first(
            'SELECT u.id, u.nome, u.email, u.telefone, u.data_nascimento, u.cpf_enc, u.foto_arquivo_id, u.ultimo_login_em,
                    v.papel, v.status, v.created_at
               FROM usuarios u JOIN vinculos v ON v.usuario_id = u.id AND v.escola_id = ?
              WHERE u.id = ?',
            [Context::escolaId(), $usuarioId]
        ) ?? throw HttpException::naoEncontrado('Usuário não encontrado nesta escola.');
        // Antes do aceite, conta que já existe na plataforma não expõe dados pessoais.
        if ($u['status'] === 'convidado' && !Pessoas::contaExclusiva($usuarioId)) {
            return ['id' => (int) $u['id'], 'email' => $u['email'], 'nome' => null, 'papel' => $u['papel'], 'status' => $u['status'], 'aguardando_aceite' => true];
        }
        $u['tem_foto'] = $u['foto_arquivo_id'] !== null;
        unset($u['foto_arquivo_id']);
        $u = Pessoas::publico($u);
        if (in_array($u['papel'], Papel::DOCENTES, true)) {
            $u['ofertas'] = Db::select(
                'SELECT o.id, t.nome AS turma, d.nome AS disciplina FROM ofertas o
                   JOIN turmas t ON t.id = o.turma_id JOIN disciplinas d ON d.id = o.disciplina_id
                  WHERE o.escola_id = ? AND o.professor_id = ? AND t.ativo = 1 ORDER BY t.nome, d.nome',
                [Context::escolaId(), $usuarioId]
            );
        }
        return $u;
    }
}
