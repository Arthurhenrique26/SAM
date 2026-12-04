<?php

declare(strict_types=1);

namespace Sam\Modules\Academico;

use Sam\Core\Auditoria;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;
use Sam\Dominio\Etapas;

/**
 * Etapas de ensino (infantil, fundamental I/II, médio...) e suas regras de
 * avaliação. Toda escola nasce com as etapas padrão; a gestão ajusta.
 * Depois de lançadas notas ou fechado um período, as regras congelam (gatilho).
 */
final class EtapaController
{
    private const NUMEROS = ['nota_maxima', 'media_aprovacao', 'frequencia_minima'];

    private function regrasValidacao(): array
    {
        return [
            'nome' => 'string|min:3|max:80',
            'nivel' => 'in:' . implode(',', Etapas::NIVEIS),
            'forma_avaliacao' => 'in:' . implode(',', Etapas::FORMAS),
            'nota_maxima' => 'numeric|min:1|max:1000',
            'media_aprovacao' => 'numeric|min:0|max:1000',
            'frequencia_minima' => 'numeric|min:0|max:100',
            'conceitos' => 'nullable|array|min:2|max:15',
            'conceitos.*.codigo' => 'required|string|min:1|max:5',
            'conceitos.*.descricao' => 'required|string|max:60',
            'conceitos.*.valor' => 'required|numeric|min:0|max:1000',
            'conceitos.*.minimo' => 'required|numeric|min:0|max:1000',
            'ordem' => 'int|min:0|max:100',
            'ativo' => 'bool',
        ];
    }

    public function listar(Request $req): Response
    {
        $q = Db::table('etapas')->orderBy('ordem')->orderBy('nome');
        if ($req->query('ativo') !== null) {
            $q->where('ativo', filter_var($req->query('ativo'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        }
        return Response::data(array_map(fn ($e) => $this->saida($e), $q->get()));
    }

    public function mostrar(Request $req): Response
    {
        return Response::data($this->saida(Db::table('etapas')->findOrFail($req->id(), 'Etapa não encontrada.')));
    }

    public function criar(Request $req): Response
    {
        $regras = $this->regrasValidacao();
        $regras['nome'] = 'required|' . $regras['nome'];
        $regras['nivel'] = 'required|' . $regras['nivel'];
        $d = Validator::validar($req->all(), $regras);
        $d += ['forma_avaliacao' => 'nota', 'nota_maxima' => 10, 'media_aprovacao' => 6, 'frequencia_minima' => $d['nivel'] === 'infantil' ? 60 : 75];
        if ($d['forma_avaliacao'] === 'conceito') {
            $d['conceitos'] ??= Etapas::CONCEITOS_PADRAO;
        }
        $this->validarCoerencia($d);
        $id = Db::table('etapas')->insert($d + ['created_at' => Db::agora()]);
        Auditoria::registrar('criar', 'etapa', $id, null, $d);
        return Response::criado($this->saida(Db::table('etapas')->find($id)));
    }

    public function atualizar(Request $req): Response
    {
        $etapa = Db::table('etapas')->findOrFail($req->id(), 'Etapa não encontrada.');
        $d = Validator::validar($req->all(), $this->regrasValidacao());
        $final = array_merge($etapa, $d);
        if (is_string($final['conceitos'])) {
            $final['conceitos'] = json_decode($final['conceitos'], true);
        }
        if ($final['forma_avaliacao'] === 'conceito' && empty($final['conceitos'])) {
            $d['conceitos'] = $final['conceitos'] = Etapas::CONCEITOS_PADRAO;
        }
        $this->validarCoerencia($final);
        Db::table('etapas')->where('id', $etapa['id'])->update($d);
        Auditoria::registrar('atualizar', 'etapa', (int) $etapa['id'], $etapa, $d);
        return Response::data($this->saida(Db::table('etapas')->find((int) $etapa['id'])));
    }

    public function remover(Request $req): Response
    {
        $etapa = Db::table('etapas')->findOrFail($req->id(), 'Etapa não encontrada.');
        if (Db::table('turmas')->where('etapa_id', $etapa['id'])->exists()) {
            throw HttpException::conflito('A etapa tem turmas e não pode ser removida. Desative-a (ativo = false).');
        }
        Db::table('etapas')->where('id', $etapa['id'])->delete();
        Auditoria::registrar('remover', 'etapa', (int) $etapa['id'], $etapa);
        return Response::vazio();
    }

    private function validarCoerencia(array $d): void
    {
        $erros = [];
        if ((float) $d['media_aprovacao'] > (float) $d['nota_maxima']) {
            $erros['media_aprovacao'][] = 'A média de aprovação não pode ser maior que a nota máxima.';
        }
        if ($d['forma_avaliacao'] === 'conceito') {
            $codigos = [];
            foreach ($d['conceitos'] as $i => $c) {
                $codigo = mb_strtoupper(trim((string) $c['codigo']));
                if (in_array($codigo, $codigos, true)) {
                    $erros["conceitos.{$i}.codigo"][] = 'Código repetido.';
                }
                $codigos[] = $codigo;
                foreach (['valor', 'minimo'] as $campo) {
                    if ((float) $c[$campo] > (float) $d['nota_maxima']) {
                        $erros["conceitos.{$i}.{$campo}"][] = 'Não pode passar da nota máxima da etapa.';
                    }
                }
            }
            if (!in_array(0.0, array_map(fn ($c) => (float) $c['minimo'], $d['conceitos']), true)) {
                $erros['conceitos'][] = 'Um conceito deve ter mínimo 0 (para toda média ter conceito).';
            }
        }
        if ($erros) {
            throw HttpException::invalido($erros);
        }
    }

    private function saida(array $e): array
    {
        $e = Saida::numeros(Saida::item($e, ['ativo']), ...self::NUMEROS);
        $e['conceitos'] = $e['forma_avaliacao'] === 'conceito' ? Etapas::conceitos($e) : null;
        return $e;
    }
}
