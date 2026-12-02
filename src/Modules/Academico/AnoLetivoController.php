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
use Sam\Dominio\Boletim;

/**
 * Ano letivo com as regras de avaliação (nota máxima, média e frequência
 * mínimas, janela de rematrícula) e seus períodos. Antes essas regras eram
 * valores fixos no código ou uma tabela "sistema" que nada lia.
 */
final class AnoLetivoController
{
    private const NUMEROS = ['nota_maxima', 'media_aprovacao', 'frequencia_minima'];

    public function listar(Request $req): Response
    {
        $anos = Db::table('anos_letivos')->orderBy('ano', 'DESC')->get();
        return Response::data(array_map(fn ($a) => Saida::numeros(Saida::item($a), ...self::NUMEROS), $anos));
    }

    public function mostrar(Request $req): Response
    {
        $ano = Db::table('anos_letivos')->findOrFail($req->id(), 'Ano letivo não encontrado.');
        $ano = Saida::numeros(Saida::item($ano), ...self::NUMEROS);
        $ano['periodos'] = $this->listaPeriodos((int) $ano['id']);
        return Response::data($ano);
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'ano' => 'required|int|min:2000|max:2100',
            'descricao' => 'nullable|string|max:100',
            'inicio' => 'required|date',
            'fim' => 'required|date',
            'nota_maxima' => 'numeric|min:1|max:1000',
            'media_aprovacao' => 'numeric|min:0|max:1000',
            'frequencia_minima' => 'numeric|min:0|max:100',
            'rematricula_inicio' => 'nullable|date',
            'rematricula_fim' => 'nullable|date',
            'status' => 'in:planejamento,em_andamento',
            'divisao' => 'in:bimestres,trimestres,semestres',
        ]);
        $divisao = $d['divisao'] ?? null;
        unset($d['divisao']);
        $this->validarRegras($d + ['nota_maxima' => 10, 'media_aprovacao' => 6]);
        if (($d['status'] ?? '') === 'em_andamento') {
            $this->exigirNenhumEmAndamento();
        }

        $id = Db::transacao(function () use ($d, $divisao) {
            $id = Db::table('anos_letivos')->insert($d + ['created_at' => Db::agora()]);
            if ($divisao) {
                $this->gerarPeriodos($id, $d['inicio'], $d['fim'], ['bimestres' => 4, 'trimestres' => 3, 'semestres' => 2][$divisao], rtrim($divisao, 's'));
            }
            Auditoria::registrar('criar', 'ano_letivo', $id, null, $d);
            return $id;
        });
        $req->params['id'] = (string) $id;
        return $this->mostrar($req)->comStatus(201);
    }

    public function atualizar(Request $req): Response
    {
        $ano = Db::table('anos_letivos')->findOrFail($req->id(), 'Ano letivo não encontrado.');
        if ($ano['status'] === 'encerrado') {
            throw HttpException::regra('Ano letivo encerrado não pode ser alterado.');
        }
        $d = Validator::validar($req->all(), [
            'descricao' => 'nullable|string|max:100',
            'inicio' => 'date',
            'fim' => 'date',
            'nota_maxima' => 'numeric|min:1|max:1000',
            'media_aprovacao' => 'numeric|min:0|max:1000',
            'frequencia_minima' => 'numeric|min:0|max:100',
            'rematricula_inicio' => 'nullable|date',
            'rematricula_fim' => 'nullable|date',
            'status' => 'in:planejamento,em_andamento',
        ]);
        $this->validarRegras(array_merge($ano, $d));
        if (($d['status'] ?? null) === 'em_andamento' && $ano['status'] !== 'em_andamento') {
            $this->exigirNenhumEmAndamento();
        }
        Db::table('anos_letivos')->where('id', $ano['id'])->update($d);
        Auditoria::registrar('atualizar', 'ano_letivo', (int) $ano['id'], $ano, $d);
        return $this->mostrar($req);
    }

    /** Consolida resultados (histórico oficial) e conclui as matrículas. */
    public function encerrar(Request $req): Response
    {
        $resumo = Boletim::encerrarAno($req->id());
        Auditoria::registrar('encerrar', 'ano_letivo', $req->id(), null, $resumo);
        return Response::data($resumo);
    }

    public function periodos(Request $req): Response
    {
        Db::table('anos_letivos')->findOrFail($req->id(), 'Ano letivo não encontrado.');
        return Response::data($this->listaPeriodos($req->id()));
    }

    public function criarPeriodo(Request $req): Response
    {
        $ano = Db::table('anos_letivos')->findOrFail($req->id(), 'Ano letivo não encontrado.');
        if ($ano['status'] === 'encerrado') {
            throw HttpException::regra('Ano letivo encerrado não aceita novos períodos.');
        }
        $d = Validator::validar($req->all(), [
            'nome' => 'required|string|max:60',
            'ordem' => 'int|min:1|max:20',
            'inicio' => 'required|date',
            'fim' => 'required|date',
        ]);
        $d['ordem'] ??= (int) Db::valor('SELECT COALESCE(MAX(ordem), 0) + 1 FROM periodos WHERE ano_letivo_id = ?', [$ano['id']]);
        $this->validarDatasPeriodo($ano, $d['inicio'], $d['fim']);
        $id = Db::table('periodos')->insert($d + ['ano_letivo_id' => $ano['id'], 'created_at' => Db::agora()]);
        return Response::criado(Saida::item(Db::table('periodos')->find($id), ['fechado']));
    }

    public function atualizarPeriodo(Request $req): Response
    {
        $periodo = Db::table('periodos')->findOrFail($req->id(), 'Período não encontrado.');
        if ((int) $periodo['fechado']) {
            throw HttpException::regra('Período fechado não pode ser alterado. Reabra-o antes.');
        }
        $d = Validator::validar($req->all(), [
            'nome' => 'string|max:60',
            'inicio' => 'date',
            'fim' => 'date',
        ]);
        $ano = Db::table('anos_letivos')->find((int) $periodo['ano_letivo_id']);
        $this->validarDatasPeriodo($ano, $d['inicio'] ?? $periodo['inicio'], $d['fim'] ?? $periodo['fim'], (int) $periodo['id']);
        Db::table('periodos')->where('id', $periodo['id'])->update($d);
        return Response::data(Saida::item(Db::table('periodos')->find((int) $periodo['id']), ['fechado']));
    }

    public function removerPeriodo(Request $req): Response
    {
        $periodo = Db::table('periodos')->findOrFail($req->id(), 'Período não encontrado.');
        if ((int) $periodo['fechado']) {
            throw HttpException::regra('Período fechado não pode ser removido.');
        }
        Db::table('periodos')->where('id', $periodo['id'])->delete();
        return Response::vazio();
    }

    /** Fechar o período trava notas e chamada dele. */
    public function fecharPeriodo(Request $req): Response
    {
        $periodo = Db::table('periodos')->findOrFail($req->id(), 'Período não encontrado.');
        if ((int) $periodo['fechado']) {
            throw HttpException::regra('O período já está fechado.');
        }
        Db::table('periodos')->where('id', $periodo['id'])->update(['fechado' => 1, 'fechado_em' => Db::agora()]);
        Auditoria::registrar('fechar', 'periodo', (int) $periodo['id']);
        return Response::data(Saida::item(Db::table('periodos')->find((int) $periodo['id']), ['fechado']));
    }

    public function reabrirPeriodo(Request $req): Response
    {
        $periodo = Db::table('periodos')->findOrFail($req->id(), 'Período não encontrado.');
        $ano = Db::table('anos_letivos')->find((int) $periodo['ano_letivo_id']);
        if ($ano['status'] === 'encerrado') {
            throw HttpException::regra('Não é possível reabrir período de ano letivo encerrado.');
        }
        Db::table('periodos')->where('id', $periodo['id'])->update(['fechado' => 0, 'fechado_em' => null]);
        Auditoria::registrar('reabrir', 'periodo', (int) $periodo['id']);
        return Response::data(Saida::item(Db::table('periodos')->find((int) $periodo['id']), ['fechado']));
    }

    private function listaPeriodos(int $anoId): array
    {
        return Saida::lista(Db::table('periodos')->where('ano_letivo_id', $anoId)->orderBy('ordem')->get(), ['fechado']);
    }

    private function validarRegras(array $d): void
    {
        $erros = [];
        if (isset($d['inicio'], $d['fim']) && $d['inicio'] >= $d['fim']) {
            $erros['fim'][] = 'O fim deve ser depois do início.';
        }
        if ((float) $d['media_aprovacao'] > (float) $d['nota_maxima']) {
            $erros['media_aprovacao'][] = 'A média de aprovação não pode ser maior que a nota máxima.';
        }
        $ri = $d['rematricula_inicio'] ?? null;
        $rf = $d['rematricula_fim'] ?? null;
        if (($ri === null) !== ($rf === null)) {
            $erros['rematricula_fim'][] = 'Informe início e fim da rematrícula.';
        } elseif ($ri !== null && $ri > $rf) {
            $erros['rematricula_fim'][] = 'O fim da rematrícula deve ser depois do início.';
        }
        if ($erros) {
            throw HttpException::invalido($erros);
        }
    }

    private function exigirNenhumEmAndamento(): void
    {
        if (Db::table('anos_letivos')->where('status', 'em_andamento')->exists()) {
            throw HttpException::regra('Já existe um ano letivo em andamento. Encerre-o antes.');
        }
    }

    private function validarDatasPeriodo(array $ano, string $inicio, string $fim, ?int $ignorar = null): void
    {
        if ($inicio > $fim) {
            throw HttpException::invalido(['fim' => ['O fim deve ser depois do início.']]);
        }
        if ($inicio < $ano['inicio'] || $fim > $ano['fim']) {
            throw HttpException::invalido(['inicio' => ["O período deve estar dentro do ano letivo ({$ano['inicio']} a {$ano['fim']})."]]);
        }
        $q = Db::table('periodos')->where('ano_letivo_id', $ano['id'])->whereRaw('inicio <= ? AND fim >= ?', [$fim, $inicio]);
        if ($ignorar) {
            $q->where('id', '!=', $ignorar);
        }
        if ($q->exists()) {
            throw HttpException::invalido(['inicio' => ['O período se sobrepõe a outro período do ano.']]);
        }
    }

    private function gerarPeriodos(int $anoId, string $inicio, string $fim, int $quantidade, string $nome): void
    {
        $ini = new \DateTimeImmutable($inicio);
        $total = (int) $ini->diff(new \DateTimeImmutable($fim))->days + 1;
        $tamanho = intdiv($total, $quantidade);
        for ($i = 0; $i < $quantidade; $i++) {
            $pIni = $ini->modify('+' . ($i * $tamanho) . ' days');
            $pFim = $i === $quantidade - 1 ? new \DateTimeImmutable($fim) : $ini->modify('+' . (($i + 1) * $tamanho - 1) . ' days');
            Db::table('periodos')->insert([
                'ano_letivo_id' => $anoId,
                'nome' => ($i + 1) . 'º ' . $nome,
                'ordem' => $i + 1,
                'inicio' => $pIni->format('Y-m-d'),
                'fim' => $pFim->format('Y-m-d'),
                'created_at' => Db::agora(),
            ]);
        }
    }
}
