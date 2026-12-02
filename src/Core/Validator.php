<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Validação de entrada. Devolve SOMENTE os campos declarados nas regras,
 * já convertidos para o tipo certo. Campos extras enviados pelo cliente são
 * descartados, o que impede atribuição em massa (ex.: aluno mandar "papel"
 * ou "escola_id" no corpo).
 *
 * Regras: required, nullable, string, int, numeric, bool, email, date,
 * datetime, time, array, cpf, senha, telefone, slug, url, in:a,b,
 * min:n, max:n. Listas: 'itens' => 'required|array', 'itens.*.id' => 'required|int',
 * ou 'ids.*' => 'int'.
 */
final class Validator
{
    public static function validar(array $dados, array $regras): array
    {
        $erros = [];
        $saida = [];
        $filhas = [];
        $objetos = [];

        foreach ($regras as $campo => $regra) {
            if (str_contains($campo, '.*')) {
                [$pai, $resto] = explode('.*', $campo, 2);
                $filhas[$pai][ltrim($resto, '.')] = $regra;
                continue;
            }
            if (str_contains($campo, '.')) {
                // Objeto aninhado: 'diretor' => 'required|array', 'diretor.nome' => 'required|string'
                [$pai, $sub] = explode('.', $campo, 2);
                $objetos[$pai][$sub] = $regra;
                continue;
            }
            $resultado = self::campo($campo, $dados, self::parse($regra), $erros);
            if ($resultado !== self::class) {
                $saida[$campo] = $resultado;
            }
        }

        foreach ($objetos as $pai => $regrasObjeto) {
            if (!isset($saida[$pai]) || !is_array($saida[$pai])) {
                continue;
            }
            $errosObjeto = [];
            $saida[$pai] = self::validarObjeto($saida[$pai], $regrasObjeto, $errosObjeto);
            foreach ($errosObjeto as $sub => $msgs) {
                $erros["{$pai}.{$sub}"] = $msgs;
            }
        }

        foreach ($filhas as $pai => $regrasFilhas) {
            if (!isset($saida[$pai]) || !is_array($saida[$pai])) {
                continue;
            }
            $lista = [];
            foreach (array_values($saida[$pai]) as $i => $item) {
                if (array_key_exists('', $regrasFilhas)) {
                    $tmp = ['v' => $item];
                    $errosItem = [];
                    $valor = self::campo('v', $tmp, self::parse($regrasFilhas['']), $errosItem);
                    foreach ($errosItem as $msgs) {
                        $erros["{$pai}.{$i}"] = $msgs;
                    }
                    $lista[] = $valor === self::class ? null : $valor;
                    continue;
                }
                if (!is_array($item)) {
                    $erros["{$pai}.{$i}"] = ['Deve ser um objeto.'];
                    continue;
                }
                $errosItem = [];
                $limpo = [];
                foreach ($regrasFilhas as $sub => $regraSub) {
                    $valor = self::campo($sub, $item, self::parse($regraSub), $errosItem);
                    if ($valor !== self::class) {
                        $limpo[$sub] = $valor;
                    }
                }
                foreach ($errosItem as $sub => $msgs) {
                    $erros["{$pai}.{$i}.{$sub}"] = $msgs;
                }
                $lista[] = $limpo;
            }
            $saida[$pai] = $lista;
        }

        if ($erros) {
            throw HttpException::invalido($erros);
        }
        return $saida;
    }

    private static function validarObjeto(array $dados, array $regras, array &$erros): array
    {
        $limpo = [];
        foreach ($regras as $sub => $regra) {
            $valor = self::campo($sub, $dados, self::parse($regra), $erros);
            if ($valor !== self::class) {
                $limpo[$sub] = $valor;
            }
        }
        return $limpo;
    }

    private static function parse(string|array $regra): array
    {
        $partes = is_array($regra) ? $regra : explode('|', $regra);
        $saida = [];
        foreach ($partes as $parte) {
            [$nome, $arg] = array_pad(explode(':', $parte, 2), 2, null);
            $saida[$nome] = $arg;
        }
        return $saida;
    }

