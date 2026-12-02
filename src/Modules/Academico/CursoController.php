<?php

declare(strict_types=1);

namespace Sam\Modules\Academico;

use Sam\Core\Auditoria;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Storage;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;

/**
 * Cursos e matriz curricular. Corrige o antigo cadastrar_curso.php (tabela
 * errada, sem login, upload público) e grava metodologia/objetivos/critérios,
 * que o formulário coletava e o back-end descartava.
 */
final class CursoController
{
    private const CAMPOS = [
        'nome' => 'string|min:2|max:150',
        'nivel' => 'nullable|string|max:50',
        'descricao' => 'nullable|string|max:5000',
        'carga_horaria' => 'nullable|int|min:0|max:20000',
        'metodologia' => 'nullable|string|max:5000',
        'objetivos' => 'nullable|string|max:5000',
        'criterios_avaliacao' => 'nullable|string|max:5000',
        'ativo' => 'bool',
    ];

    public function listar(Request $req): Response
    {
        $q = Db::table('cursos')->busca($req->query('busca'), 'nome')->orderBy('nome');
        if ($req->query('ativo') !== null) {
            $q->where('ativo', filter_var($req->query('ativo'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        }
        [$itens, $meta] = $q->paginar($req, 50);
        return Response::data(Saida::lista($itens, ['ativo']), 200, $meta);
    }

    public function mostrar(Request $req): Response
    {
        $curso = Saida::item(Db::table('cursos')->findOrFail($req->id(), 'Curso não encontrado.'), ['ativo']);
        $curso['tem_imagem'] = $curso['imagem_arquivo_id'] !== null;
        unset($curso['imagem_arquivo_id']);
        $curso['disciplinas'] = Db::select(
            'SELECT cd.disciplina_id, d.nome, cd.serie, COALESCE(cd.carga_horaria, d.carga_horaria) AS carga_horaria
               FROM curso_disciplinas cd JOIN disciplinas d ON d.id = cd.disciplina_id
              WHERE cd.escola_id = ? AND cd.curso_id = ?
              ORDER BY cd.serie, d.nome',
            [\Sam\Core\Context::escolaId(), $curso['id']]
        );
        return Response::data($curso);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), ['nome' => 'required|string|min:2|max:150'] + self::CAMPOS);
        $id = Db::table('cursos')->insert($d + ['created_at' => Db::agora()]);
        Auditoria::registrar('criar', 'curso', $id, null, $d);
        $req->params['id'] = (string) $id;
        return $this->mostrar($req)->comStatus(201);
    }

    public function atualizar(Request $req): Response
    {
        $curso = Db::table('cursos')->findOrFail($req->id(), 'Curso não encontrado.');
        $d = Validator::validar($req->all(), self::CAMPOS);
        Db::table('cursos')->where('id', $curso['id'])->update($d);
        Auditoria::registrar('atualizar', 'curso', (int) $curso['id'], $curso, $d);
        return $this->mostrar($req);
    }

    /** Curso com turmas não é apagado (a FK bloqueia); desative-o. */
    public function remover(Request $req): Response
    {
        $curso = Db::table('cursos')->findOrFail($req->id(), 'Curso não encontrado.');
        if (Db::table('turmas')->where('curso_id', $curso['id'])->exists()) {
            throw HttpException::conflito('O curso tem turmas e não pode ser removido. Desative-o (ativo = false).');
        }
        Db::table('cursos')->where('id', $curso['id'])->delete();
        Storage::remover($curso['imagem_arquivo_id'] !== null ? (int) $curso['imagem_arquivo_id'] : null);
        Auditoria::registrar('remover', 'curso', (int) $curso['id'], $curso);
        return Response::vazio();
    }

    public function enviarImagem(Request $req): Response
    {
        $curso = Db::table('cursos')->findOrFail($req->id(), 'Curso não encontrado.');
        $arquivo = $req->file('imagem') ?? throw HttpException::invalido(['imagem' => ['Envie a imagem no campo "imagem".']]);
        $novo = Storage::salvarUpload($arquivo, 'cursos', Storage::IMAGENS);
        Db::table('cursos')->where('id', $curso['id'])->update(['imagem_arquivo_id' => $novo['id']]);
        Storage::remover($curso['imagem_arquivo_id'] !== null ? (int) $curso['imagem_arquivo_id'] : null);
        return Response::data(['tem_imagem' => true]);
    }

    public function imagem(Request $req): Response
    {
        $curso = Db::table('cursos')->findOrFail($req->id(), 'Curso não encontrado.');
        return Storage::download($curso['imagem_arquivo_id'] !== null ? (int) $curso['imagem_arquivo_id'] : null, true);
    }

    /** Substitui a matriz curricular inteira do curso. */
    public function definirMatriz(Request $req): Response
    {
        $curso = Db::table('cursos')->findOrFail($req->id(), 'Curso não encontrado.');
        $d = Validator::validar($req->all(), [
            'disciplinas' => 'array|max:200',
            'disciplinas.*.disciplina_id' => 'required|int',
            'disciplinas.*.serie' => 'nullable|string|max:30',
            'disciplinas.*.carga_horaria' => 'nullable|int|min:0|max:5000',
        ]);
        $itens = $d['disciplinas'] ?? [];
        foreach ($itens as $i => $item) {
            Acesso::exigirNaEscola('disciplinas', $item['disciplina_id'], "disciplinas.{$i}.disciplina_id");
        }
        Db::transacao(function () use ($curso, $itens) {
            Db::table('curso_disciplinas')->where('curso_id', $curso['id'])->delete();
            foreach ($itens as $item) {
                Db::table('curso_disciplinas')->insert([
                    'curso_id' => $curso['id'],
                    'disciplina_id' => $item['disciplina_id'],
                    'serie' => $item['serie'] ?? '',
                    'carga_horaria' => $item['carga_horaria'] ?? null,
                ]);
            }
        });
        Auditoria::registrar('definir_matriz', 'curso', (int) $curso['id'], null, ['disciplinas' => $itens]);
        return $this->mostrar($req);
    }
}
