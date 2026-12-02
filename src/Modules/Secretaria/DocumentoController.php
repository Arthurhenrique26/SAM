<?php

declare(strict_types=1);

namespace Sam\Modules\Secretaria;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Storage;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;
use Sam\Dominio\Documentos;

/**
 * Documentos emitidos (solicitações deferidas que geraram PDF) e validação
 * pública de autenticidade pelo código impresso no documento.
 */
final class DocumentoController
{
    /** Público, sem login: confere se o código existe e a quem pertence (dados mínimos). */
    public function validar(Request $req): Response
    {
        $doc = Documentos::validar((string) $req->param('codigo'));
        return $doc
            ? Response::data(['valido' => true] + $doc)
            : Response::data(['valido' => false], 404);
    }

    public function listar(Request $req): Response
    {
        $where = "s.escola_id = ? AND s.codigo_validacao IS NOT NULL";
        $params = [Context::escolaId()];
        if (!Context::e(...Papel::EQUIPE) || $req->queryInt('aluno_id') !== null) {
            $aluno = Acesso::alunoAlvo($req);
            $where .= ' AND s.aluno_id = ?';
            $params[] = $aluno['id'];
        }
        return Response::data(Db::select(
            "SELECT s.id, s.tipo, s.codigo_validacao, s.atendido_em AS emitido_em, s.aluno_id, a.nome AS aluno, s.protocolo
               FROM solicitacoes s JOIN alunos a ON a.id = s.aluno_id
              WHERE {$where} ORDER BY s.id DESC LIMIT 200",
            $params
        ));
    }

    /** Emissão direta pela secretaria (gera uma solicitação já deferida). */
    public function emitir(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'aluno_id' => 'required|int',
            'tipo' => 'required|in:' . implode(',', array_keys(Documentos::TIPOS)),
        ]);
        Acesso::exigirNaEscola('alunos', $d['aluno_id'], 'aluno_id');
        $s = Db::transacao(fn () => Documentos::emitir($d['aluno_id'], $d['tipo']));
        return Response::criado([
            'id' => (int) $s['id'],
            'protocolo' => $s['protocolo'],
            'tipo' => $s['tipo'],
            'codigo_validacao' => $s['codigo_validacao'],
        ]);
    }

    public function pdf(Request $req): Response
    {
        $s = Db::table('solicitacoes')->whereNotNull('documento_arquivo_id')->findOrFail($req->id(), 'Documento não encontrado.');
        if (!Acesso::podeVerAluno((int) $s['aluno_id']) || Context::e(Papel::PROFESSOR)) {
            throw HttpException::naoEncontrado('Documento não encontrado.');
        }
        return Storage::download((int) $s['documento_arquivo_id']);
    }
}
