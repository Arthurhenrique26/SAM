<?php

declare(strict_types=1);

namespace Sam\Modules\Me;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Storage;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;
use Sam\Dominio\Pessoas;
use Sam\Modules\Auth\AuthController;
use Sam\Modules\Auth\Tokens;

/**
 * Perfil do próprio usuário. Corrige o sistema antigo: aqui o usuário NÃO
 * altera e-mail, papel, RM ou escola, só dados pessoais básicos.
 */
final class MeController
{
    public function mostrar(Request $req): Response
    {
        $u = Db::first('SELECT * FROM usuarios WHERE id = ?', [Context::usuarioId()]);
        $dados = [
            'usuario' => Pessoas::publico(Saida::item($u, ['superadmin', 'ativo']) + ['cpf_enc' => $u['cpf_enc']]),
            'papel' => Context::papel(),
            'escola' => null,
            'tem_foto' => $u['foto_arquivo_id'] !== null,
        ];
        unset($dados['usuario']['foto_arquivo_id']);

        if (Context::escolaIdOuNull() !== null) {
            $dados['escola'] = Saida::item(Db::first('SELECT id, slug, nome FROM escolas WHERE id = ?', [Context::escolaId()]));
            if (Context::e(Papel::ALUNO)) {
                $aluno = Db::table('alunos')->where('usuario_id', Context::usuarioId())->first();
                if ($aluno) {
                    $turma = Db::first(
                        "SELECT t.id, t.nome, t.serie, t.turno FROM matriculas m JOIN turmas t ON t.id = m.turma_id
                          WHERE m.escola_id = ? AND m.aluno_id = ? AND m.status = 'ativa' ORDER BY m.id DESC LIMIT 1",
                        [Context::escolaId(), $aluno['id']]
                    );
                    $dados['aluno'] = ['id' => (int) $aluno['id'], 'rm' => $aluno['rm'], 'nome' => $aluno['nome'], 'turma' => $turma];
                }
            }
            if (Context::e(Papel::RESPONSAVEL)) {
                $ids = Acesso::filhosIds();
                $dados['alunos'] = $ids ? Db::table('alunos')->select('id', 'nome', 'rm')->whereIn('id', $ids)->orderBy('nome')->get() : [];
            }
        }
        return Response::data($dados);
    }

    public function atualizar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'nome' => 'string|min:3|max:150',
            'telefone' => 'nullable|telefone',
            'data_nascimento' => 'nullable|date',
            'preferencias' => 'array',
            'preferencias.email_notificacoes' => 'bool',
        ]);
        if (isset($d['preferencias'])) {
            $atual = json_decode((string) Db::valor('SELECT preferencias FROM usuarios WHERE id = ?', [Context::usuarioId()]), true) ?: [];
            $d['preferencias'] = array_merge($atual, $d['preferencias']);
        }
        if ($d) {
            Db::table('usuarios')->where('id', Context::usuarioId())->update($d);
        }
        return $this->mostrar($req);
    }

    public function trocarSenha(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'senha_atual' => 'required|string|max:200',
            'nova_senha' => 'required|senha|max:200',
        ]);
        $hash = Db::valor('SELECT senha_hash FROM usuarios WHERE id = ?', [Context::usuarioId()]);
        if (!$hash || !password_verify($d['senha_atual'], $hash)) {
            throw HttpException::invalido(['senha_atual' => ['Senha atual incorreta.']]);
        }
        if (password_verify($d['nova_senha'], $hash)) {
            throw HttpException::invalido(['nova_senha' => ['A nova senha deve ser diferente da atual.']]);
        }
        Db::executar('UPDATE usuarios SET senha_hash = ?, senha_alterada_em = ? WHERE id = ?', [
            password_hash($d['nova_senha'], PASSWORD_DEFAULT), Db::agora(), Context::usuarioId(),
        ]);
        // Encerra as outras sessões; mantém a atual.
        Tokens::revogarTodos(Context::usuarioId(), Context::tokenId());
        Auditoria::registrar('senha_alterada', 'usuario', Context::usuarioId());
        return Response::vazio();
    }

    public function escolas(Request $req): Response
    {
        return Response::data(array_map(fn ($v) => [
            'id' => (int) $v['escola_id'], 'slug' => $v['slug'], 'nome' => $v['nome'], 'papel' => $v['papel'],
        ], AuthController::vinculosAtivos(Context::usuarioId())));
    }

    public function enviarFoto(Request $req): Response
    {
        $arquivo = $req->file('foto') ?? throw HttpException::invalido(['foto' => ['Envie a imagem no campo "foto".']]);
        $novo = Storage::salvarUpload($arquivo, 'fotos', Storage::IMAGENS);
        $anterior = Db::valor('SELECT foto_arquivo_id FROM usuarios WHERE id = ?', [Context::usuarioId()]);
        Db::executar('UPDATE usuarios SET foto_arquivo_id = ? WHERE id = ?', [$novo['id'], Context::usuarioId()]);
        if ($anterior) {
            self::removerArquivoDeFoto((int) $anterior);
        }
        return Response::data(['tem_foto' => true]);
    }

    public function foto(Request $req): Response
    {
        return self::respostaFoto(Context::usuarioId());
    }

    public function removerFoto(Request $req): Response
    {
        $anterior = Db::valor('SELECT foto_arquivo_id FROM usuarios WHERE id = ?', [Context::usuarioId()]);
        Db::executar('UPDATE usuarios SET foto_arquivo_id = NULL WHERE id = ?', [Context::usuarioId()]);
        if ($anterior) {
            self::removerArquivoDeFoto((int) $anterior);
        }
        return Response::vazio();
    }

    /** A foto é do usuário (global); pode ter sido enviada em outra escola. */
    public static function respostaFoto(int $usuarioId): Response
    {
        $arquivo = Db::first(
            'SELECT a.* FROM usuarios u JOIN arquivos a ON a.id = u.foto_arquivo_id WHERE u.id = ?',
            [$usuarioId]
        ) ?? throw HttpException::naoEncontrado('Usuário sem foto.');
        return Storage::respostaDe($arquivo, true);
    }

    private static function removerArquivoDeFoto(int $arquivoId): void
    {
        $arquivo = Db::first('SELECT * FROM arquivos WHERE id = ?', [$arquivoId]);
        if ($arquivo) {
            Db::executar('DELETE FROM arquivos WHERE id = ?', [$arquivoId]);
            @unlink(Storage::$raiz . '/' . $arquivo['caminho']);
        }
    }
}
