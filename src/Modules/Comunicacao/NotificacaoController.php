<?php

declare(strict_types=1);

namespace Sam\Modules\Comunicacao;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;

/**
 * Notificações do próprio usuário. O antigo enviarNotificacoes.php aceitava
 * user_id livre no POST e sem login; agora notificações só nascem de eventos
 * do sistema (comunicado, nota, atividade...) via Sam\Dominio\Notificador.
 */
final class NotificacaoController
{
    public function listar(Request $req): Response
    {
        $q = Db::table('notificacoes')->where('usuario_id', Context::usuarioId())->orderBy('id', 'DESC');
        if (filter_var($req->query('nao_lidas'), FILTER_VALIDATE_BOOLEAN)) {
            $q->whereNull('lida_em');
        }
        [$itens, $meta] = $q->paginar($req, 20);
        $meta['nao_lidas'] = Db::table('notificacoes')->where('usuario_id', Context::usuarioId())->whereNull('lida_em')->count();
        return Response::data(Saida::lista($itens), 200, $meta);
    }

    public function marcarLida(Request $req): Response
    {
        Db::table('notificacoes')->where('usuario_id', Context::usuarioId())->where('id', $req->id())->firstOrFail('Notificação não encontrada.');
        Db::table('notificacoes')->where('usuario_id', Context::usuarioId())->where('id', $req->id())->whereNull('lida_em')->update(['lida_em' => Db::agora()]);
        return Response::vazio();
    }

    public function marcarTodas(Request $req): Response
    {
        $total = Db::table('notificacoes')->where('usuario_id', Context::usuarioId())->whereNull('lida_em')->update(['lida_em' => Db::agora()]);
        return Response::data(['marcadas' => $total]);
    }
}
