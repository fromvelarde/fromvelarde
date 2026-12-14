<?php
declare(strict_types=1);
/**
 * Recordatorios por email. Prográmalo cada hora:
 *   0 * * * * /usr/bin/php /ruta/radar-convocatorias/cron/recordatorios.php >/dev/null 2>&1
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Solo desde la línea de comandos.\n");
}
require __DIR__ . '/../src/bootstrap.php';

$r = ejecutar_recordatorios(null, true);
echo date('c') . " · avisos enviados: {$r['enviados']}" . ($r['errores'] ? ' · errores: ' . count($r['errores']) : '') . "\n";
exit($r['errores'] ? 1 : 0);
