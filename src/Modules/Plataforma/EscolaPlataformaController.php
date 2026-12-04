<?php

declare(strict_types=1);

namespace Sam\Modules\Plataforma;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;
use Sam\Dominio\Etapas;
use Sam\Dominio\Pessoas;

/** Onboarding de escolas (tenants). Só o superadmin da plataforma acessa. */
final class EscolaPlataformaController
{
    private const CAMPOS = [
        'nome' => 'string|min:3|max:150',
        'cnpj' => 'nullable|string|max:18',
        'email' => 'nullable|email|max:190',
        'telefone' => 'nullable|telefone',
        'endereco' => 'nullable|string|max:255',
        'cidade' => 'nullable|string|max:100',
        'uf' => 'nullable|string|min:2|max:2',
        'plano' => 'string|max:30',
    ];

    public function listar(Request $req): Response
    {
        $q = Db::table('escolas')->busca($req->query('busca'), 'nome', 'slug')->orderBy('nome');
        if ($req->query('status')) {
            $q->where('status', $req->query('status'));
        }
        [$itens, $meta] = $q->paginar($req);
        return Response::data($itens, 200, $meta);
    }

    public function mostrar(Request $req): Response
    {
        $escola = Db::table('escolas')->findOrFail($req->id(), 'Escola não encontrada.');
        $escola['totais'] = Db::first(
            "SELECT SUM(papel = 'aluno') AS alunos, SUM(papel IN ('professor','coordenador','diretor','secretaria')) AS funcionarios
               FROM vinculos WHERE escola_id = ? AND status <> 'inativo'",
            [$escola['id']]
        );
        return Response::data($escola);
    }

    /** Cria a escola e convida o primeiro diretor. */
    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), ['slug' => 'required|slug|max:60'] + self::CAMPOS + [
            'diretor' => 'required|array',
            'diretor.nome' => 'required|string|min:3|max:150',
            'diretor.email' => 'required|email|max:190',
        ]);
        if (!isset($d['nome'])) {
            throw HttpException::invalido(['nome' => ['Campo obrigatório.']]);
        }
        $diretor = $d['diretor'];
        unset($d['diretor']);
        if (isset($d['cnpj'])) {
            $d['cnpj'] = preg_replace('/\D/', '', $d['cnpj']);
        }

        $escola = Db::transacao(function () use ($d, $diretor) {
            $id = Db::inserir('escolas', $d + ['created_at' => Db::agora()]);
            Etapas::criarPadroes($id);
            $usuario = Context::usuario();
            Context::definir($usuario, $id, null, Context::tokenId());
            Pessoas::vincularUsuario($diretor, Papel::DIRETOR);
            Auditoria::registrar('criar', 'escola', $id, null, $d);
            Context::definir($usuario, null, null, Context::tokenId());
            return Db::table('escolas')->find($id);
        });
        return Response::criado($escola);
    }

    public function atualizar(Request $req): Response
    {
        $escola = Db::table('escolas')->findOrFail($req->id(), 'Escola não encontrada.');
        $d = Validator::validar($req->all(), self::CAMPOS + ['status' => 'in:ativa,suspensa,cancelada']);
        if (isset($d['cnpj'])) {
            $d['cnpj'] = preg_replace('/\D/', '', $d['cnpj']);
        }
        Db::table('escolas')->where('id', $escola['id'])->update($d);
        Auditoria::registrar('atualizar', 'escola', (int) $escola['id'], $escola, $d);
        return Response::data(Db::table('escolas')->find((int) $escola['id']));
    }

    public function convidarDiretor(Request $req): Response
    {
        $escola = Db::table('escolas')->findOrFail($req->id(), 'Escola não encontrada.');
        $d = Validator::validar($req->all(), [
            'nome' => 'required|string|min:3|max:150',
            'email' => 'required|email|max:190',
        ]);
        $usuario = Context::usuario();
        Context::definir($usuario, (int) $escola['id'], null, Context::tokenId());
        $id = Pessoas::vincularUsuario($d, Papel::DIRETOR);
        Context::definir($usuario, null, null, Context::tokenId());
        return Response::criado(['usuario_id' => $id]);
    }
}
