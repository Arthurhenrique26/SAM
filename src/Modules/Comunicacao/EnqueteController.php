<?php

declare(strict_types=1);

namespace Sam\Modules\Comunicacao;

use Sam\Core\Context;
use Sam\Core\Crypto;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Validator;
use Sam\Dominio\Notificador;

/**
 * Enquetes e pesquisas de satisfação em 2 tabelas: o questionário é um JSON
 * em enquetes.perguntas, e cada resposta é um JSON em enquete_respostas.
 * Uma resposta por pessoa (coluna "participante" = HMAC do usuário, única).
 * Em enquete anônima a resposta não guarda o usuário, só a data.
 */
final class EnqueteController
{
    public function listar(Request $req): Response
    {
        [$filtro, $params] = Publico::filtroSql('e');
        $linhas = Db::select(
            "SELECT e.id, e.titulo, e.descricao, e.publico, e.papel, e.turma_id, e.anonima, e.inicio, e.fim, e.criado_por
               FROM enquetes e WHERE e.escola_id = ? AND {$filtro} ORDER BY e.inicio DESC LIMIT 200",
            [Context::escolaId(), ...$params]
        );
        $respondidas = $linhas ? array_map('intval', array_column(Db::select(
            'SELECT enquete_id FROM enquete_respostas WHERE escola_id = ? AND participante IN (' . Db::marcadores($linhas) . ')',
            [Context::escolaId(), ...array_map(fn ($e) => self::participante((int) $e['id']), $linhas)]
        ), 'enquete_id')) : [];
        foreach ($linhas as &$l) {
            $l['aberta'] = self::aberta($l);
            $l['respondida'] = in_array((int) $l['id'], $respondidas, true);
        }
        return Response::data(Saida::lista($linhas, ['anonima']));
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'titulo' => 'required|string|min:3|max:150',
            'descricao' => 'nullable|string|max:5000',
            'anonima' => 'bool',
            'inicio' => 'datetime',
            'fim' => 'nullable|datetime',
            'perguntas' => 'required|array|min:1|max:50',
            'perguntas.*.enunciado' => 'required|string|max:500',
            'perguntas.*.tipo' => 'required|in:unica,multipla,texto,escala',
            'perguntas.*.obrigatoria' => 'bool',
            'perguntas.*.opcoes' => 'array|max:30',
        ] + Publico::REGRAS);
        Publico::validar($d);
        $d['inicio'] ??= Db::agora();
        if (isset($d['fim']) && $d['fim'] <= $d['inicio']) {
            throw HttpException::invalido(['fim' => ['O fim deve ser depois do início.']]);
        }

        // Monta o questionário com ids estáveis para perguntas e opções.
        $perguntas = [];
        $opcaoId = 1;
        foreach ($d['perguntas'] as $i => $p) {
            $comOpcoes = in_array($p['tipo'], ['unica', 'multipla'], true);
            $textos = array_values(array_filter(array_map(fn ($o) => is_scalar($o) ? mb_substr(trim((string) $o), 0, 255) : '', $p['opcoes'] ?? []), 'strlen'));
            if ($comOpcoes && count($textos) < 2) {
                throw HttpException::invalido(["perguntas.{$i}.opcoes" => ['Informe pelo menos 2 opções.']]);
            }
            $perguntas[] = [
                'id' => $i + 1,
                'enunciado' => $p['enunciado'],
                'tipo' => $p['tipo'],
                'obrigatoria' => $p['obrigatoria'] ?? true,
                'opcoes' => $comOpcoes ? array_map(function ($t) use (&$opcaoId) {
                    return ['id' => $opcaoId++, 'texto' => $t];
                }, $textos) : [],
            ];
        }
        $d['perguntas'] = $perguntas;

        $id = Db::table('enquetes')->insert($d + ['criado_por' => Context::usuarioId(), 'created_at' => Db::agora()]);
        $destinatarios = array_diff(Notificador::publico($d['publico'], $d['papel'], $d['turma_id']), [Context::usuarioId()]);
        Notificador::enviar($destinatarios, 'enquete', "Nova enquete: {$d['titulo']}", null, 'enquete', $id);
        $req->params['id'] = (string) $id;
        return $this->mostrar($req)->comStatus(201);
    }

    public function mostrar(Request $req): Response
    {
        $enquete = $this->visivel($req->id());
        $enquete['perguntas'] = json_decode($enquete['perguntas'], true);
        $enquete['respondida'] = Db::table('enquete_respostas')->where('enquete_id', $enquete['id'])->where('participante', self::participante((int) $enquete['id']))->exists();
        $enquete['aberta'] = self::aberta($enquete);
        return Response::data(Saida::item($enquete, ['anonima']));
    }

    /**
     * Corpo: {"respostas": {"<pergunta_id>": valor}}, onde valor é o id da
     * opção (unica), lista de ids (multipla), texto (texto) ou 1..5 (escala).
     */
    public function responder(Request $req): Response
    {
        $enquete = $this->visivel($req->id());
        if (!self::aberta($enquete)) {
            throw HttpException::regra('Esta enquete não está aberta para respostas.');
        }
        $enviadas = $req->input('respostas');
        if (!is_array($enviadas) || !$enviadas) {
            throw HttpException::invalido(['respostas' => ['Envie as respostas.']]);
        }

        $limpas = [];
        $erros = [];
        $perguntas = json_decode($enquete['perguntas'], true);
        foreach ($perguntas as $p) {
            $chave = (string) $p['id'];
            $valor = $enviadas[$chave] ?? null;
            $opcoes = array_column($p['opcoes'], 'id');
            if ($valor === null || $valor === '' || $valor === []) {
                if ($p['obrigatoria']) {
                    $erros["respostas.{$chave}"] = ['Resposta obrigatória.'];
                }
                continue;
            }
            $ok = match ($p['tipo']) {
                'unica' => is_numeric($valor) && in_array((int) $valor, $opcoes, true),
                'multipla' => is_array($valor) && !array_diff(array_map('intval', $valor), $opcoes),
                'texto' => is_string($valor) && mb_strlen($valor) <= 5000,
                'escala' => filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]) !== false,
            };
            if (!$ok) {
                $erros["respostas.{$chave}"] = ['Resposta inválida para esta pergunta.'];
                continue;
            }
            $limpas[$chave] = match ($p['tipo']) {
                'unica', 'escala' => (int) $valor,
                'multipla' => array_values(array_unique(array_map('intval', $valor))),
                'texto' => trim($valor),
            };
        }
        foreach (array_keys($enviadas) as $chave) {
            if (!in_array((int) $chave, array_column($perguntas, 'id'), true)) {
                $erros["respostas.{$chave}"] = ['Pergunta não pertence a esta enquete.'];
            }
        }
        if ($erros) {
            throw HttpException::invalido($erros);
        }

        try {
            Db::table('enquete_respostas')->insert([
                'enquete_id' => $enquete['id'],
                'participante' => self::participante((int) $enquete['id']),
                'usuario_id' => (int) $enquete['anonima'] ? null : Context::usuarioId(),
                'respostas' => json_encode((object) $limpas, JSON_UNESCAPED_UNICODE),
                'respondido_em' => date('Y-m-d'),
            ]);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw HttpException::conflito('Você já respondeu esta enquete.');
            }
            throw $e;
        }
        return Response::data(['mensagem' => 'Resposta registrada. Obrigado!'], 201);
    }

    /** Resultados agregados. Em enquete anônima, textos saem sem autor e em ordem aleatória. */
    public function resultados(Request $req): Response
    {
        $enquete = $this->gerenciavel($req->id());
        $anonima = (bool) $enquete['anonima'];
        $respostas = Db::select(
            'SELECT r.respostas, u.nome AS autor FROM enquete_respostas r LEFT JOIN usuarios u ON u.id = r.usuario_id WHERE r.escola_id = ? AND r.enquete_id = ?',
            [Context::escolaId(), $enquete['id']]
        );
        $total = count($respostas);
        $perguntas = json_decode($enquete['perguntas'], true);

        foreach ($perguntas as &$p) {
            $chave = (string) $p['id'];
            $valores = [];
            foreach ($respostas as $r) {
                $json = json_decode($r['respostas'], true) ?: [];
                if (array_key_exists($chave, $json)) {
                    $valores[] = ['valor' => $json[$chave], 'autor' => $r['autor']];
                }
            }
            switch ($p['tipo']) {
                case 'unica':
                case 'multipla':
                    $contagem = array_count_values(array_merge(...array_map(fn ($v) => (array) $v['valor'], $valores ?: [['valor' => []]])));
                    foreach ($p['opcoes'] as &$o) {
                        $o['votos'] = (int) ($contagem[$o['id']] ?? 0);
                        $o['percentual'] = $total ? round($o['votos'] / $total * 100, 1) : 0.0;
                    }
                    unset($o);
                    break;
                case 'escala':
                    $nums = array_map(fn ($v) => (int) $v['valor'], $valores);
                    $dist = array_count_values($nums);
                    $p['media'] = $nums ? round(array_sum($nums) / count($nums), 2) : null;
                    $p['distribuicao'] = array_map(fn ($v) => ['valor' => $v, 'total' => (int) ($dist[$v] ?? 0)], range(1, 5));
                    break;
                case 'texto':
                    if ($anonima) {
                        shuffle($valores);
                    }
                    $p['respostas'] = array_map(fn ($v) => $anonima ? ['texto' => $v['valor']] : ['texto' => $v['valor'], 'autor' => $v['autor']], $valores);
                    break;
            }
        }
        unset($enquete['perguntas']);
        return Response::data([
            'enquete' => Saida::item($enquete, ['anonima']),
            'total_respostas' => $total,
            'perguntas' => $perguntas,
        ]);
    }

    public function encerrar(Request $req): Response
    {
        $enquete = $this->gerenciavel($req->id());
        Db::table('enquetes')->where('id', $enquete['id'])->update(['fim' => Db::agora()]);
        return $this->mostrar($req);
    }

    public function remover(Request $req): Response
    {
        $enquete = $this->gerenciavel($req->id());
        Db::table('enquetes')->where('id', $enquete['id'])->delete();
        return Response::vazio();
    }

    /** Identificador de participação: não revela o usuário sem a APP_KEY. */
    private static function participante(int $enqueteId): string
    {
        return Crypto::indice("enquete:{$enqueteId}:usuario:" . Context::usuarioId());
    }

    private function visivel(int $id): array
    {
        [$filtro, $params] = Publico::filtroSql('e');
        return Db::first("SELECT e.* FROM enquetes e WHERE e.escola_id = ? AND e.id = ? AND {$filtro}", [Context::escolaId(), $id, ...$params])
            ?? throw HttpException::naoEncontrado('Enquete não encontrada.');
    }

    /** Criador ou direção/coordenação. */
    private function gerenciavel(int $id): array
    {
        $enquete = Db::table('enquetes')->findOrFail($id, 'Enquete não encontrada.');
        if ((int) $enquete['criado_por'] !== Context::usuarioId() && !Context::e(...Papel::GESTAO)) {
            throw HttpException::proibido('Só quem criou a enquete ou a direção pode fazer isso.');
        }
        return $enquete;
    }

    private static function aberta(array $e): bool
    {
        $agora = Db::agora();
        return $e['inicio'] <= $agora && ($e['fim'] === null || $e['fim'] > $agora);
    }
}
