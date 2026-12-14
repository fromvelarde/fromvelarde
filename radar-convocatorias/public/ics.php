<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

/** Feed iCalendar para suscribirse desde Google Calendar (protegido por token secreto). */

$token = (string)($_GET['token'] ?? '');
$valido = ajuste('ics_token');
if (!$valido || !hash_equals($valido, $token)) {
    http_response_code(403);
    exit('Token no válido');
}

function ics_escapar(string $s): string
{
    return str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n"], $s);
}

/** Pliega líneas a 75 octetos (RFC 5545) sin cortar caracteres UTF-8. */
function ics_linea(string $l): string
{
    $out = '';
    while (strlen($l) > 75) {
        $corte = 75;
        while ($corte > 0 && (ord($l[$corte]) & 0xC0) === 0x80) {
            $corte--;
        }
        $out .= substr($l, 0, $corte) . "\r\n ";
        $l = substr($l, $corte);
    }
    return $out . $l . "\r\n";
}

$base = url_base();
$host = parse_url($base, PHP_URL_HOST) ?: 'radar';
$ahora = gmdate('Ymd\THis\Z');
$lineas = [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Radar de Convocatorias//ES', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
    'X-WR-CALNAME:Radar de Convocatorias', 'X-WR-TIMEZONE:' . RADAR_TZ, 'REFRESH-INTERVAL;VALUE=DURATION:PT4H',
];
foreach (conv_todas() as $c) {
    if (!$c['fecha_limite'] || $c['estado'] === 'descartada') {
        continue;
    }
    $ini = fecha_limite_dt($c['fecha_limite'], $c['zona'])->setTimezone(new DateTimeZone('UTC'));
    $estado = estados()[$c['estado']];
    $desc = $c['descripcion'] . "\n\nEstado: " . $estado[0]
        . ($c['monto'] ? "\nMonto: " . $c['monto'] : '')
        . ($c['enlace_aplicacion'] ? "\nAplicar: " . $c['enlace_aplicacion'] : '')
        . "\nRadar: $base/convocatoria.php?id=" . $c['id'];
    $pref = in_array($c['estado'], ['enviada'], true) ? '✅ ' : '⏰ ';
    array_push($lineas,
        'BEGIN:VEVENT',
        'UID:convocatoria-' . $c['id'] . '@' . $host,
        'DTSTAMP:' . $ahora,
        'DTSTART:' . $ini->modify('-30 minutes')->format('Ymd\THis\Z'),
        'DTEND:' . $ini->format('Ymd\THis\Z'),
        'SUMMARY:' . ics_escapar($pref . 'Cierra: ' . $c['titulo']),
        'DESCRIPTION:' . ics_escapar($desc),
        'URL:' . ics_escapar($c['enlace_aplicacion'] ?: $c['url_original'] ?: "$base/convocatoria.php?id={$c['id']}"),
        'CATEGORIES:' . ics_escapar($estado[0]),
        'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . ics_escapar('Cierra mañana: ' . $c['titulo']), 'TRIGGER:-P1D', 'END:VALARM',
        'END:VEVENT'
    );
}
$lineas[] = 'END:VCALENDAR';

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="radar-convocatorias.ics"');
header('Cache-Control: no-cache');
echo implode('', array_map('ics_linea', $lineas));
