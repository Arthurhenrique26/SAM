<?php

declare(strict_types=1);

namespace Sam\Modules\Comunicacao;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;
use Sam\Dominio\Notificador;

/** Comunicados com público-alvo (tabela publicacoes, categoria 'comunicado'). Antes a tela existia sem back-end. */
final class ComunicadoController
{
    public function listar(Request $req): Response
    {
        [$filtro, $params] = Publico::filtroSql('c');
        $porPagina = min(50, max(1, (int) ($req->query('por_pagina') ?? 20)));
        $pagina = max(1, (int) ($req->query('pagina') ?? 1));
        $base = "FROM publicacoes c JOIN usuarios u ON u.id = c.autor_id LEFT JOIN turmas t ON t.id = c.turma_id
                 WHERE c.escola_id = ? AND c.categoria = 'comunicado' AND c.publicado = 1 AND c.publicado_em <= ? AND {$filtro}";
        $todos = [Context::escolaId(), Db::agora(), ...$params];
        $total = (int) Db::valor("SELECT COUNT(*) {$base}", $todos);
        $itens = Db::select(
            "SELECT c.id, c.titulo, c.corpo, c.publico, c.papel, c.turma_id, t.nome AS turma, c.autor_id, u.nome AS autor, c.publicado_em
             {$base} ORDER BY c.publicado_em DESC LIMIT {$porPagina} OFFSET " . (($pagina - 1) * $porPagina),
            $todos
        );
        return Response::data($itens, 200, ['pagina' => $pagina, 'por_pagina' => $porPagina, 'total' => $total, 'paginas' => (int) ceil($total / $porPagina)]);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'titulo' => 'required|string|min:3|max:150',
            'corpo' => 'required|string|max:20000',
            'enviar_email' => 'bool',
        ] + Publico::REGRAS);
        Publico::validar($d);
        $email = $d['enviar_email'] ?? false;
        unset($d['enviar_email']);

        $id = Db::table('publicacoes')->insert($d + ['categoria' => 'comunicado', 'autor_id' => Context::usuarioId(), 'publicado_em' => Db::agora(), 'created_at' => Db::agora()]);
        $destinatarios = array_diff(Notificador::publico($d['publico'], $d['papel'], $d['turma_id']), [Context::usuarioId()]);
        Notificador::enviar($destinatarios, 'comunicado', $d['titulo'], mb_substr($d['corpo'], 0, 500), 'comunicado', $id, $email);
        $req->params['id'] = (string) $id;
        return $this->mostrar($req)->comStatus(201);
    }

    public function mostrar(Request $req): Response
    {
        [$filtro, $params] = Publico::filtroSql('c');
        $item = Db::first(
            "SELECT c.*, u.nome AS autor, t.nome AS turma FROM publicacoes c JOIN usuarios u ON u.id = c.autor_id LEFT JOIN turmas t ON t.id = c.turma_id
              WHERE c.escola_id = ? AND c.categoria = 'comunicado' AND c.id = ? AND {$filtro}",
            [Context::escolaId(), $req->id(), ...$params]
        ) ?? throw HttpException::naoEncontrado('Comunicado não encontrado.');
        return Response::data(Saida::item($item));
    }

    public function remover(Request $req): Response
    {
        $item = Db::table('publicacoes')->where('categoria', 'comunicado')->findOrFail($req->id(), 'Comunicado não encontrado.');
        if ((int) $item['autor_id'] !== Context::usuarioId() && !Context::e(...Papel::GESTAO)) {
            throw HttpException::proibido('Só o autor ou a direção pode remover o comunicado.');
        }
        Db::table('publicacoes')->where('id', $item['id'])->delete();
        return Response::vazio();
    }
}
