<?php

declare(strict_types=1);

namespace Sam\Modules\Comunicacao;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;

/**
 * Chat por conversas (direta ou grupo de turma), consumido por polling
 * (?apos_id=). Regras de quem fala com quem:
 * - equipe fala com qualquer membro da escola;
 * - professor fala com equipe, outros professores, e alunos/responsáveis das suas turmas;
 * - aluno e responsável falam com a equipe e com os professores das suas turmas.
 * Para tempo real, troque o polling por WebSocket mantendo estas regras.
 */
final class ChatController
{
    public function contatos(Request $req): Response
    {
        $ids = $this->contatosPermitidos();
        $ids = array_values(array_diff($ids, [Context::usuarioId()]));
        if (!$ids) {
            return Response::data([]);
        }
        $where = 'v.escola_id = ? AND v.status = \'ativo\' AND u.id IN (' . Db::marcadores($ids) . ')';
        $params = [Context::escolaId(), ...$ids];
        if ($req->query('busca')) {
            $where .= ' AND u.nome LIKE ?';
            $params[] = '%' . addcslashes((string) $req->query('busca'), '%_\\') . '%';
        }
        return Response::data(Db::select(
            "SELECT u.id, u.nome, v.papel, u.foto_arquivo_id IS NOT NULL AS tem_foto FROM usuarios u JOIN vinculos v ON v.usuario_id = u.id
              WHERE {$where} ORDER BY u.nome LIMIT 200",
            $params
        ));
    }

    public function listar(Request $req): Response
    {
        $linhas = Db::select(
            'SELECT c.id, c.tipo, c.titulo, c.turma_id, c.ultima_mensagem_em,
                    (SELECT COUNT(*) FROM mensagens m WHERE m.conversa_id = c.id AND m.id > p.ultima_lida_id AND m.autor_id <> ?) AS nao_lidas,
                    (SELECT m.texto FROM mensagens m WHERE m.conversa_id = c.id ORDER BY m.id DESC LIMIT 1) AS ultima_mensagem
               FROM conversa_participantes p JOIN conversas c ON c.id = p.conversa_id
              WHERE p.escola_id = ? AND p.usuario_id = ?
              ORDER BY c.ultima_mensagem_em IS NULL, c.ultima_mensagem_em DESC
              LIMIT 100',
            [Context::usuarioId(), Context::escolaId(), Context::usuarioId()]
        );
        foreach ($linhas as &$c) {
            $c['participantes'] = Db::select(
                'SELECT u.id, u.nome FROM conversa_participantes p JOIN usuarios u ON u.id = p.usuario_id WHERE p.conversa_id = ? AND p.usuario_id <> ? LIMIT 5',
                [$c['id'], Context::usuarioId()]
            );
            if ($c['tipo'] === 'direta' && !$c['titulo']) {
                $c['titulo'] = $c['participantes'][0]['nome'] ?? 'Conversa';
            }
        }
        return Response::data($linhas);
    }

