<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Gerador de PDF mínimo em PHP puro (A4, Helvetica, texto com quebra de linha).
 * Suficiente para declarações e históricos; para layouts ricos, use uma
 * biblioteca dedicada.
 */
final class Pdf
{
    private const LARGURA = 595.28;
    private const ALTURA = 841.89;
    private const MARGEM = 56.0;

    private array $paginas = [];
    private string $atual = '';
    private float $y;

    public function __construct()
    {
        $this->novaPagina();
    }

    public function titulo(string $texto, float $tamanho = 16): self
    {
        return $this->paragrafo($texto, $tamanho, true, 'C');
    }

    public function paragrafo(string $texto, float $tamanho = 11, bool $negrito = false, string $alinhamento = 'L'): self
    {
        $alturaLinha = $tamanho * 1.45;
        foreach ($this->quebrar($texto, $tamanho, $negrito) as $linha) {
            if ($this->y - $alturaLinha < self::MARGEM) {
                $this->novaPagina();
            }
            $this->y -= $alturaLinha;
            $largura = $this->larguraTexto($linha, $tamanho, $negrito);
            $x = match ($alinhamento) {
                'C' => (self::LARGURA - $largura) / 2,
                'R' => self::LARGURA - self::MARGEM - $largura,
                default => self::MARGEM,
            };
            $this->atual .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $negrito ? 'F2' : 'F1', $tamanho, $x, $this->y, $this->escapar($linha));
        }
        return $this;
    }

    /** Linha de tabela simples com colunas de larguras relativas. */
    public function linhaTabela(array $celulas, array $larguras, float $tamanho = 9, bool $negrito = false): self
    {
        $alturaLinha = $tamanho * 1.6;
        if ($this->y - $alturaLinha < self::MARGEM) {
            $this->novaPagina();
        }
        $this->y -= $alturaLinha;
        $util = self::LARGURA - 2 * self::MARGEM;
        $total = array_sum($larguras);
        $x = self::MARGEM;
        foreach ($celulas as $i => $celula) {
            $w = $util * $larguras[$i] / $total;
            $texto = (string) $celula;
            while ($texto !== '' && $this->larguraTexto($texto, $tamanho, $negrito) > $w - 4) {
                $texto = mb_substr($texto, 0, -1);
            }
            $this->atual .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $negrito ? 'F2' : 'F1', $tamanho, $x, $this->y, $this->escapar($texto));
            $x += $w;
        }
        $this->atual .= sprintf("%.2F %.2F m %.2F %.2F l 0.8 G S 0 G\n", self::MARGEM, $this->y - 3, self::LARGURA - self::MARGEM, $this->y - 3);
        return $this;
    }

    public function espaco(float $pontos = 12): self
    {
        $this->y -= $pontos;
        return $this;
    }

    public function gerar(): string
    {
        $this->paginas[] = $this->atual;
        $objetos = [];
        $objetos[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objetos[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objetos[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $kids = [];
        $n = 5;
        foreach ($this->paginas as $conteudo) {
            $paginaId = $n++;
            $conteudoId = $n++;
            $kids[] = "{$paginaId} 0 R";
            $objetos[$paginaId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::LARGURA, self::ALTURA, $conteudoId);
            $objetos[$conteudoId] = '<< /Length ' . strlen($conteudo) . " >>\nstream\n{$conteudo}endstream";
        }
        $objetos[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objetos);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objetos as $id => $obj) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$obj}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objetos) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size ' . (count($objetos) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
        return $pdf;
    }

    private function novaPagina(): void
    {
        if ($this->atual !== '') {
            $this->paginas[] = $this->atual;
        }
        $this->atual = '';
        $this->y = self::ALTURA - self::MARGEM;
    }

    private function quebrar(string $texto, float $tamanho, bool $negrito): array
    {
        $util = self::LARGURA - 2 * self::MARGEM;
        $linhas = [];
        foreach (explode("\n", $texto) as $paragrafo) {
            $atual = '';
            foreach (preg_split('/\s+/u', trim($paragrafo)) as $palavra) {
                $teste = $atual === '' ? $palavra : "{$atual} {$palavra}";
                if ($this->larguraTexto($teste, $tamanho, $negrito) > $util && $atual !== '') {
                    $linhas[] = $atual;
                    $atual = $palavra;
                } else {
                    $atual = $teste;
                }
            }
            $linhas[] = $atual;
        }
        return $linhas;
    }

    /** Largura aproximada (média de glifos Helvetica). */
    private function larguraTexto(string $texto, float $tamanho, bool $negrito): float
    {
        $largura = 0.0;
        foreach (mb_str_split($texto) as $c) {
            $largura += match (true) {
                $c === ' ' => 0.278,
                str_contains('iljt.,;:!|\'I', $c) => 0.28,
                str_contains('mwMW', $c) => 0.85,
                ctype_upper($c) || str_contains('ÁÉÍÓÚÂÊÔÃÕÇ', $c) => 0.68,
                ctype_digit($c) => 0.556,
                default => 0.53,
            };
        }
        return $largura * $tamanho * ($negrito ? 1.05 : 1.0);
    }

    private function escapar(string $texto): string
    {
        $win = mb_convert_encoding($texto, 'Windows-1252', 'UTF-8');
        return str_replace(['\\', '(', ')', "\r"], ['\\\\', '\\(', '\\)', ''], $win);
    }
}
