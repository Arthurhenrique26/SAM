<?php

declare(strict_types=1);

namespace Sam\Core;

use Sam\Nuvem\Gcs;

/**
 * Armazenamento de arquivos fora da pasta pública (storage/app), separado por
 * escola. O tipo é conferido pelo conteúdo (finfo), não pela extensão; o nome
 * em disco é gerado pelo servidor. O download passa sempre por um endpoint
 * que checa permissão.
 *
 * STORAGE_DRIVER=local (disco, desenvolvimento) | gcs (Cloud Storage / Firebase
 * Storage, produção: o container do Cloud Run não tem disco persistente).
 */
final class Storage
{
    public static string $raiz = __DIR__ . '/../../storage/app';

    public const IMAGENS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public const DOCUMENTOS = self::IMAGENS + [
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/zip' => 'zip',
    ];

    /** Formatos Office são ZIPs; o finfo às vezes os identifica só como zip. */
    private const OFFICE_ZIP = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text',
    ];

    /**
     * Salva um upload vindo de $_FILES e devolve o registro de `arquivos`.
     * @param array<string,string> $tiposPermitidos mime => extensão
     */
    public static function salvarUpload(array $arquivo, string $contexto, array $tiposPermitidos = self::DOCUMENTOS): array
    {
        $erro = (int) ($arquivo['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($erro !== UPLOAD_ERR_OK) {
            $mensagem = in_array($erro, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Arquivo grande demais.' : 'Falha no envio do arquivo.';
            throw HttpException::invalido(['arquivo' => [$mensagem]]);
        }
        $tmp = (string) $arquivo['tmp_name'];
        if (!Env::testes() && !is_uploaded_file($tmp)) {
            throw HttpException::invalido(['arquivo' => ['Envio de arquivo inválido.']]);
        }
        $maximo = (int) Env::get('UPLOAD_MAX_MB', 10) * 1024 * 1024;
        $tamanho = filesize($tmp) ?: 0;
        if ($tamanho === 0 || $tamanho > $maximo) {
            throw HttpException::invalido(['arquivo' => ['O arquivo deve ter até ' . Env::get('UPLOAD_MAX_MB', 10) . ' MB.']]);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';
        $extOriginal = strtolower(pathinfo((string) ($arquivo['name'] ?? ''), PATHINFO_EXTENSION));
        if (in_array($mime, ['application/zip', 'application/octet-stream'], true) && isset(self::OFFICE_ZIP[$extOriginal])) {
            $mime = self::OFFICE_ZIP[$extOriginal];
        }
        if (!isset($tiposPermitidos[$mime])) {
            throw HttpException::invalido(['arquivo' => ['Tipo de arquivo não permitido. Aceitos: ' . implode(', ', array_unique(array_values($tiposPermitidos))) . '.']]);
        }

        $conteudo = file_get_contents($tmp);
        $nomeOriginal = mb_substr(basename((string) ($arquivo['name'] ?? 'arquivo')), 0, 200);
        return self::salvarConteudo($conteudo, $nomeOriginal, $mime, $contexto, $tiposPermitidos[$mime]);
    }

    /** Salva conteúdo gerado pelo sistema (ex.: PDF de declaração). */
    public static function salvarConteudo(string $conteudo, string $nomeOriginal, string $mime, string $contexto, ?string $extensao = null): array
    {
        $escola = Context::escolaId();
        $contexto = preg_replace('/[^a-z0-9_]/', '', strtolower($contexto)) ?: 'geral';
        $extensao ??= self::DOCUMENTOS[$mime] ?? 'bin';
        $relativo = sprintf('%d/%s/%s/%s.%s', $escola, $contexto, date('Y/m'), bin2hex(random_bytes(16)), $extensao);
        self::gravar($relativo, $conteudo, $mime);

        $uuid = self::uuid();
        $id = Db::table('arquivos')->insert([
            'uuid' => $uuid,
            'nome_original' => $nomeOriginal,
            'mime' => $mime,
            'tamanho' => strlen($conteudo),
            'caminho' => $relativo,
            'contexto' => $contexto,
            'enviado_por' => Context::usuarioIdOuNull(),
            'created_at' => Db::agora(),
        ]);
        return Db::table('arquivos')->findOrFail($id);
    }

    /** Resposta de download. A permissão de acesso deve ser checada ANTES por quem chama. */
    public static function download(?int $arquivoId, bool $inline = false): Response
    {
        if (!$arquivoId) {
            throw HttpException::naoEncontrado('Arquivo não encontrado.');
        }
        $arquivo = Db::table('arquivos')->findOrFail($arquivoId, 'Arquivo não encontrado.');
        return self::respostaDe($arquivo, $inline);
    }

    public static function respostaDe(array $arquivo, bool $inline = false): Response
    {
        if (self::gcs()) {
            $conteudo = Gcs::ler($arquivo['caminho']) ?? throw HttpException::naoEncontrado('Arquivo não encontrado no armazenamento.');
            return Response::conteudo($conteudo, $arquivo['nome_original'], $arquivo['mime'], $inline);
        }
        $caminho = self::$raiz . '/' . $arquivo['caminho'];
        if (!is_file($caminho)) {
            throw HttpException::naoEncontrado('Arquivo não encontrado no armazenamento.');
        }
        return Response::arquivo($caminho, $arquivo['nome_original'], $arquivo['mime'], $inline);
    }

    public static function remover(?int $arquivoId): void
    {
        if (!$arquivoId) {
            return;
        }
        $arquivo = Db::table('arquivos')->find($arquivoId);
        if (!$arquivo) {
            return;
        }
        Db::table('arquivos')->where('id', $arquivoId)->delete();
        self::gcs() ? Gcs::remover($arquivo['caminho']) : @unlink(self::$raiz . '/' . $arquivo['caminho']);
    }

    /** Dados públicos do arquivo para a API (sem caminho em disco). */
    public static function resumo(?int $arquivoId): ?array
    {
        if (!$arquivoId) {
            return null;
        }
        $a = Db::table('arquivos')->select('id', 'nome_original', 'mime', 'tamanho')->find($arquivoId);
        return $a ? ['nome' => $a['nome_original'], 'mime' => $a['mime'], 'tamanho' => (int) $a['tamanho']] : null;
    }

    private static function gcs(): bool
    {
        return !Env::testes() && Env::get('STORAGE_DRIVER', 'local') === 'gcs';
    }

    private static function gravar(string $relativo, string $conteudo, string $mime): void
    {
        if (self::gcs()) {
            Gcs::gravar($relativo, $conteudo, $mime);
            return;
        }
        $absoluto = self::$raiz . '/' . $relativo;
        if (!is_dir(dirname($absoluto)) && !mkdir(dirname($absoluto), 0750, true) && !is_dir(dirname($absoluto))) {
            throw new \RuntimeException('Não foi possível criar o diretório de armazenamento.');
        }
        if (file_put_contents($absoluto, $conteudo, LOCK_EX) === false) {
            throw new \RuntimeException('Não foi possível gravar o arquivo.');
        }
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
