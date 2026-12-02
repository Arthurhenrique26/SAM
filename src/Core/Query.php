<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Construtor de consultas simples com escopo de tenant obrigatório.
 *
 * Em toda tabela que não está em Db::GLOBAIS, SELECT/UPDATE/DELETE recebem
 * "escola_id = <escola do contexto>" e o INSERT grava escola_id sozinho.
 * Sem escola no contexto, a consulta falha em vez de vazar dados.
 */
final class Query
{
    private array $wheres = [];
    private array $params = [];
    private array $ordens = [];
    private ?int $limite = null;
    private ?int $deslocamento = null;
    private string $colunas = '*';
    private bool $escopado;

    public function __construct(private readonly string $tabela)
    {
        self::validarIdentificador($tabela);
        $this->escopado = !in_array($tabela, Db::GLOBAIS, true);
    }

    public static function validarIdentificador(string $nome): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/i', $nome)) {
            throw new \InvalidArgumentException("Identificador SQL inválido: {$nome}");
        }
    }

    public function select(string ...$colunas): self
    {
        array_walk($colunas, [self::class, 'validarIdentificador']);
        $this->colunas = '`' . implode('`, `', $colunas) . '`';
        return $this;
    }

    public function where(string $coluna, mixed $operador, mixed $valor = null): self
    {
        if (func_num_args() === 2) {
            $valor = $operador;
            $operador = '=';
        }
        self::validarIdentificador($coluna);
        if (!in_array($operador, ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE'], true)) {
            throw new \InvalidArgumentException("Operador inválido: {$operador}");
        }
        if ($valor === null) {
            return $operador === '=' ? $this->whereNull($coluna) : $this->whereNotNull($coluna);
        }
        $this->wheres[] = "`{$coluna}` {$operador} ?";
        $this->params[] = Db::normalizar($valor);
        return $this;
    }

    public function whereIn(string $coluna, array $valores): self
    {
        self::validarIdentificador($coluna);
        if (!$valores) {
            $this->wheres[] = '1 = 0';
            return $this;
        }
        $this->wheres[] = "`{$coluna}` IN (" . Db::marcadores($valores) . ')';
        array_push($this->params, ...array_values($valores));
        return $this;
    }

    public function whereNull(string $coluna): self
    {
        self::validarIdentificador($coluna);
        $this->wheres[] = "`{$coluna}` IS NULL";
        return $this;
    }

    public function whereNotNull(string $coluna): self
    {
        self::validarIdentificador($coluna);
        $this->wheres[] = "`{$coluna}` IS NOT NULL";
        return $this;
    }

    /** Condição livre. Use apenas "?" para valores. */
    public function whereRaw(string $sql, array $params = []): self
    {
        $this->wheres[] = "({$sql})";
        array_push($this->params, ...array_values($params));
        return $this;
    }

    /** Busca textual em várias colunas (LIKE %termo%). */
    public function busca(?string $termo, string ...$colunas): self
    {
        if ($termo === null || trim($termo) === '') {
            return $this;
        }
        $like = '%' . addcslashes(trim($termo), '%_\\') . '%';
        $partes = [];
        foreach ($colunas as $coluna) {
            self::validarIdentificador($coluna);
            $partes[] = "`{$coluna}` LIKE ?";
            $this->params[] = $like;
        }
        $this->wheres[] = '(' . implode(' OR ', $partes) . ')';
        return $this;
    }

    public function orderBy(string $coluna, string $direcao = 'ASC'): self
    {
        self::validarIdentificador($coluna);
        $direcao = strtoupper($direcao) === 'DESC' ? 'DESC' : 'ASC';
        $this->ordens[] = "`{$coluna}` {$direcao}";
        return $this;
    }

    public function limit(int $limite): self
    {
        $this->limite = max(0, $limite);
        return $this;
    }

    public function offset(int $deslocamento): self
    {
        $this->deslocamento = max(0, $deslocamento);
        return $this;
    }

    private function compilarWhere(): array
    {
        $wheres = $this->wheres;
        $params = $this->params;
        if ($this->escopado) {
            array_unshift($wheres, '`escola_id` = ?');
            array_unshift($params, Context::escolaId());
        }
        return [$wheres ? ' WHERE ' . implode(' AND ', $wheres) : '', $params];
    }

    public function get(): array
    {
        [$where, $params] = $this->compilarWhere();
        $sql = "SELECT {$this->colunas} FROM `{$this->tabela}`{$where}";
        if ($this->ordens) {
            $sql .= ' ORDER BY ' . implode(', ', $this->ordens);
        }
        if ($this->limite !== null) {
            $sql .= ' LIMIT ' . $this->limite;
            if ($this->deslocamento !== null) {
                $sql .= ' OFFSET ' . $this->deslocamento;
            }
        }
        return Db::select($sql, $params);
    }

    public function first(): ?array
    {
        $copia = clone $this;
        $copia->limite = 1;
        return $copia->get()[0] ?? null;
    }

    public function firstOrFail(string $mensagem = 'Registro não encontrado.'): array
    {
        return $this->first() ?? throw HttpException::naoEncontrado($mensagem);
    }

    public function find(int $id): ?array
    {
        return (clone $this)->where('id', $id)->first();
    }

    public function findOrFail(int $id, string $mensagem = 'Registro não encontrado.'): array
    {
        return $this->find($id) ?? throw HttpException::naoEncontrado($mensagem);
    }

    public function count(): int
    {
        [$where, $params] = $this->compilarWhere();
        return (int) Db::valor("SELECT COUNT(*) FROM `{$this->tabela}`{$where}", $params);
    }

    public function exists(): bool
    {
        [$where, $params] = $this->compilarWhere();
        return Db::valor("SELECT 1 FROM `{$this->tabela}`{$where} LIMIT 1", $params) !== null;
    }

    public function pluck(string $coluna): array
    {
        return array_column((clone $this)->select($coluna)->get(), $coluna);
    }

    /**
     * Paginação a partir de ?pagina=&por_pagina= (máx. 100).
     * Retorna [itens, meta].
     */
    public function paginar(Request $req, int $padrao = 20): array
    {
        $porPagina = min(100, max(1, (int) ($req->query('por_pagina') ?? $padrao)));
        $pagina = max(1, (int) ($req->query('pagina') ?? 1));
        $total = $this->count();
        $itens = (clone $this)->limit($porPagina)->offset(($pagina - 1) * $porPagina)->get();
        return [$itens, [
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
            'total' => $total,
            'paginas' => (int) ceil($total / $porPagina),
        ]];
    }

    public function insert(array $dados): int
    {
        if ($this->escopado) {
            $escola = Context::escolaId();
            if (isset($dados['escola_id']) && (int) $dados['escola_id'] !== $escola) {
                throw new \LogicException('Tentativa de gravar registro em outra escola.');
            }
            $dados['escola_id'] = $escola;
        }
        return Db::inserir($this->tabela, $dados);
    }

    public function update(array $dados): int
    {
        if (!$dados) {
            return 0;
        }
        if ($this->escopado && array_key_exists('escola_id', $dados)) {
            throw new \LogicException('escola_id não pode ser alterado.');
        }
        $sets = [];
        $valores = [];
        foreach ($dados as $coluna => $valor) {
            self::validarIdentificador($coluna);
            $sets[] = "`{$coluna}` = ?";
            $valores[] = Db::normalizar($valor);
        }
        [$where, $params] = $this->compilarWhere();
        if ($where === '') {
            throw new \LogicException('UPDATE sem WHERE não é permitido.');
        }
        return Db::executar("UPDATE `{$this->tabela}` SET " . implode(', ', $sets) . $where, [...$valores, ...$params]);
    }

    public function delete(): int
    {
        [$where, $params] = $this->compilarWhere();
        if ($where === '') {
            throw new \LogicException('DELETE sem WHERE não é permitido.');
        }
        return Db::executar("DELETE FROM `{$this->tabela}`{$where}", $params);
    }
}
