<?php

declare(strict_types=1);

namespace Sam\Modules\Ensino;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\HttpException;
use Sam\Core\Papel;
use Sam\Core\Request;
use Sam\Core\Response;
use Sam\Core\Saida;
use Sam\Core\Storage;
use Sam\Core\Validator;
use Sam\Dominio\Acesso;
use Sam\Dominio\Notificador;
use Sam\Modules\Diario\Diario;

/**
 * Atividades da turma e entregas dos alunos. Corrige o modelo antigo
 * (atividade pertencia a UM aluno), a edição/exclusão sem login e sem dono
 * (IDOR, exclusão por GET) e o upload com nome original que sobrescrevia arquivos.
 */
final class AtividadeController
{
    private const CAMPOS = [
        'titulo' => 'string|min:2|max:150',
        'descricao' => 'nullable|string|max:10000',
        'prazo' => 'nullable|datetime',
        'aceita_entrega' => 'bool',
        'aceita_atraso' => 'bool',
        'nota_maxima' => 'nullable|numeric|min:0.01|max:1000',
        'avaliacao_id' => 'nullable|int',
    ];
    private const BOOLS = ['aceita_entrega', 'aceita_atraso', 'atrasada'];

    public function listar(Request $req): Response
    {
        $where = ["at.escola_id = ?", "at.tipo = 'atividade'"];
        $params = [Context::escolaId()];
        $alunoId = null;

        if (Context::e(Papel::ALUNO, Papel::RESPONSAVEL)) {
            $alunoId = (int) Acesso::alunoAlvo($req)['id'];
            $turmas = Acesso::turmasDoAluno($alunoId);
            $where[] = $turmas ? 'o.turma_id IN (' . Db::marcadores($turmas) . ')' : '1 = 0';
            array_push($params, ...$turmas);
        } elseif (Context::e(Papel::PROFESSOR)) {
            $where[] = 'o.professor_id = ?';
            $params[] = Context::usuarioId();
        }
        if ($req->queryInt('oferta_id') !== null) {
            $where[] = 'at.oferta_id = ?';
            $params[] = $req->queryInt('oferta_id');
        }

        $sql = 'SELECT at.id, at.oferta_id, at.titulo, at.prazo, at.aceita_entrega, at.nota_maxima, at.created_at,
                       d.nome AS disciplina, t.nome AS turma';
        if ($alunoId !== null) {
            $sql .= ', e.id AS entrega_id, e.entregue_em, e.atrasada, e.nota, e.corrigido_em';
            $from = ' FROM atividades at JOIN ofertas o ON o.id = at.oferta_id JOIN disciplinas d ON d.id = o.disciplina_id
                      JOIN turmas t ON t.id = o.turma_id LEFT JOIN entregas e ON e.atividade_id = at.id AND e.aluno_id = ?';
            array_unshift($params, $alunoId);
        } else {
            $sql .= ', (SELECT COUNT(*) FROM entregas e WHERE e.atividade_id = at.id) AS entregas,
                       (SELECT COUNT(*) FROM entregas e WHERE e.atividade_id = at.id AND e.corrigido_em IS NULL) AS a_corrigir';
            $from = ' FROM atividades at JOIN ofertas o ON o.id = at.oferta_id JOIN disciplinas d ON d.id = o.disciplina_id JOIN turmas t ON t.id = o.turma_id';
        }

        $status = $req->query('status');
        if ($alunoId !== null && $status) {
            $where[] = match ($status) {
                'pendente' => 'e.id IS NULL AND at.aceita_entrega = 1',
                'entregue' => 'e.id IS NOT NULL AND e.corrigido_em IS NULL',
                'corrigida' => 'e.corrigido_em IS NOT NULL',
                default => throw HttpException::invalido(['status' => ['Use pendente, entregue ou corrigida.']]),
            };
        }

        $linhas = Db::select($sql . $from . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY at.prazo IS NULL, at.prazo DESC, at.id DESC LIMIT 200', $params);
        foreach ($linhas as &$l) {
            $l = Saida::numeros(Saida::item($l, self::BOOLS), 'nota_maxima', 'nota');
        }
        return Response::data($linhas);
    }

    public function criar(Request $req): Response
    {
        $oferta = Acesso::ofertaParaEscrita($req->id());
        $d = Validator::validar($req->all(), ['titulo' => 'required|string|min:2|max:150'] + self::CAMPOS);
        $this->validarAvaliacao($d, $oferta);
        $arquivo = $req->file('arquivo');

        $id = Db::transacao(function () use ($d, $oferta, $arquivo) {
            if ($arquivo) {
                $d['arquivo_id'] = Storage::salvarUpload($arquivo, 'atividades')['id'];
            }
            return Db::table('atividades')->insert($d + ['tipo' => 'atividade', 'oferta_id' => $oferta['id'], 'criado_por' => Context::usuarioId(), 'created_at' => Db::agora()]);
        });

        $alunos = array_keys(Acesso::alunosAtivosDaTurma((int) $oferta['turma_id']));
        if ($alunos) {
            $usuarios = Db::table('alunos')->whereIn('id', $alunos)->whereNotNull('usuario_id')->pluck('usuario_id');
            Notificador::enviar($usuarios, 'atividade', "Nova atividade: {$d['titulo']}", $d['prazo'] ?? null ? "Prazo: {$d['prazo']}" : null, 'atividade', $id);
        }
        return Response::criado($this->detalhe($id));
    }

    public function mostrar(Request $req): Response
    {
        $atividade = self::atividade($req->id());
        Acesso::ofertaParaLeitura((int) $atividade['oferta_id']);
        $saida = $this->detalhe((int) $atividade['id']);
        if (Context::e(Papel::ALUNO, Papel::RESPONSAVEL)) {
            $aluno = Acesso::alunoAlvo($req);
            $entrega = Db::table('entregas')->where('atividade_id', $atividade['id'])->where('aluno_id', $aluno['id'])->first();
            $saida['minha_entrega'] = $entrega ? $this->formatarEntrega($entrega) : null;
        }
        return Response::data($saida);
    }

    public function atualizar(Request $req): Response
    {
        $atividade = self::atividade($req->id());
        $oferta = Acesso::ofertaParaEscrita((int) $atividade['oferta_id']);
        $d = Validator::validar($req->all(), self::CAMPOS);
        $this->validarAvaliacao($d, $oferta);
        Db::table('atividades')->where('id', $atividade['id'])->update($d);
        return Response::data($this->detalhe((int) $atividade['id']));
    }

    public function remover(Request $req): Response
    {
        $atividade = self::atividade($req->id());
        Acesso::ofertaParaEscrita((int) $atividade['oferta_id']);
        $arquivos = array_filter([$atividade['arquivo_id'], ...Db::table('entregas')->where('atividade_id', $atividade['id'])->pluck('arquivo_id')]);
        Db::table('atividades')->where('id', $atividade['id'])->delete();
        foreach ($arquivos as $arquivoId) {
            Storage::remover((int) $arquivoId);
        }
        Auditoria::registrar('remover', 'atividade', (int) $atividade['id'], $atividade);
        return Response::vazio();
    }

    public function enviarArquivo(Request $req): Response
    {
        $atividade = self::atividade($req->id());
        Acesso::ofertaParaEscrita((int) $atividade['oferta_id']);
        $arquivo = $req->file('arquivo') ?? throw HttpException::invalido(['arquivo' => ['Envie o arquivo no campo "arquivo".']]);
        $novo = Storage::salvarUpload($arquivo, 'atividades');
        Db::table('atividades')->where('id', $atividade['id'])->update(['arquivo_id' => $novo['id']]);
        Storage::remover($atividade['arquivo_id'] !== null ? (int) $atividade['arquivo_id'] : null);
        return Response::data($this->detalhe((int) $atividade['id']));
    }

    public function arquivo(Request $req): Response
    {
        $atividade = self::atividade($req->id());
        Acesso::ofertaParaLeitura((int) $atividade['oferta_id']);
        return Storage::download($atividade['arquivo_id'] !== null ? (int) $atividade['arquivo_id'] : null);
    }

    /** Professor: todos os alunos da turma, com ou sem entrega. */
    public function entregas(Request $req): Response
    {
        $atividade = self::atividade($req->id());
        $oferta = Acesso::ofertaParaLeitura((int) $atividade['oferta_id']);
        $linhas = Db::select(
            "SELECT a.id AS aluno_id, a.nome, a.rm, e.id, e.texto, e.arquivo_id, e.entregue_em, e.atrasada, e.nota, e.feedback, e.corrigido_em
               FROM alunos a
               LEFT JOIN entregas e ON e.aluno_id = a.id AND e.atividade_id = ?
              WHERE a.escola_id = ?
                AND (e.id IS NOT NULL OR EXISTS (SELECT 1 FROM matriculas m WHERE m.aluno_id = a.id AND m.turma_id = ? AND m.status = 'ativa'))
              ORDER BY a.nome",
            [$atividade['id'], Context::escolaId(), $oferta['turma_id']]
        );
        return Response::data(array_map(function ($l) {
            $entrega = $l['id'] !== null ? $this->formatarEntrega($l) : null;
            return ['aluno_id' => (int) $l['aluno_id'], 'nome' => $l['nome'], 'rm' => $l['rm'], 'entrega' => $entrega];
        }, $linhas));
    }

    /** Aluno envia (ou reenvia, antes da correção) a entrega. */
    public function entregar(Request $req): Response
    {
        $atividade = self::atividade($req->id());
        Acesso::ofertaParaLeitura((int) $atividade['oferta_id']);
        $aluno = Acesso::alunoLogado();
        if (!(int) $atividade['aceita_entrega']) {
            throw HttpException::regra('Esta atividade não recebe entregas pelo sistema.');
        }
        $atrasada = $atividade['prazo'] !== null && Db::agora() > $atividade['prazo'];
        if ($atrasada && !(int) $atividade['aceita_atraso']) {
            throw HttpException::regra('O prazo desta atividade terminou.', 'prazo_encerrado');
        }
        $d = Validator::validar($req->all(), ['texto' => 'nullable|string|max:20000']);
        $arquivo = $req->file('arquivo');
        if (empty($d['texto']) && !$arquivo) {
            throw HttpException::invalido(['texto' => ['Escreva uma resposta ou envie um arquivo.']]);
        }
        $existente = Db::table('entregas')->where('atividade_id', $atividade['id'])->where('aluno_id', $aluno['id'])->first();
        if ($existente && $existente['corrigido_em'] !== null) {
            throw HttpException::regra('Esta entrega já foi corrigida e não pode ser alterada.');
        }

        $novoArquivo = $arquivo ? Storage::salvarUpload($arquivo, 'entregas')['id'] : null;
        $dados = [
            'texto' => $d['texto'] ?? null,
            'arquivo_id' => $novoArquivo ?? $existente['arquivo_id'] ?? null,
            'entregue_em' => Db::agora(),
            'atrasada' => $atrasada,
        ];
        if ($existente) {
            Db::table('entregas')->where('id', $existente['id'])->update($dados);
            if ($novoArquivo && $existente['arquivo_id']) {
                Storage::remover((int) $existente['arquivo_id']);
            }
            $id = (int) $existente['id'];
        } else {
            $id = Db::table('entregas')->insert($dados + ['atividade_id' => $atividade['id'], 'aluno_id' => $aluno['id']]);
        }
        return Response::data($this->formatarEntrega(Db::table('entregas')->find($id)), $existente ? 200 : 201);
    }

    public function arquivoEntrega(Request $req): Response
    {
        $entrega = Db::table('entregas')->findOrFail($req->id(), 'Entrega não encontrada.');
        $atividade = Db::table('atividades')->find((int) $entrega['atividade_id']);
        Acesso::ofertaParaLeitura((int) $atividade['oferta_id']);
        if (!Acesso::podeVerAluno((int) $entrega['aluno_id'])) {
            throw HttpException::proibido();
        }
        return Storage::download($entrega['arquivo_id'] !== null ? (int) $entrega['arquivo_id'] : null);
    }

    /** Correção: nota e devolutiva. Se a atividade estiver ligada a uma avaliação, a nota vai para o diário. */
    public function corrigir(Request $req): Response
    {
        $entrega = Db::table('entregas')->findOrFail($req->id(), 'Entrega não encontrada.');
        $atividade = Db::table('atividades')->find((int) $entrega['atividade_id']);
        Acesso::ofertaParaEscrita((int) $atividade['oferta_id']);
        $d = Validator::validar($req->all(), [
            'nota' => 'nullable|numeric|min:0|max:1000',
            'feedback' => 'nullable|string|max:10000',
        ]);
        // Sem nota máxima própria, vale a da avaliação ligada ou a do ano letivo.
        $maxima = $atividade['nota_maxima'] ?? Db::valor(
            'SELECT COALESCE(av.nota_maxima, al.nota_maxima) FROM ofertas o JOIN turmas t ON t.id = o.turma_id
               JOIN anos_letivos al ON al.id = t.ano_letivo_id LEFT JOIN avaliacoes av ON av.id = ?
              WHERE o.escola_id = ? AND o.id = ?',
            [$atividade['avaliacao_id'], Context::escolaId(), $atividade['oferta_id']]
        );
        if (isset($d['nota']) && $maxima !== null && $d['nota'] > (float) $maxima) {
            throw HttpException::invalido(['nota' => ["A nota máxima desta atividade é {$maxima}."]]);
        }

        Db::transacao(function () use ($d, $entrega, $atividade) {
            Db::table('entregas')->where('id', $entrega['id'])->update($d + ['corrigido_em' => Db::agora(), 'corrigido_por' => Context::usuarioId()]);
            if (isset($d['nota']) && $atividade['avaliacao_id'] !== null) {
                $avaliacao = Db::table('avaliacoes')->find((int) $atividade['avaliacao_id']);
                Diario::exigirAberto(Db::table('periodos')->find((int) $avaliacao['periodo_id']));
                $escalaAtividade = (float) ($atividade['nota_maxima'] ?? $avaliacao['nota_maxima']);
                $valor = round($d['nota'] / $escalaAtividade * (float) $avaliacao['nota_maxima'], 2);
                Db::executar(
                    'INSERT INTO notas (escola_id, avaliacao_id, aluno_id, valor, lancado_por, created_at) VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE valor = VALUES(valor), lancado_por = VALUES(lancado_por)',
                    [Context::escolaId(), $avaliacao['id'], $entrega['aluno_id'], $valor, Context::usuarioId(), Db::agora()]
                );
            }
        });

        $usuario = Db::table('alunos')->find((int) $entrega['aluno_id'])['usuario_id'] ?? null;
        if ($usuario) {
            Notificador::enviar([(int) $usuario], 'correcao', "Atividade corrigida: {$atividade['titulo']}", null, 'atividade', (int) $atividade['id']);
        }
        return Response::data($this->formatarEntrega(Db::table('entregas')->find((int) $entrega['id'])));
    }

    private static function atividade(int $id): array
    {
        return Db::table('atividades')->where('tipo', 'atividade')->findOrFail($id, 'Atividade não encontrada.');
    }

    private function validarAvaliacao(array $d, array $oferta): void
    {
        if (!empty($d['avaliacao_id'])) {
            $av = Db::table('avaliacoes')->find($d['avaliacao_id']);
            if (!$av || (int) $av['oferta_id'] !== (int) $oferta['id']) {
                throw HttpException::invalido(['avaliacao_id' => ['A avaliação deve ser desta mesma turma/disciplina.']]);
            }
        }
    }

    private function detalhe(int $id): array
    {
        $a = Db::first(
            'SELECT at.*, d.nome AS disciplina, t.nome AS turma, u.nome AS professor
               FROM atividades at
               JOIN ofertas o ON o.id = at.oferta_id
               JOIN disciplinas d ON d.id = o.disciplina_id
               JOIN turmas t ON t.id = o.turma_id
               LEFT JOIN usuarios u ON u.id = at.criado_por
              WHERE at.escola_id = ? AND at.id = ?',
            [Context::escolaId(), $id]
        );
        $a['arquivo'] = Storage::resumo($a['arquivo_id'] !== null ? (int) $a['arquivo_id'] : null);
        unset($a['arquivo_id']);
        return Saida::numeros(Saida::item($a, self::BOOLS), 'nota_maxima');
    }

    private function formatarEntrega(array $e): array
    {
        return [
            'id' => (int) $e['id'],
            'texto' => $e['texto'],
            'arquivo' => Storage::resumo($e['arquivo_id'] !== null ? (int) $e['arquivo_id'] : null),
            'entregue_em' => $e['entregue_em'],
            'atrasada' => (bool) $e['atrasada'],
            'nota' => $e['nota'] !== null ? (float) $e['nota'] : null,
            'feedback' => $e['feedback'],
            'corrigido_em' => $e['corrigido_em'],
        ];
    }
}
