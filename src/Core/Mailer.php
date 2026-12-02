<?php

declare(strict_types=1);

namespace Sam\Core;

/**
 * Envio de e-mail. Drivers:
 * - log: grava em storage/logs/mail.log (desenvolvimento)
 * - array: guarda em memória (testes)
 * - smtp: PHPMailer com as credenciais do .env (nunca no código)
 *
 * Não envie direto de um controller: use Fila::email() para não travar a requisição.
 */
final class Mailer
{
    /** E-mails capturados pelo driver "array". */
    public static array $enviados = [];

    public static function enviar(string $para, string $assunto, string $texto): void
    {
        $driver = Env::get('MAIL_DRIVER', 'log');
        if (Env::testes()) {
            $driver = 'array';
        }

        match ($driver) {
            'array' => self::$enviados[] = compact('para', 'assunto', 'texto'),
            'log' => self::log($para, $assunto, $texto),
            'smtp' => self::smtp($para, $assunto, $texto),
            default => throw new \RuntimeException("MAIL_DRIVER desconhecido: {$driver}"),
        };
    }

    private static function log(string $para, string $assunto, string $texto): void
    {
        $dir = Log::$diretorio;
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        file_put_contents(
            $dir . '/mail.log',
            sprintf("[%s] Para: %s\nAssunto: %s\n\n%s\n%s\n", date('c'), $para, $assunto, $texto, str_repeat('-', 60)),
            FILE_APPEND | LOCK_EX
        );
    }

    private static function smtp(string $para, string $assunto, string $texto): void
    {
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new \RuntimeException('PHPMailer não instalado. Rode: composer install');
        }
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = Env::exigir('MAIL_HOST');
        $mail->Port = (int) Env::get('MAIL_PORT', 587);
        $mail->SMTPAuth = true;
        $mail->Username = Env::exigir('MAIL_USERNAME');
        $mail->Password = Env::exigir('MAIL_PASSWORD');
        $mail->SMTPSecure = (string) Env::get('MAIL_ENCRYPTION', 'tls');
        $mail->CharSet = 'UTF-8';
        // O remetente é sempre o da plataforma. Nunca use o e-mail do usuário como From (SPF/DMARC).
        $mail->setFrom(Env::exigir('MAIL_FROM_ADDRESS'), (string) Env::get('MAIL_FROM_NAME', 'SAM'));
        $mail->addAddress($para);
        $mail->Subject = $assunto;
        $mail->Body = $texto;
        $mail->send();
    }
}