    /** {usuario_id} abre (ou reaproveita) conversa direta; {turma_id} cria grupo da turma. */
    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'usuario_id' => 'int',
            'turma_id' => 'int',
            'titulo' => 'nullable|string|max:150',
        ]);
        if (isset($d['usuario_id'])) {
            return $this->criarDireta($d['usuario_id']);
        }
        if (isset($d['turma_id'])) {
            return $this->criarGrupoTurma($d['turma_id'], $d['titulo'] ?? null);
        }
        throw HttpException::invalido(['usuario_id' => ['Informe usuario_id (conversa direta) ou turma_id (grupo da turma).']]);
    }

    public function mensagens(Request $req): Response
    {
        $this->exigirParticipante($req->id());
        $where = 'conversa_id = ?';
        $params = [$req->id()];
        $ordem = 'DESC';
        if ($req->queryInt('apos_id') !== null) {
            $where .= ' AND m.id > ?';
            $params[] = $req->queryInt('apos_id');
            $ordem = 'ASC';
        } elseif ($req->queryInt('antes_id') !== null) {
            $where .= ' AND m.id < ?';
            $params[] = $req->queryInt('antes_id');
        }
        $msgs = Db::select(
            "SELECT m.id, m.autor_id, u.nome AS autor, m.texto, m.created_at
               FROM mensagens m JOIN usuarios u ON u.id = m.autor_id
              WHERE m.{$where} ORDER BY m.id {$ordem} LIMIT 50",
            $params
        );
        if ($ordem === 'DESC') {
            $msgs = array_reverse($msgs);
        }
        return Response::data($msgs);
    }

    public function enviar(Request $req): Response
    {
        $participante = $this->exigirParticipante($req->id());
        $d = Validator::validar($req->all(), ['texto' => 'required|string|max:5000']);
        $id = Db::transacao(function () use ($req, $d, $participante) {
            $id = Db::table('mensagens')->insert([
                'conversa_id' => $req->id(),
                'autor_id' => Context::usuarioId(),
                'texto' => $d['texto'],
                'created_at' => Db::agora(),
            ]);
            Db::table('conversas')->where('id', $req->id())->update(['ultima_mensagem_em' => Db::agora()]);
            Db::table('conversa_participantes')->where('id', $participante['id'])->update(['ultima_lida_id' => $id]);
            return $id;
        });
        return Response::criado(Db::first(
            'SELECT m.id, m.autor_id, u.nome AS autor, m.texto, m.created_at FROM mensagens m JOIN usuarios u ON u.id = m.autor_id WHERE m.id = ?',
            [$id]
        ));
    }

    public function marcarLida(Request $req): Response
    {
        $participante = $this->exigirParticipante($req->id());
        $ultima = (int) Db::valor('SELECT COALESCE(MAX(id), 0) FROM mensagens WHERE conversa_id = ?', [$req->id()]);
        Db::table('conversa_participantes')->where('id', $participante['id'])->update(['ultima_lida_id' => $ultima]);
        return Response::vazio();
    }

    private function criarDireta(int $outroId): Response
    {
        if ($outroId === Context::usuarioId()) {
            throw HttpException::invalido(['usuario_id' => ['Escolha outra pessoa.']]);
        }
        if (!in_array($outroId, $this->contatosPermitidos(), true)) {
            throw HttpException::proibido('Você não pode iniciar conversa com este usuário.');
        }
        $chave = min($outroId, Context::usuarioId()) . '-' . max($outroId, Context::usuarioId());
        $existente = Db::table('conversas')->where('chave_direta', $chave)->first();
        if ($existente) {
            return Response::data(['id' => (int) $existente['id'], 'tipo' => 'direta']);
        }
        $id = Db::transacao(function () use ($chave, $outroId) {
            $id = Db::table('conversas')->insert(['tipo' => 'direta', 'chave_direta' => $chave, 'criado_por' => Context::usuarioId(), 'created_at' => Db::agora()]);
            foreach ([Context::usuarioId(), $outroId] as $uid) {
                Db::table('conversa_participantes')->insert(['conversa_id' => $id, 'usuario_id' => $uid]);
            }
            return $id;
        });
        return Response::criado(['id' => $id, 'tipo' => 'direta']);
    }

    private function criarGrupoTurma(int $turmaId, ?string $titulo): Response
    {
        if (!Context::e(...Papel::FUNCIONARIOS)) {
            throw HttpException::proibido('Só professores e equipe criam grupos de turma.');
        }
        $turma = Acesso::turma($turmaId);
        $membros = array_map('intval', array_column(Db::select(
            "SELECT a.usuario_id AS id FROM matriculas m JOIN alunos a ON a.id = m.aluno_id
              WHERE m.escola_id = ? AND m.turma_id = ? AND m.status = 'ativa' AND a.usuario_id IS NOT NULL
             UNION SELECT professor_id FROM ofertas WHERE escola_id = ? AND turma_id = ? AND professor_id IS NOT NULL",
            [Context::escolaId(), $turmaId, Context::escolaId(), $turmaId]
        ), 'id'));
        $membros = array_values(array_unique([...$membros, Context::usuarioId()]));
        $id = Db::transacao(function () use ($turma, $titulo, $membros) {
            $id = Db::table('conversas')->insert([
                'tipo' => 'grupo',
                'titulo' => $titulo ?? "Turma {$turma['nome']}",
                'turma_id' => $turma['id'],
                'criado_por' => Context::usuarioId(),
                'created_at' => Db::agora(),
            ]);
            foreach ($membros as $uid) {
                Db::table('conversa_participantes')->insert(['conversa_id' => $id, 'usuario_id' => $uid]);
            }
            return $id;
        });
        return Response::criado(['id' => $id, 'tipo' => 'grupo', 'participantes' => count($membros)]);
    }

    /**
     * Participante E ainda autorizado: quem saiu da turma (transferência,
     * troca de professor) perde o grupo, e conversas diretas respeitam as
     * regras de contato atuais, não as da época em que foram criadas.
     */
    private function exigirParticipante(int $conversaId): array
    {
        $participante = Db::table('conversa_participantes')->where('conversa_id', $conversaId)->where('usuario_id', Context::usuarioId())->first()
            ?? throw HttpException::naoEncontrado('Conversa não encontrada.');
        if (Context::e(...Papel::EQUIPE)) {
            return $participante;
        }
        $conversa = Db::table('conversas')->findOrFail($conversaId, 'Conversa não encontrada.');
        if ($conversa['tipo'] === 'direta') {
            $outro = (int) Db::valor('SELECT usuario_id FROM conversa_participantes WHERE conversa_id = ? AND usuario_id <> ? LIMIT 1', [$conversaId, Context::usuarioId()]);
            $permitido = $outro && in_array($outro, $this->contatosPermitidos(), true);
        } else {
            $permitido = $conversa['turma_id'] === null
                || (int) $conversa['criado_por'] === Context::usuarioId()
                || in_array((int) $conversa['turma_id'], Acesso::turmasVisiveis(), true);
        }
        if (!$permitido) {
            if ($conversa['tipo'] === 'grupo') {
                Db::table('conversa_participantes')->where('id', $participante['id'])->delete();
            }
            throw HttpException::naoEncontrado('Conversa não encontrada.');
        }
        return $participante;
    }

    /** IDs de usuários com quem o usuário logado pode conversar. */
    private function contatosPermitidos(): array
    {
        $escola = Context::escolaId();
        $equipe = "SELECT usuario_id FROM vinculos WHERE escola_id = ? AND status = 'ativo' AND papel IN ('diretor','coordenador','secretaria')";
        if (Context::e(...Papel::EQUIPE)) {
            $sql = "SELECT usuario_id FROM vinculos WHERE escola_id = ? AND status = 'ativo'";
            $params = [$escola];
        } elseif (Context::e(Papel::PROFESSOR)) {
            $turmas = Acesso::turmasVisiveis() ?: [0];
            $in = Db::marcadores($turmas);
            $sql = "{$equipe}
                    UNION SELECT usuario_id FROM vinculos WHERE escola_id = ? AND status = 'ativo' AND papel = 'professor'
                    UNION SELECT a.usuario_id FROM matriculas m JOIN alunos a ON a.id = m.aluno_id
                           WHERE m.escola_id = ? AND m.status = 'ativa' AND a.usuario_id IS NOT NULL AND m.turma_id IN ({$in})
                    UNION SELECT r.usuario_id FROM matriculas m JOIN aluno_responsavel ar ON ar.aluno_id = m.aluno_id
                           JOIN responsaveis r ON r.id = ar.responsavel_id
                           WHERE m.escola_id = ? AND m.status = 'ativa' AND ar.pedagogico = 1 AND r.usuario_id IS NOT NULL AND m.turma_id IN ({$in})";
            $params = [$escola, $escola, $escola, ...$turmas, $escola, ...$turmas];
        } else {
            $turmas = Acesso::turmasVisiveis() ?: [0];
            $sql = "{$equipe} UNION SELECT professor_id FROM ofertas WHERE escola_id = ? AND professor_id IS NOT NULL AND turma_id IN (" . Db::marcadores($turmas) . ')';
            $params = [$escola, $escola, ...$turmas];
        }
        return array_map('intval', array_column(Db::select($sql, $params), 'usuario_id'));
    }
}