    /** Retorna o valor limpo ou self::class quando o campo deve ser omitido. */
    private static function campo(string $campo, array $dados, array $r, array &$erros): mixed
    {
        $presente = array_key_exists($campo, $dados);
        $valor = $presente ? $dados[$campo] : null;
        if (is_string($valor) && !isset($r['senha'])) {
            $valor = trim($valor);
        }
        $vazio = $valor === null || $valor === '' || (is_array($valor) && $valor === [] && isset($r['required']));

        if ($vazio) {
            if (array_key_exists('required', $r)) {
                $erros[$campo][] = 'Campo obrigatório.';
                return self::class;
            }
            if (array_key_exists('nullable', $r) && $presente) {
                return null;
            }
            return self::class;
        }

        $erro = null;
        $tamanho = null; // usado por min/max

        if (array_key_exists('int', $r)) {
            if (filter_var($valor, FILTER_VALIDATE_INT) === false || is_bool($valor)) {
                $erro = 'Deve ser um número inteiro.';
            } else {
                $valor = (int) $valor;
                $tamanho = $valor;
            }
        } elseif (array_key_exists('numeric', $r)) {
            if (!is_numeric($valor) || is_bool($valor)) {
                $erro = 'Deve ser um número.';
            } else {
                $valor = (float) $valor;
                $tamanho = $valor;
            }
        } elseif (array_key_exists('bool', $r)) {
            $bool = filter_var($valor, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool === null) {
                $erro = 'Deve ser verdadeiro ou falso.';
            } else {
                $valor = $bool;
            }
        } elseif (array_key_exists('array', $r)) {
            if (!is_array($valor)) {
                $erro = 'Deve ser uma lista.';
            } else {
                $tamanho = count($valor);
            }
        } else {
            if (!is_scalar($valor)) {
                $erro = 'Deve ser um texto.';
            } else {
                $valor = (string) $valor;
                $tamanho = mb_strlen($valor);
            }
        }

        if ($erro === null && is_string($valor)) {
            [$valor, $erro] = self::formatos($valor, $r);
            if ($erro === null && $valor !== null) {
                $tamanho = mb_strlen($valor);
            }
        }

        if ($erro === null && isset($r['in'])) {
            $opcoes = explode(',', $r['in']);
            if (!in_array((string) (is_bool($valor) ? (int) $valor : $valor), $opcoes, true)) {
                $erro = 'Valor inválido. Opções: ' . implode(', ', $opcoes) . '.';
            }
        }

        if ($erro === null && $tamanho !== null) {
            $sufixo = is_string($valor) ? ' caracteres' : (is_array($valor) ? ' itens' : '');
            if (isset($r['min']) && $tamanho < (float) $r['min']) {
                $erro = "Mínimo: {$r['min']}{$sufixo}.";
            } elseif (isset($r['max']) && $tamanho > (float) $r['max']) {
                $erro = "Máximo: {$r['max']}{$sufixo}.";
            }
        }

        if ($erro !== null) {
            $erros[$campo][] = $erro;
            return self::class;
        }
        return $valor;
    }

    /** @return array{0: mixed, 1: ?string} */
    private static function formatos(string $valor, array $r): array
    {
        if (array_key_exists('email', $r)) {
            $valor = mb_strtolower($valor);
            return filter_var($valor, FILTER_VALIDATE_EMAIL) ? [$valor, null] : [$valor, 'E-mail inválido.'];
        }
        if (array_key_exists('date', $r)) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $valor);
            return ($d && $d->format('Y-m-d') === $valor) ? [$valor, null] : [$valor, 'Data inválida (use AAAA-MM-DD).'];
        }
        if (array_key_exists('datetime', $r)) {
            $normal = str_replace('T', ' ', substr($valor, 0, 19));
            foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
                $d = \DateTimeImmutable::createFromFormat('!' . $fmt, $normal);
                if ($d && $d->format($fmt) === $normal) {
                    return [$d->format('Y-m-d H:i:s'), null];
                }
            }
            return [$valor, 'Data e hora inválidas (use AAAA-MM-DD HH:MM).'];
        }
        if (array_key_exists('time', $r)) {
            if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:([0-5]\d))?$/', $valor, $m)) {
                return ["{$m[1]}:{$m[2]}:" . ($m[4] ?? '00'), null];
            }
            return [$valor, 'Horário inválido (use HH:MM).'];
        }
        if (array_key_exists('cpf', $r)) {
            $digitos = preg_replace('/\D/', '', $valor);
            return self::cpfValido($digitos) ? [$digitos, null] : [$valor, 'CPF inválido.'];
        }
        if (array_key_exists('telefone', $r)) {
            $digitos = preg_replace('/\D/', '', $valor);
            return (strlen($digitos) >= 10 && strlen($digitos) <= 13) ? [$digitos, null] : [$valor, 'Telefone inválido.'];
        }
        if (array_key_exists('senha', $r)) {
            if (mb_strlen($valor) < 8 || !preg_match('/\pL/u', $valor) || !preg_match('/\d/', $valor)) {
                return [$valor, 'A senha precisa ter pelo menos 8 caracteres, com letras e números.'];
            }
            return [$valor, null];
        }
        if (array_key_exists('slug', $r)) {
            $valor = mb_strtolower($valor);
            return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $valor) ? [$valor, null] : [$valor, 'Use apenas letras minúsculas, números e hífen.'];
        }
        if (array_key_exists('url', $r)) {
            $ok = filter_var($valor, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $valor);
            return $ok ? [$valor, null] : [$valor, 'URL inválida.'];
        }
        return [$valor, null];
    }

    public static function cpfValido(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $soma = 0;
            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $cpf[$i] * (($t + 1) - $i);
            }
            $digito = ((10 * $soma) % 11) % 10;
            if ((int) $cpf[$t] !== $digito) {
                return false;
            }
        }
        return true;
    }
}
