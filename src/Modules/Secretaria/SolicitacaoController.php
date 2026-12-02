<?php

declare(strict_types=1);

namespace Sam\Modules\Secretaria;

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
use Sam\Dominio\Boletim;
use Sam\Dominio\Documentos;
use Sam\Dominio\Notificador;
use Sam\Dominio\Pessoas;
use Sam\Modules\Pessoas\MatriculaController;

/**
 * Tudo o que se pede à escola: documentos, rematrícula e suporte.
 * Corrige: declaração que nunca gravava (colunas faltando), rematrícula com
 * prazo fixo de 2024 e aluno vindo do formulário, suporte sem login com
 * upload executável e credencial de e-mail no código.
 */
final class SolicitacaoController
{
    private const DOCUMENTOS = ['declaracao_matricula', 'declaracao_frequencia', 'historico_escolar'];

    public function listar(Request $req): Response
    {
        $where = ['s.escola_id = ?'];
        $params = [Context::escolaId()];
        if (!Context::e(...Papel::EQUIPE)) {
            $alunos = $this->alunosDoUsuario();
            $where[] = '(s.solicitante_id = ?' . ($alunos ? ' OR s.aluno_id IN (' . Db::marcadores($alunos) . ')' : '') . ')';
            array_push($params, Context::usuarioId(), ...$alunos);
        }
        foreach (['status', 'tipo'] as $filtro) {
            if ($req->query($filtro)) {
                $where[] = "s.{$filtro} = ?";
                $params[] = $req->query($filtro);
            }
        }
        if ($req->queryInt('aluno_id') !== null) {
            $where[] = 's.aluno_id = ?';
            $params[] = $req->queryInt('aluno_id');
        }
        $linhas = Db::select(
            'SELECT s.id, s.protocolo, s.tipo, s.categoria, s.assunto, s.status, s.aluno_id, a.nome AS aluno,
                    s.solicitante_id, u.nome AS solicitante, s.codigo_validacao IS NOT NULL AS tem_documento,
                    s.created_at, s.atendido_em
               FROM solicitacoes s
               JOIN usuarios u ON u.id = s.solicitante_id
               LEFT JOIN alunos a ON a.id = s.aluno_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY s.id DESC LIMIT 200',
            $params
        );
        return Response::data(Saida::lista($linhas, ['tem_documento']));
    }

    public function criar(Request $req): Response
    {
        $d = Validator::validar($req->all(), [
            'tipo' => 'required|in:declaracao_matricula,declaracao_frequencia,historico_escolar,rematricula,suporte,outro',
            'aluno_id' => 'int',
            'ano_letivo_id' => 'int',
            'categoria' => 'in:duvida,problema_tecnico,secretaria,financeiro,sugestao,outro',
            'assunto' => 'nullable|string|max:150',
            'descricao' => 'nullable|string|max:10000',
        ]);
        $exigeAluno = in_array($d['tipo'], [...self::DOCUMENTOS, 'rematricula'], true);

        if ($exigeAluno) {
            if (Context::e(Papel::PROFESSOR)) {
                throw HttpException::proibido('Documentos e rematrícula são pedidos pelo aluno, responsável ou secretaria.');
            }
            $d['aluno_id'] = $this->alunoPermitido($d['aluno_id'] ?? null);
        } elseif (isset($d['aluno_id'])) {
            $d['aluno_id'] = $this->alunoPermitido($d['aluno_id']);
        }
        if (in_array($d['tipo'], ['suporte', 'outro'], true) && empty($d['assunto'])) {
            throw HttpException::invalido(['assunto' => ['Informe o assunto.']]);
        }

        if ($d['tipo'] === 'rematricula') {
            $d['ano_letivo_id'] = $this->validarRematricula((int) $d['aluno_id'], $d['ano_letivo_id'] ?? null);
        } else {
            unset($d['ano_letivo_id']);
        }
        if (in_array($d['tipo'], self::DOCUMENTOS, true)
            && Db::table('solicitacoes')->where('aluno_id', $d['aluno_id'])->where('tipo', $d['tipo'])->whereIn('status', ['pendente', 'em_analise'])->exists()) {
            throw HttpException::conflito('Já existe um pedido deste documento em andamento.');
        }

        $anexo = $req->file('anexo');
        $id = Db::transacao(function () use ($d, $anexo) {
            if ($anexo) {
                $d['anexo_arquivo_id'] = Storage::salvarUpload($anexo, 'solicitacoes')['id'];
            }
            return Db::table('solicitacoes')->insert($d + [
                'protocolo' => Pessoas::protocolo('solicitacoes'),
                'solicitante_id' => Context::usuarioId(),
                'created_at' => Db::agora(),
            ]);
        });
        $s = Db::table('solicitacoes')->find($id);
        Notificador::enviar(
            array_diff(Notificador::equipe(), [Context::usuarioId()]),
            'solicitacao',
            "Nova solicitação {$s['protocolo']}: " . str_replace('_', ' ', $d['tipo']),
            $d['assunto'] ?? null,
            'solicitacao',
            $id,
            true
        );
        return Response::criado($this->detalhe($id));
    }

