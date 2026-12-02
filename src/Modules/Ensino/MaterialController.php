<?php

declare(strict_types=1);

namespace Sam\Modules\Ensino;

use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Storage;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;

/** Materiais de apoio (arquivo ou link). Ficam na tabela atividades com tipo = 'material'. */
final class MaterialController
{
    public function listar(Request $req): Response
    {
        $oferta = Acesso::ofertaParaLeitura($req->id());
        $itens = Db::table('atividades')->where('tipo', 'material')->where('oferta_id', $oferta['id'])->orderBy('id', 'DESC')->get();
        return Response::data(array_map(fn ($m) => $this->formatar($m), $itens));
    }

    public function criar(Request $req): Response
    {
        $oferta = Acesso::ofertaParaEscrita($req->id());
        $d = Validator::validar($req->all(), [
            'titulo' => 'required|string|min:2|max:150',
            'descricao' => 'nullable|string|max:5000',
            'link' => 'nullable|url|max:500',
        ]);
        $arquivo = $req->file('arquivo');
        if (!$arquivo && empty($d['link'])) {
            throw HttpException::invalido(['arquivo' => ['Envie um arquivo ou informe um link.']]);
        }
        if ($arquivo) {
            $d['arquivo_id'] = Storage::salvarUpload($arquivo, 'materiais')['id'];
        }
        $id = Db::table('atividades')->insert($d + [
            'tipo' => 'material',
            'aceita_entrega' => 0,
            'oferta_id' => $oferta['id'],
            'criado_por' => Context::usuarioId(),
            'created_at' => Db::agora(),
        ]);
        return Response::criado($this->formatar(Db::table('atividades')->find($id)));
    }

    public function remover(Request $req): Response
    {
        $material = $this->material($req->id());
        Acesso::ofertaParaEscrita((int) $material['oferta_id']);
        Db::table('atividades')->where('id', $material['id'])->delete();
        Storage::remover($material['arquivo_id'] !== null ? (int) $material['arquivo_id'] : null);
        return Response::vazio();
    }

    public function arquivo(Request $req): Response
    {
        $material = $this->material($req->id());
        Acesso::ofertaParaLeitura((int) $material['oferta_id']);
        return Storage::download($material['arquivo_id'] !== null ? (int) $material['arquivo_id'] : null);
    }

    private function material(int $id): array
    {
        return Db::table('atividades')->where('tipo', 'material')->findOrFail($id, 'Material não encontrado.');
    }

    private function formatar(array $m): array
    {
        return [
            'id' => (int) $m['id'],
            'oferta_id' => (int) $m['oferta_id'],
            'titulo' => $m['titulo'],
            'descricao' => $m['descricao'],
            'link' => $m['link'],
            'arquivo' => Storage::resumo($m['arquivo_id'] !== null ? (int) $m['arquivo_id'] : null),
            'criado_por' => (int) $m['criado_por'],
            'created_at' => $m['created_at'],
        ];
    }
}
