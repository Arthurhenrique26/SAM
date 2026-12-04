<?php

declare(strict_types=1);

namespace Sam\Dominio;

use Sam\Core\Auditoria;
use Sam\Core\Context;
use Sam\Core\Db;
use Sam\Core\Env;
use Sam\Core\HttpException;
use Sam\Core\Pdf;
use Sam\Core\Storage;

/**
 * Emissão de documentos oficiais em PDF com código de validação público.
 * Substitui o gerarPDF.php (stub de teste) e os modelos HTML estáticos.
 */
final class Documentos
{
    public const TIPOS = [
        'declaracao_matricula' => 'Declaração de Matrícula',
        'declaracao_frequencia' => 'Declaração de Frequência',
        'historico_escolar' => 'Histórico Escolar',
    ];

    /**
     * Gera o PDF e grava na solicitação (código de validação + hash).
     * Sem solicitação (emissão direta pela secretaria), cria uma já deferida.
     */
    public static function emitir(int $alunoId, string $tipo, ?int $solicitacaoId = null): array
    {
        if (!isset(self::TIPOS[$tipo])) {
            throw HttpException::invalido(['tipo' => ['Tipo de documento inválido.']]);
        }
        $aluno = Db::table('alunos')->findOrFail($alunoId, 'Aluno não encontrado.');
        $escola = Db::first('SELECT * FROM escolas WHERE id = ?', [Context::escolaId()]);
        $codigo = self::codigo();

        $pdf = new Pdf();
        $pdf->titulo(mb_strtoupper($escola['nome']), 14);
        $endereco = trim(implode(' - ', array_filter([$escola['endereco'], $escola['cidade'], $escola['uf']])));
        if ($endereco !== '') {
            $pdf->paragrafo($endereco, 9, false, 'C');
        }
        if ($escola['cnpj']) {
            $pdf->paragrafo('CNPJ ' . self::formatarCnpj($escola['cnpj']), 9, false, 'C');
        }
        $pdf->espaco(30)->titulo(mb_strtoupper(self::TIPOS[$tipo]))->espaco(24);

        match ($tipo) {
            'declaracao_matricula' => self::declaracaoMatricula($pdf, $aluno),
            'declaracao_frequencia' => self::declaracaoFrequencia($pdf, $aluno),
            'historico_escolar' => self::historico($pdf, $aluno),
        };

        $pdf->espaco(30)->paragrafo(($escola['cidade'] ? $escola['cidade'] . ', ' : '') . self::dataPorExtenso(date('Y-m-d')) . '.', 11, false, 'R');
        $pdf->espaco(50)->paragrafo('_____________________________________', 11, false, 'C')
            ->paragrafo('Secretaria Escolar', 10, false, 'C');
        $url = rtrim((string) Env::get('APP_URL', ''), '/') . '/api/v1/documentos/validar/' . $codigo;
        $pdf->espaco(30)->paragrafo("Código de validação: {$codigo}", 9, true)
            ->paragrafo("Confira a autenticidade em: {$url}", 8);

        $conteudo = $pdf->gerar();
        $arquivo = Storage::salvarConteudo($conteudo, "{$tipo}-{$aluno['rm']}.pdf", 'application/pdf', 'documentos', 'pdf');
        $resultado = [
            'documento_arquivo_id' => $arquivo['id'],
            'codigo_validacao' => $codigo,
            'hash_documento' => hash('sha256', $conteudo),
        ];
        if ($solicitacaoId === null) {
            $solicitacaoId = Db::table('solicitacoes')->insert($resultado + [
                'protocolo' => Pessoas::protocolo('solicitacoes'),
                'tipo' => $tipo,
                'solicitante_id' => Context::usuarioId(),
                'aluno_id' => $alunoId,
                'status' => 'deferida',
                'resposta' => 'Emitido pela secretaria.',
                'atendido_por' => Context::usuarioId(),
                'atendido_em' => Db::agora(),
                'created_at' => Db::agora(),
            ]);
        } else {
            Db::table('solicitacoes')->where('id', $solicitacaoId)->update($resultado);
        }
        Auditoria::registrar('emitir_documento', 'solicitacao', $solicitacaoId, null, ['aluno_id' => $alunoId, 'tipo' => $tipo, 'codigo' => $codigo]);
        return Db::table('solicitacoes')->find($solicitacaoId);
    }

    private static function declaracaoMatricula(Pdf $pdf, array $aluno): void
    {
        $m = self::matriculaAtiva($aluno);
        $nascimento = $aluno['data_nascimento'] ? ', nascido(a) em ' . date('d/m/Y', strtotime($aluno['data_nascimento'])) : '';
        $pdf->paragrafo(
            "Declaramos, para os devidos fins, que {$aluno['nome']}, RM {$aluno['rm']}{$nascimento}, está regularmente matriculado(a) "
            . "nesta instituição de ensino, na turma {$m['turma']}" . ($m['serie'] ? " ({$m['serie']})" : '') . ', turno ' . self::turno($m['turno'])
            . ", no ano letivo de {$m['ano']}, desde " . date('d/m/Y', strtotime($m['data_inicio'])) . '.',
            12
        );
    }

