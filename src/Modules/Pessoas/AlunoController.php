<?php

declare(strict_types=1);

namespace Sam\Modules\Pessoas;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Crypto;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;
use Sam\Dominio\Pessoas;

/**
 * Cadastro escolar do aluno, responsáveis e contatos de emergência.
 * O RM é gerado pelo sistema e só a equipe altera (antes o aluno editava o próprio RM).
 */
final class AlunoController
{
    private const CAMPOS = [
        'nome' => 'string|min:3|max:150',
        'nome_social' => 'nullable|string|max:150',
        'data_nascimento' => 'nullable|date',
        'genero' => 'nullable|string|max:30',
        'cpf' => 'nullable|cpf',
        'email' => 'nullable|email|max:190',
        'telefone' => 'nullable|telefone',
        'endereco' => 'nullable|string|max:255',
        'necessidades_especiais' => 'nullable|string|max:2000',
        'observacoes' => 'nullable|string|max:2000',
    ];

    public function listar(Request $req): Response
    {
        $where = ['a.escola_id = ?'];
        $params = [Context::escolaId()];
        if (Context::e(Papel::PROFESSOR)) {
            $where[] = "EXISTS (SELECT 1 FROM matriculas m2 JOIN ofertas o ON o.turma_id = m2.turma_id
                                 WHERE m2.aluno_id = a.id AND m2.status = 'ativa' AND o.professor_id = ?)";
            $params[] = Context::usuarioId();
        }
        if ($req->query('busca')) {
            $where[] = '(a.nome LIKE ? OR a.rm LIKE ?)';
            $like = '%' . addcslashes((string) $req->query('busca'), '%_\\') . '%';
            array_push($params, $like, $like);
        }
        if ($req->query('status')) {
            $where[] = 'a.status = ?';
            $params[] = $req->query('status');
        }
        if ($req->queryInt('turma_id') !== null) {
            $where[] = "EXISTS (SELECT 1 FROM matriculas m3 WHERE m3.aluno_id = a.id AND m3.turma_id = ? AND m3.status = 'ativa')";
            $params[] = $req->queryInt('turma_id');
        }
        $filtro = implode(' AND ', $where);
        $porPagina = min(100, max(1, (int) ($req->query('por_pagina') ?? 20)));
        $pagina = max(1, (int) ($req->query('pagina') ?? 1));
        $total = (int) Db::valor("SELECT COUNT(*) FROM alunos a WHERE {$filtro}", $params);
        $itens = Db::select(
            "SELECT a.id, a.rm, a.nome, a.nome_social, a.status, a.usuario_id IS NOT NULL AS tem_acesso,
                    (SELECT t.nome FROM matriculas m JOIN turmas t ON t.id = m.turma_id
                      WHERE m.aluno_id = a.id AND m.status = 'ativa' ORDER BY m.id DESC LIMIT 1) AS turma
               FROM alunos a
              WHERE {$filtro}
              ORDER BY a.nome
              LIMIT {$porPagina} OFFSET " . (($pagina - 1) * $porPagina),
            $params
        );
        return Response::data(Saida::lista($itens, ['tem_acesso']), 200, ['pagina' => $pagina, 'por_pagina' => $porPagina, 'total' => $total, 'paginas' => (int) ceil($total / $porPagina)]);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), ['nome' => 'required|string|min:3|max:150', 'rm' => 'string|max:30'] + self::CAMPOS + [
            'criar_acesso' => 'bool',
            'turma_id' => 'int',
        ]);
        $criarAcesso = $d['criar_acesso'] ?? false;
        $turmaId = $d['turma_id'] ?? null;
        unset($d['criar_acesso'], $d['turma_id']);
        if ($criarAcesso && empty($d['email'])) {
            throw HttpException::invalido(['email' => ['Informe o e-mail para criar o acesso do aluno.']]);
        }
        if (isset($d['cpf']) && Db::table('alunos')->where('cpf_hash', Crypto::indice($d['cpf']))->exists()) {
            throw HttpException::conflito('Já existe um aluno com este CPF.');
        }

        $id = Db::transacao(function () use ($d, $criarAcesso, $turmaId) {
            $d['rm'] ??= Pessoas::gerarRm();
            Pessoas::colunasCpf($d);
            $id = Db::table('alunos')->insert($d + ['created_at' => Db::agora()]);
            if ($criarAcesso) {
                $usuarioId = Pessoas::vincularUsuario(['nome' => $d['nome'], 'email' => $d['email']], Papel::ALUNO);
                Db::table('alunos')->where('id', $id)->update(['usuario_id' => $usuarioId]);
            }
            if ($turmaId !== null) {
                MatriculaController::matricular($id, $turmaId, date('Y-m-d'));
            }
            Auditoria::registrar('criar', 'aluno', $id, null, ['nome' => $d['nome'], 'rm' => $d['rm']]);
            return $id;
        });
        $req->params['id'] = (string) $id;
        return $this->mostrar($req)->comStatus(201);
    }

    public function mostrar(Request $req): Response
    {
        $aluno = Acesso::aluno($req->id());
        $saida = Pessoas::publico($aluno, Context::e(...Papel::EQUIPE));
        $saida['tem_acesso'] = $aluno['usuario_id'] !== null;
        $saida['matricula_atual'] = Db::first(
            "SELECT m.id, m.turma_id, t.nome AS turma, m.ano_letivo_id, al.ano, m.data_inicio
               FROM matriculas m JOIN turmas t ON t.id = m.turma_id JOIN anos_letivos al ON al.id = m.ano_letivo_id
              WHERE m.escola_id = ? AND m.aluno_id = ? AND m.status = 'ativa' ORDER BY m.id DESC LIMIT 1",
            [Context::escolaId(), $aluno['id']]
        );
        if (Context::e(Papel::PROFESSOR)) {
            // Professor vê o necessário para a aula, não os dados pessoais completos.
            $saida = array_intersect_key($saida, array_flip(['id', 'rm', 'nome', 'nome_social', 'necessidades_especiais', 'status', 'matricula_atual']));
        }
        return Response::data($saida);
    }

    public function atualizar(Request $req): Response
    {
        $aluno = Db::table('alunos')->findOrFail($req->id(), 'Aluno não encontrado.');
        $d = Validator::validar($req->all(), self::CAMPOS + [
            'rm' => 'string|max:30',
            'status' => 'in:ativo,inativo,transferido,formado',
        ]);
        if (isset($d['cpf']) && Db::table('alunos')->where('cpf_hash', Crypto::indice($d['cpf']))->where('id', '!=', $aluno['id'])->exists()) {
            throw HttpException::conflito('Já existe um aluno com este CPF.');
        }
        Pessoas::colunasCpf($d);
        Db::table('alunos')->where('id', $aluno['id'])->update($d);
        Auditoria::registrar('atualizar', 'aluno', (int) $aluno['id'], $aluno, $d);
        return $this->mostrar($req);
    }

    /** Cria o login do aluno (convite por e-mail). */
    public function criarAcesso(Request $req): Response
    {
        $aluno = Db::table('alunos')->findOrFail($req->id(), 'Aluno não encontrado.');
        if ($aluno['usuario_id'] !== null) {
            throw HttpException::conflito('Este aluno já tem acesso.');
        }
        $d = Validator::validar($req->all(), ['email' => 'required|email|max:190']);
        Db::transacao(function () use ($aluno, $d) {
            $usuarioId = Pessoas::vincularUsuario(['nome' => $aluno['nome'], 'email' => $d['email']], Papel::ALUNO);
            Db::table('alunos')->where('id', $aluno['id'])->update(['usuario_id' => $usuarioId, 'email' => $aluno['email'] ?? $d['email']]);
        });
        return $this->mostrar($req);
    }

    public function responsaveis(Request $req): Response
    {
        $aluno = Acesso::aluno($req->id());
        if (Context::e(Papel::PROFESSOR)) {
            throw HttpException::proibido('Dados de responsáveis são restritos à secretaria e à direção.');
        }
        $linhas = Db::select(
            'SELECT r.id, r.nome, r.email, r.telefone, r.cpf_enc, r.usuario_id IS NOT NULL AS tem_acesso,
                    ar.parentesco, ar.financeiro, ar.pedagogico, ar.contato_emergencia
               FROM aluno_responsavel ar JOIN responsaveis r ON r.id = ar.responsavel_id
              WHERE ar.escola_id = ? AND ar.aluno_id = ?
              ORDER BY r.nome',
            [Context::escolaId(), $aluno['id']]
        );
        return Response::data(array_map(fn ($r) => Pessoas::publico(Saida::item($r, ['tem_acesso', 'financeiro', 'pedagogico', 'contato_emergencia']) + ['cpf_enc' => $r['cpf_enc']]), $linhas));
    }

    /**
     * Liga um responsável ao aluno. Reaproveita o cadastro existente (por id,
     * CPF ou e-mail), para irmãos compartilharem o mesmo responsável.
     */
    public function adicionarResponsavel(Request $req): Response
    {
        $aluno = Db::table('alunos')->findOrFail($req->id(), 'Aluno não encontrado.');
        $d = Validator::validar($req->all(), [
            'responsavel_id' => 'int',
            'nome' => 'string|min:3|max:150',
            'email' => 'nullable|email|max:190',
            'telefone' => 'nullable|telefone',
            'cpf' => 'nullable|cpf',
            'parentesco' => 'required|string|max:30',
            'financeiro' => 'bool',
            'pedagogico' => 'bool',
            'contato_emergencia' => 'bool',
            'criar_acesso' => 'bool',
        ]);

        $responsavelId = Db::transacao(function () use ($aluno, $d) {
            $resp = null;
            if (isset($d['responsavel_id'])) {
                $resp = Acesso::exigirNaEscola('responsaveis', $d['responsavel_id'], 'responsavel_id');
            } elseif (!empty($d['cpf'])) {
                $resp = Db::table('responsaveis')->where('cpf_hash', Crypto::indice($d['cpf']))->first();
            }
            if (!$resp && !empty($d['email'])) {
                $resp = Db::table('responsaveis')->where('email', $d['email'])->first();
            }
            if (!$resp) {
                if (empty($d['nome'])) {
                    throw HttpException::invalido(['nome' => ['Informe o nome do responsável.']]);
                }
                $novo = array_intersect_key($d, array_flip(['nome', 'email', 'telefone', 'cpf']));
                Pessoas::colunasCpf($novo);
                $resp = Db::table('responsaveis')->find(Db::table('responsaveis')->insert($novo + ['created_at' => Db::agora()]));
            }

            if (($d['criar_acesso'] ?? false) && $resp['usuario_id'] === null) {
                $email = $resp['email'] ?? ($d['email'] ?? null) ?? throw HttpException::invalido(['email' => ['Informe o e-mail para criar o acesso.']]);
                $existente = Db::first(
                    'SELECT u.id, v.papel FROM usuarios u JOIN vinculos v ON v.usuario_id = u.id AND v.escola_id = ? WHERE u.email = ?',
                    [Context::escolaId(), $email]
                );
                if ($existente && $existente['papel'] !== Papel::RESPONSAVEL) {
                    throw HttpException::conflito('Este e-mail já pertence a outro tipo de usuário nesta escola.');
                }
                $usuarioId = $existente ? (int) $existente['id'] : Pessoas::vincularUsuario(['nome' => $resp['nome'], 'email' => $email], Papel::RESPONSAVEL);
                Db::table('responsaveis')->where('id', $resp['id'])->update(['usuario_id' => $usuarioId]);
            }

            Db::table('aluno_responsavel')->insert([
                'aluno_id' => $aluno['id'],
                'responsavel_id' => $resp['id'],
                'parentesco' => $d['parentesco'],
                'financeiro' => $d['financeiro'] ?? false,
                'pedagogico' => $d['pedagogico'] ?? true,
                'contato_emergencia' => $d['contato_emergencia'] ?? false,
            ]);
            Auditoria::registrar('vincular_responsavel', 'aluno', (int) $aluno['id'], null, ['responsavel_id' => $resp['id']]);
            return (int) $resp['id'];
        });
        return $this->responsaveis($req)->comStatus(201);
    }

    public function removerResponsavel(Request $req): Response
    {
        $removidos = Db::table('aluno_responsavel')->where('aluno_id', $req->id())->where('responsavel_id', $req->id('responsavel_id'))->delete();
        if (!$removidos) {
            throw HttpException::naoEncontrado('Vínculo não encontrado.');
        }
        Auditoria::registrar('desvincular_responsavel', 'aluno', $req->id(), ['responsavel_id' => $req->id('responsavel_id')]);
        return Response::vazio();
    }

    /**
     * Contatos de emergência = responsáveis marcados com contato_emergencia
     * (sem tabela separada). Para cadastrar, use POST /alunos/{id}/responsaveis
     * com "contato_emergencia": true (e "pedagogico": false se a pessoa não
     * deve ver boletim).
     */
    public function contatos(Request $req): Response
    {
        $aluno = Acesso::aluno($req->id());
        return Response::data(Db::select(
            'SELECT r.id, r.nome, r.telefone, ar.parentesco
               FROM aluno_responsavel ar JOIN responsaveis r ON r.id = ar.responsavel_id
              WHERE ar.escola_id = ? AND ar.aluno_id = ? AND ar.contato_emergencia = 1
              ORDER BY r.nome',
            [Context::escolaId(), $aluno['id']]
        ));
    }
}