    public function mostrar(Request $req): Response
    {
        $this->acessivel($req->id());
        return Response::data($this->detalhe($req->id()));
    }

    /** Atendimento pela equipe: em_analise, deferir ou indeferir. */
    public function atender(Request $req): Response
    {
        $s = Db::table('solicitacoes')->findOrFail($req->id(), 'Solicitação não encontrada.');
        $d = Validator::validar($req->all(), [
            'acao' => 'required|in:em_analise,deferir,indeferir',
            'resposta' => 'nullable|string|max:10000',
            'turma_id' => 'int',
        ]);
        if (!in_array($s['status'], ['pendente', 'em_analise'], true)) {
            throw HttpException::regra("A solicitação já está \"{$s['status']}\".");
        }
        if ($d['acao'] === 'indeferir' && empty($d['resposta'])) {
            throw HttpException::invalido(['resposta' => ['Explique o motivo do indeferimento.']]);
        }

        Db::transacao(function () use ($s, $d) {
            $dados = [
                'status' => ['em_analise' => 'em_analise', 'deferir' => 'deferida', 'indeferir' => 'indeferida'][$d['acao']],
                'resposta' => $d['resposta'] ?? $s['resposta'],
                'atendido_por' => Context::usuarioId(),
                'atendido_em' => Db::agora(),
            ];
            if ($d['acao'] === 'deferir') {
                if (in_array($s['tipo'], self::DOCUMENTOS, true)) {
                    Documentos::emitir((int) $s['aluno_id'], $s['tipo'], (int) $s['id']);
                } elseif ($s['tipo'] === 'rematricula') {
                    $turma = Acesso::exigirNaEscola('turmas', $d['turma_id'] ?? null, 'turma_id')
                        ?? throw HttpException::invalido(['turma_id' => ['Informe a turma da rematrícula.']]);
                    if ((int) $turma['ano_letivo_id'] !== (int) $s['ano_letivo_id']) {
                        throw HttpException::invalido(['turma_id' => ['A turma deve ser do ano letivo da rematrícula.']]);
                    }
                    $ano = Db::table('anos_letivos')->find((int) $s['ano_letivo_id']);
                    $dados['matricula_id'] = MatriculaController::matricular((int) $s['aluno_id'], (int) $turma['id'], max($ano['inicio'], date('Y-m-d')), 'Rematrícula ' . $s['protocolo']);
                }
            }
            Db::table('solicitacoes')->where('id', $s['id'])->update($dados);
            Auditoria::registrar('atender', 'solicitacao', (int) $s['id'], ['status' => $s['status']], $dados);
        });

        Notificador::enviar([(int) $s['solicitante_id']], 'solicitacao', "Solicitação {$s['protocolo']} atualizada", $d['resposta'] ?? null, 'solicitacao', (int) $s['id'], true);
        return Response::data($this->detalhe((int) $s['id']));
    }

    public function cancelar(Request $req): Response
    {
        $s = $this->acessivel($req->id());
        if ((int) $s['solicitante_id'] !== Context::usuarioId()) {
            throw HttpException::proibido('Só quem fez a solicitação pode cancelá-la.');
        }
        if (!in_array($s['status'], ['pendente', 'em_analise'], true)) {
            throw HttpException::regra('Só é possível cancelar solicitações em andamento.');
        }
        Db::table('solicitacoes')->where('id', $s['id'])->update(['status' => 'cancelada']);
        return Response::data($this->detalhe((int) $s['id']));
    }

    public function anexo(Request $req): Response
    {
        $s = $this->acessivel($req->id());
        return Storage::download($s['anexo_arquivo_id'] !== null ? (int) $s['anexo_arquivo_id'] : null);
    }

    /** Equipe, quem pediu, ou o aluno/responsável do aluno envolvido. */
    private function acessivel(int $id): array
    {
        $s = Db::table('solicitacoes')->findOrFail($id, 'Solicitação não encontrada.');
        $permitido = Context::e(...Papel::EQUIPE)
            || (int) $s['solicitante_id'] === Context::usuarioId()
            || ($s['aluno_id'] !== null && in_array((int) $s['aluno_id'], $this->alunosDoUsuario(), true));
        if (!$permitido) {
            throw HttpException::naoEncontrado('Solicitação não encontrada.');
        }
        return $s;
    }

