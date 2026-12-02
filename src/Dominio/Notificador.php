<?php

declare(strict_types=1);

namespace Sam\Dominio;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\Fila;
use Sam\Core\Papel;

/** Cria notificações in-app e, conforme a preferência do usuário, e-mail (via fila). */
final class Notificador
{
    /** @param int[] $usuarioIds */
    public static function enviar(array $usuarioIds, string $tipo, string $titulo, ?string $mensagem = null, ?string $refTipo = null, ?int $refId = null, bool $email = false): int
    {
        $usuarioIds = array_values(array_unique(array_filter(array_map('intval', $usuarioIds))));
        if (!$usuarioIds) {
            return 0;
        }
        $agora = Db::agora();
        foreach (array_chunk($usuarioIds, 500) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $uid) {
                $valores[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, Context::escolaId(), $uid, $tipo, mb_substr($titulo, 0, 150), $mensagem, $refTipo, $refId, $agora);
            }
            Db::executar(
                'INSERT INTO notificacoes (escola_id, usuario_id, tipo, titulo, mensagem, referencia_tipo, referencia_id, created_at) VALUES ' . implode(',', $valores),
                $params
            );
        }

        if (\Sam\Nuvem\Push::ativo()) {
            foreach (array_chunk($usuarioIds, 500) as $lote) {
                Fila::enfileirar('push', [
                    'usuarios' => $lote,
                    'titulo' => $titulo,
                    'corpo' => $mensagem,
                    'dados' => ['tipo' => $tipo, 'referencia_tipo' => $refTipo, 'referencia_id' => $refId, 'escola_id' => Context::escolaId()],
                ]);
            }
        }

        if ($email) {
            $destinatarios = Db::select(
                'SELECT email, nome, preferencias FROM usuarios WHERE ativo = 1 AND senha_hash IS NOT NULL AND id IN (' . Db::marcadores($usuarioIds) . ')',
                $usuarioIds
            );
            foreach ($destinatarios as $u) {
                $pref = json_decode((string) $u['preferencias'], true) ?: [];
                if (($pref['email_notificacoes'] ?? true) === true) {
                    Fila::email($u['email'], $titulo, "Olá, {$u['nome']}!\n\n" . ($mensagem ?? $titulo));
                }
            }
        }
        return count($usuarioIds);
    }

    /**
     * Usuários (com login) de um público-alvo:
     * escola = todos os vínculos ativos; papel = vínculos com o papel;
     * turma = alunos matriculados, seus responsáveis e os professores da turma.
     */
    public static function publico(string $publico, ?string $papel = null, ?int $turmaId = null): array
    {
        $escola = Context::escolaId();
        $ids = match ($publico) {
            'escola' => Db::select("SELECT usuario_id FROM vinculos WHERE escola_id = ? AND status = 'ativo'", [$escola]),
            'papel' => Db::select("SELECT usuario_id FROM vinculos WHERE escola_id = ? AND status = 'ativo' AND papel = ?", [$escola, $papel]),
            'turma' => Db::select(
                "SELECT a.usuario_id FROM matriculas m JOIN alunos a ON a.id = m.aluno_id
                  WHERE m.escola_id = ? AND m.turma_id = ? AND m.status = 'ativa' AND a.usuario_id IS NOT NULL
                 UNION
                 SELECT r.usuario_id FROM matriculas m
                   JOIN aluno_responsavel ar ON ar.aluno_id = m.aluno_id
                   JOIN responsaveis r ON r.id = ar.responsavel_id
                  WHERE m.escola_id = ? AND m.turma_id = ? AND m.status = 'ativa' AND ar.pedagogico = 1 AND r.usuario_id IS NOT NULL
                 UNION
                 SELECT o.professor_id FROM ofertas o WHERE o.escola_id = ? AND o.turma_id = ? AND o.professor_id IS NOT NULL",
                [$escola, $turmaId, $escola, $turmaId, $escola, $turmaId]
            ),
            default => [],
        };
        return array_map('intval', array_column($ids, 'usuario_id'));
    }

    /** O usuário logado faz parte do público-alvo? (para listar comunicados/enquetes) */
    public static function noPublico(array $item): bool
    {
        if (Context::e(...Papel::EQUIPE)) {
            return true;
        }
        return match ($item['publico']) {
            'escola' => true,
            'papel' => $item['papel'] === Context::papel(),
            'turma' => Acesso::podeVerTurma((int) $item['turma_id']),
            default => false,
        };
    }

    /** Usuários da equipe (para avisar sobre novas solicitações). */
    public static function equipe(array $papeis = Papel::EQUIPE): array
    {
        return array_map('intval', Db::table('vinculos')->where('status', 'ativo')->whereIn('papel', $papeis)->pluck('usuario_id'));
    }
}
