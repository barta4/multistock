<?php
/**
 * Envío de emails del WMS.
 *
 * Prioriza SMTP (con STARTTLS/SSL y AUTH opcional) y cae a mail() si no hay
 * SMTP configurado. Configuración por .env:
 *
 *   SMTP_HOST=mailpit      # vacío => usa mail()
 *   SMTP_PORT=1025
 *   SMTP_SECURE=none       # none | tls (STARTTLS) | ssl
 *   SMTP_USER=
 *   SMTP_PASS=
 *   SMTP_TIMEOUT=10
 *   MAIL_FROM=noreply@wms.local
 *   MAIL_FROM_NAME=WMS
 */

if (!function_exists('env')) {
    require_once __DIR__ . '/../config/env.php';
}

/**
 * Envía un email HTML. Devuelve true si el servidor de correo lo aceptó.
 * En caso de fallo, $error recibe el detalle técnico (para el log, no para el usuario).
 */
function msm_enviar_email(string $to, string $subject, string $html, ?string &$error = null): bool
{
    $error = null;
    $to = trim(str_replace(["\r", "\n"], '', $to));
    $subject = trim(str_replace(["\r", "\n"], '', $subject));

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $error = "Destinatario inválido: {$to}";
        return false;
    }

    $host = trim((string) env('SMTP_HOST', ''));
    if ($host !== '') {
        return msm_smtp_send($host, $to, $subject, $html, $error);
    }

    // Fallback: función mail() (requiere MTA local)
    $from = msm_mail_from();
    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: " . msm_encode_header((string) env('MAIL_FROM_NAME', 'WMS')) . " <{$from}>\r\n";
    $headers .= "Date: " . date('r') . "\r\n";

    $ok = @mail($to, msm_encode_header($subject), $html, $headers);
    if (!$ok) {
        $error = 'mail() no pudo enviar: no hay MTA configurado en el servidor';
    }
    return (bool) $ok;
}

function msm_mail_from(): string
{
    $from = trim((string) env('MAIL_FROM', ''));
    if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return $from;
    }
    $host = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
    return 'noreply@' . ($host ?: 'localhost');
}

/** Codifica un header UTF-8 (RFC 2047). */
function msm_encode_header(string $value): string
{
    if (preg_match('/[\x80-\xFF]/', $value)) {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
    return $value;
}

/**
 * Cliente SMTP mínimo (sin dependencias): EHLO, STARTTLS/SSL, AUTH LOGIN,
 * MAIL FROM, RCPT TO y DATA.
 */
function msm_smtp_send(string $host, string $to, string $subject, string $body, ?string &$error = null): bool
{
    $port = (int) env('SMTP_PORT', 25);
    $secure = strtolower(trim((string) env('SMTP_SECURE', 'none')));
    $user = (string) env('SMTP_USER', '');
    $pass = (string) env('SMTP_PASS', '');
    $timeout = max(3, (int) env('SMTP_TIMEOUT', 10));
    $from = msm_mail_from();

    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        $error = "SMTP: no se pudo conectar a {$remote}: {$errstr} ({$errno})";
        return false;
    }
    stream_set_timeout($fp, $timeout);

    try {
        if (msm_smtp_cmd($fp, null, '220', $error) === false) return false;

        $ehloHost = gethostname() ?: 'localhost';
        if (msm_smtp_cmd($fp, "EHLO {$ehloHost}", '250', $error) === false) return false;

        if ($secure === 'tls') {
            if (msm_smtp_cmd($fp, 'STARTTLS', '220', $error) === false) return false;
            $ok = stream_socket_enable_crypto($fp, true,
                STREAM_CRYPTO_METHOD_TLS_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($ok !== true) {
                $error = 'SMTP: no se pudo iniciar TLS';
                return false;
            }
            if (msm_smtp_cmd($fp, "EHLO {$ehloHost}", '250', $error) === false) return false;
        }

        if ($user !== '') {
            if (msm_smtp_cmd($fp, 'AUTH LOGIN', '334', $error) === false) return false;
            if (msm_smtp_cmd($fp, base64_encode($user), '334', $error) === false) return false;
            if (msm_smtp_cmd($fp, base64_encode($pass), '235', $error) === false) return false;
        }

        if (msm_smtp_cmd($fp, "MAIL FROM:<{$from}>", '250', $error) === false) return false;
        if (msm_smtp_cmd($fp, "RCPT TO:<{$to}>", '250', $error) === false) return false;
        if (msm_smtp_cmd($fp, 'DATA', '354', $error) === false) return false;

        $headers = "From: " . msm_encode_header((string) env('MAIL_FROM_NAME', 'WMS')) . " <{$from}>\r\n";
        $headers .= "To: <{$to}>\r\n";
        $headers .= "Subject: " . msm_encode_header($subject) . "\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "Date: " . date('r') . "\r\n";
        $headers .= "Message-ID: <" . bin2hex(random_bytes(8)) . "@" . (gethostname() ?: 'localhost') . ">\r\n";

        $data = $headers . "\r\n" . preg_replace('/^\./m', '..', $body) . "\r\n.";
        if (msm_smtp_cmd($fp, $data, '250', $error) === false) return false;

        msm_smtp_cmd($fp, 'QUIT', '221', $error);
        return true;
    } finally {
        @fclose($fp);
    }
}

/**
 * Envía un comando (o null para leer el saludo) y valida el código SMTP.
 */
function msm_smtp_cmd($fp, ?string $cmd, string $expect, ?string &$error)
{
    if ($cmd !== null) {
        @fwrite($fp, $cmd . "\r\n");
    }
    $response = '';
    $lines = 0;
    while (($line = fgets($fp, 1024)) !== false) {
        $response .= $line;
        $lines++;
        if (strlen($line) < 4 || $line[3] === ' ') break;
        if ($lines > 100) break;
    }
    if ($response === '') {
        $error = 'SMTP: sin respuesta del servidor';
        return false;
    }
    $code = substr($response, 0, 3);
    if ($code !== $expect) {
        $error = 'SMTP ' . trim($response);
        return false;
    }
    return true;
}
