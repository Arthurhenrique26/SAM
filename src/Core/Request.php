<?php

declare(strict_types=1);

namespace Sam\Core;

final class Request
{
    /** Parâmetros da rota, ex.: {id}. */
    public array $params = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        private readonly array $headers = [],
        public readonly array $files = [],
        public readonly string $ip = '127.0.0.1',
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        $headers = [];
        foreach ($_SERVER as $chave => $valor) {
            if (str_starts_with($chave, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($chave, 5)))] = $valor;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        // Apache às vezes não repassa o Authorization em HTTP_AUTHORIZATION
        if (!isset($headers['authorization']) && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strtolower($k) === 'authorization') {
                    $headers['authorization'] = $v;
                }
            }
        }

        $body = $_POST;
        if (str_contains($headers['content-type'] ?? '', 'application/json')) {
            $bruto = file_get_contents('php://input') ?: '';
            if ($bruto !== '') {
                $json = json_decode($bruto, true);
                if (!is_array($json)) {
                    throw new HttpException(400, 'JSON inválido no corpo da requisição.', 'json_invalido');
                }
                $body = $json;
            }
        }

        return new self($method, rtrim($path, '/') ?: '/', $_GET, $body, $headers, $_FILES, self::ipDoCliente($headers));
    }

    /**
     * IP real do cliente. Atrás de proxies (Cloud Run, Firebase Hosting, load
     * balancer) o REMOTE_ADDR é do proxy; TRUSTED_PROXY_HOPS diz quantos saltos
     * finais do X-Forwarded-For são confiáveis. Com 0 (padrão) o cabeçalho é
     * ignorado: o cliente poderia forjá-lo para escapar do limite de tentativas.
     */
    private static function ipDoCliente(array $headers): string
    {
        $remoto = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $saltos = (int) Env::get('TRUSTED_PROXY_HOPS', 0);
        if ($saltos <= 0 || empty($headers['x-forwarded-for'])) {
            return $remoto;
        }
        $cadeia = array_values(array_filter(array_map('trim', explode(',', (string) $headers['x-forwarded-for']))));
        $cadeia[] = $remoto;
        $ip = $cadeia[max(0, count($cadeia) - 1 - $saltos)];
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : $remoto;
    }

    public function input(string $chave, mixed $padrao = null): mixed
    {
        return $this->body[$chave] ?? $padrao;
    }

    public function all(): array
    {
        return $this->body;
    }

    public function query(string $chave, mixed $padrao = null): mixed
    {
        $valor = $this->query[$chave] ?? null;
        if (!is_scalar($valor)) {
            return $padrao; // ?campo[]=... não é aceito em filtros
        }
        $valor = mb_substr((string) $valor, 0, 500);
        return $valor === '' ? $padrao : $valor;
    }

    public function queryInt(string $chave): ?int
    {
        $valor = $this->query($chave);
        if ($valor === null) {
            return null;
        }
        if (!is_numeric($valor)) {
            throw HttpException::invalido([$chave => ['Deve ser um número inteiro.']]);
        }
        return (int) $valor;
    }

    public function header(string $nome): ?string
    {
        return $this->headers[strtolower($nome)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization') ?? '';
        return preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : null;
    }

    public function file(string $nome): ?array
    {
        $arquivo = $this->files[$nome] ?? null;
        if (!is_array($arquivo) || ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $arquivo;
    }

    /** Parâmetro numérico da rota (ex.: {id}). */
    public function id(string $nome = 'id'): int
    {
        return (int) ($this->params[$nome] ?? 0);
    }

    public function param(string $nome): ?string
    {
        return $this->params[$nome] ?? null;
    }
}
