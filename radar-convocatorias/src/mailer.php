<?php
declare(strict_types=1);

/**
 * Envío de correo:
 *   MAIL_DRIVER=smtp  -> cliente SMTP propio (SSL o STARTTLS, AUTH LOGIN)
 *   MAIL_DRIVER=mail  -> función mail() de PHP (sendmail del hosting)
 *   MAIL_DRIVER=log   -> escribe en data/correo.log (pruebas)
 */

function enviar_correo(string $para, string $asunto, string $texto, string $html = ''): void
{
    $driver = env('MAIL_DRIVER', 'mail');
    $de = env('MAIL_FROM', 'radar@' . (gethostname() ?: 'localhost'));
    $nombreDe = env('MAIL_FROM_NAME', 'Radar de Convocatorias');
    $mensaje = construir_mime($de, $nombreDe, $para, $asunto, $texto, $html);

    if ($driver === 'log') {
        file_put_contents(RADAR_DATA . '/correo.log', "==== " . date('c') . " ====\n" . $mensaje['cabeceras'] . "\r\n\r\n" . $mensaje['cuerpo'] . "\n\n", FILE_APPEND);
        return;
    }
    if ($driver === 'smtp') {
        smtp_enviar($de, $para, $mensaje['cabeceras'] . "\r\n\r\n" . $mensaje['cuerpo']);
        return;
    }
    // mail(): To y Subject van aparte.
    $cab = preg_replace('/^(To|Subject):.*\r\n/mi', '', $mensaje['cabeceras']);
    if (!mail($para, mb_encode_mimeheader($asunto, 'UTF-8'), $mensaje['cuerpo'], $cab)) {
        throw new RuntimeException('mail() no pudo enviar el correo.');
    }
}

function construir_mime(string $de, string $nombreDe, string $para, string $asunto, string $texto, string $html): array
{
    $limite = 'radar_' . bin2hex(random_bytes(8));
    $dominio = substr(strrchr($de, '@') ?: '@localhost', 1);
    $cab = [
        'From: ' . mb_encode_mimeheader($nombreDe, 'UTF-8') . " <$de>",
        "To: <$para>",
        'Subject: ' . mb_encode_mimeheader($asunto, 'UTF-8'),
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . "@$dominio>",
        'MIME-Version: 1.0',
    ];
    if ($html === '') {
        $cab[] = 'Content-Type: text/plain; charset=UTF-8';
        $cab[] = 'Content-Transfer-Encoding: base64';
        $cuerpo = chunk_split(base64_encode($texto));
    } else {
        $cab[] = "Content-Type: multipart/alternative; boundary=\"$limite\"";
        $cuerpo = "--$limite\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($texto))
            . "--$limite\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html))
            . "--$limite--\r\n";
    }
    return ['cabeceras' => implode("\r\n", $cab), 'cuerpo' => $cuerpo];
}

function smtp_enviar(string $de, string $para, string $datos): void
{
    $host = env('SMTP_HOST', 'localhost');
    $puerto = (int)env('SMTP_PORT', '587');
    $seg = strtolower(env('SMTP_SECURE', $puerto === 465 ? 'ssl' : 'tls')); // ssl | tls | none
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $dest = ($seg === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$puerto";
    $fp = @stream_socket_client($dest, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException("No se pudo conectar al SMTP $host:$puerto ($errstr)");
    }
    stream_set_timeout($fp, 20);
    $leer = function () use ($fp): string {
        $r = '';
        while (($l = fgets($fp, 1024)) !== false) {
            $r .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') {
                break;
            }
        }
        return $r;
    };
    $cmd = function (?string $c, array $ok) use ($fp, $leer): string {
        if ($c !== null) {
            fwrite($fp, $c . "\r\n");
        }
        $r = $leer();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) {
            throw new RuntimeException('SMTP: respuesta inesperada a "' . (str_starts_with((string)$c, 'AUTH') ? 'AUTH' : $c) . '": ' . trim($r));
        }
        return $r;
    };
    $yo = gethostname() ?: 'localhost';
    $cmd(null, [220]);
    $cmd("EHLO $yo", [250]);
    if ($seg === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            throw new RuntimeException('SMTP: no se pudo iniciar TLS.');
        }
        $cmd("EHLO $yo", [250]);
    }
    $usuario = env('SMTP_USER', '');
    if ($usuario !== '') {
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($usuario), [334]);
        $cmd(base64_encode((string)env('SMTP_PASS', '')), [235]);
    }
    $cmd("MAIL FROM:<$de>", [250]);
    $cmd("RCPT TO:<$para>", [250, 251]);
    $cmd('DATA', [354]);
    // Escapado de puntos al inicio de línea.
    $datos = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $datos));
    $cmd($datos . "\r\n.", [250]);
    $cmd('QUIT', [221]);
    fclose($fp);
}