    private static function declaracaoFrequencia(Pdf $pdf, array $aluno): void
    {
        $m = self::matriculaAtiva($aluno);
        $boletim = Boletim::calcular((int) $aluno['id'], (int) $m['ano_letivo_id']);
        $freq = $boletim['resumo']['frequencia_geral'];
        $pdf->paragrafo(
            "Declaramos, para os devidos fins, que {$aluno['nome']}, RM {$aluno['rm']}, matriculado(a) na turma {$m['turma']} no ano letivo de {$m['ano']}, "
            . ($freq !== null
                ? 'apresenta frequência de ' . number_format($freq, 2, ',', '.') . '% às aulas até a presente data.'
                : 'ainda não possui registros de frequência neste ano letivo.'),
            12
        );
    }

    private static function historico(Pdf $pdf, array $aluno): void
    {
        $pdf->paragrafo("Aluno(a): {$aluno['nome']}    RM: {$aluno['rm']}", 11, true);
        if ($aluno['data_nascimento']) {
            $pdf->paragrafo('Data de nascimento: ' . date('d/m/Y', strtotime($aluno['data_nascimento'])), 10);
        }
        $linhas = Db::table('resultados_finais')->where('aluno_id', $aluno['id'])->orderBy('ano')->orderBy('disciplina_nome')->get();
        if (!$linhas) {
            $pdf->espaco()->paragrafo('Não há anos letivos concluídos registrados para este aluno.', 11);
            return;
        }
        $larguras = [1, 4, 1.2, 1.2, 1, 2];
        $anoAtual = null;
        foreach ($linhas as $l) {
            if ($l['ano'] !== $anoAtual) {
                $anoAtual = $l['ano'];
                $pdf->espaco(14)->paragrafo("Ano letivo {$l['ano']} - Turma {$l['turma_nome']}", 11, true);
                $pdf->linhaTabela(['Ano', 'Componente curricular', 'Resultado', 'Freq. %', 'CH', 'Situação'], $larguras, 9, true);
            }
            $pdf->linhaTabela([
                $l['ano'],
                $l['disciplina_nome'],
                $l['conceito_final'] ?? ($l['forma_avaliacao'] === 'parecer' ? 'Parecer' : ($l['media_final'] !== null ? number_format((float) $l['media_final'], 2, ',', '') : '-')),
                $l['frequencia'] !== null ? number_format((float) $l['frequencia'], 1, ',', '') : '-',
                $l['carga_horaria'] ?? '-',
                str_replace('_', ' ', $l['situacao']),
            ], $larguras);
        }
    }

    private static function matriculaAtiva(array $aluno): array
    {
        return Db::first(
            "SELECT m.*, t.nome AS turma, t.serie, t.turno, al.ano FROM matriculas m
               JOIN turmas t ON t.id = m.turma_id JOIN anos_letivos al ON al.id = m.ano_letivo_id
              WHERE m.escola_id = ? AND m.aluno_id = ? AND m.status = 'ativa' ORDER BY m.id DESC LIMIT 1",
            [Context::escolaId(), $aluno['id']]
        ) ?? throw HttpException::regra('O aluno não tem matrícula ativa para emitir este documento.', 'sem_matricula_ativa');
    }

    /** Consulta pública de autenticidade (sem login, sem tenant). */
    public static function validar(string $codigo): ?array
    {
        $doc = Db::first(
            "SELECT d.tipo, d.atendido_em AS emitido_em, d.hash_documento AS hash_conteudo, a.nome AS aluno, e.nome AS escola
               FROM solicitacoes d JOIN alunos a ON a.id = d.aluno_id JOIN escolas e ON e.id = d.escola_id
              WHERE d.codigo_validacao = ? AND d.status = 'deferida'",
            [strtoupper($codigo)]
        );
        if (!$doc) {
            return null;
        }
        // Minimiza dado pessoal exposto: só o primeiro nome e iniciais.
        $partes = preg_split('/\s+/u', trim($doc['aluno']));
        $doc['aluno'] = array_shift($partes) . ' ' . implode(' ', array_map(fn ($p) => mb_substr($p, 0, 1) . '.', $partes));
        $doc['tipo'] = self::TIPOS[$doc['tipo']] ?? $doc['tipo'];
        return $doc;
    }

    private static function codigo(): string
    {
        $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $c = '';
            for ($i = 0; $i < 12; $i++) {
                $c .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
            }
            $codigo = implode('-', str_split($c, 4));
        } while (Db::valor('SELECT 1 FROM solicitacoes WHERE codigo_validacao = ?', [$codigo]));
        return $codigo;
    }

    private static function turno(string $t): string
    {
        return ['manha' => 'manhã', 'tarde' => 'tarde', 'noite' => 'noite', 'integral' => 'integral'][$t] ?? $t;
    }

    private static function formatarCnpj(string $c): string
    {
        return strlen($c) === 14 ? vsprintf('%s.%s.%s/%s-%s', [substr($c, 0, 2), substr($c, 2, 3), substr($c, 5, 3), substr($c, 8, 4), substr($c, 12)]) : $c;
    }

    private static function dataPorExtenso(string $data): string
    {
        $meses = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $t = strtotime($data);
        return date('j', $t) . ' de ' . $meses[(int) date('n', $t)] . ' de ' . date('Y', $t);
    }
}