    /** Aluno "próprio" do usuário logado (o próprio aluno ou os filhos do responsável). */
    private function alunosDoUsuario(): array
    {
        return match (Context::papel()) {
            Papel::ALUNO => [(int) Acesso::alunoLogado()['id']],
            Papel::RESPONSAVEL => Acesso::filhosIds(),
            default => [],
        };
    }

    private function alunoPermitido(?int $alunoId): int
    {
        if (Context::e(Papel::ALUNO)) {
            $proprio = (int) Acesso::alunoLogado()['id'];
            if ($alunoId !== null && $alunoId !== $proprio) {
                throw HttpException::proibido('Você só pode fazer pedidos para si mesmo.');
            }
            return $proprio;
        }
        if ($alunoId === null) {
            $filhos = Context::e(Papel::RESPONSAVEL) ? Acesso::filhosIds() : [];
            if (count($filhos) !== 1) {
                throw HttpException::invalido(['aluno_id' => ['Informe o aluno.']]);
            }
            return $filhos[0];
        }
        if (Context::e(Papel::RESPONSAVEL) && !in_array($alunoId, Acesso::filhosIds(), true)) {
            throw HttpException::proibido('Você não é responsável por este aluno.');
        }
        if (Context::e(Papel::PROFESSOR) && !Acesso::podeVerAluno($alunoId)) {
            throw HttpException::proibido('Você só pode citar alunos das suas turmas.');
        }
        Acesso::exigirNaEscola('alunos', $alunoId, 'aluno_id');
        return $alunoId;
    }

    /** Janela de rematrícula configurada no ano letivo de destino (antes: datas fixas de 2024). */
    private function validarRematricula(int $alunoId, ?int $anoId): int
    {
        if ($anoId === null) {
            $atual = Boletim::anoAtual();
            $destino = Db::table('anos_letivos')->where('status', 'planejamento')->where('ano', '>', (int) ($atual['ano'] ?? 0))->orderBy('ano')->first();
        } else {
            $destino = Acesso::exigirNaEscola('anos_letivos', $anoId, 'ano_letivo_id');
        }
        if (!$destino || $destino['status'] === 'encerrado') {
            throw HttpException::regra('Não há ano letivo aberto para rematrícula.', 'sem_rematricula');
        }
        $hoje = date('Y-m-d');
        if (!$destino['rematricula_inicio'] || $hoje < $destino['rematricula_inicio'] || $hoje > $destino['rematricula_fim']) {
            throw HttpException::regra(
                $destino['rematricula_inicio']
                    ? 'Fora do prazo de rematrícula (' . date('d/m/Y', strtotime($destino['rematricula_inicio'])) . ' a ' . date('d/m/Y', strtotime($destino['rematricula_fim'])) . ').'
                    : "O período de rematrícula para {$destino['ano']} ainda não foi definido.",
                'fora_do_prazo'
            );
        }
        if (Db::table('matriculas')->where('aluno_id', $alunoId)->where('ano_letivo_id', $destino['id'])->where('status', 'ativa')->exists()) {
            throw HttpException::conflito("O aluno já está matriculado em {$destino['ano']}.");
        }
        if (Db::table('solicitacoes')->where('aluno_id', $alunoId)->where('tipo', 'rematricula')->where('ano_letivo_id', $destino['id'])->whereIn('status', ['pendente', 'em_analise'])->exists()) {
            throw HttpException::conflito('Já existe um pedido de rematrícula em andamento.');
        }
        return (int) $destino['id'];
    }

    private function detalhe(int $id): array
    {
        $s = Db::first(
            'SELECT s.*, a.nome AS aluno, u.nome AS solicitante, at.nome AS atendente
               FROM solicitacoes s
               JOIN usuarios u ON u.id = s.solicitante_id
               LEFT JOIN alunos a ON a.id = s.aluno_id
               LEFT JOIN usuarios at ON at.id = s.atendido_por
              WHERE s.escola_id = ? AND s.id = ?',
            [Context::escolaId(), $id]
        );
        $s['anexo'] = Storage::resumo($s['anexo_arquivo_id'] !== null ? (int) $s['anexo_arquivo_id'] : null);
        $s['tem_documento'] = $s['documento_arquivo_id'] !== null;
        unset($s['anexo_arquivo_id'], $s['documento_arquivo_id'], $s['hash_documento']);
        return Saida::item($s);
    }
}
