<?php
declare(strict_types=1);
/**
 * Prueba la extracción con URLs reales (descarga + imagen + PDF + IA o heurística).
 *   php tests/test_extraccion.php https://url-1 https://url-2 ...
 * Con ANTHROPIC_API_KEY en .env usa Claude; sin ella, la extracción básica.
 */
putenv('DB_PATH=' . sys_get_temp_dir() . '/radar_test_extr.sqlite');
require __DIR__ . '/../src/bootstrap.php';

$urls = array_slice($argv, 1);
if (!$urls) {
    exit("Uso: php tests/test_extraccion.php URL [URL...]\n");
}
$fallos = 0;
foreach ($urls as $url) {
    echo str_repeat('=', 70) . "\n$url\n";
    $t = microtime(true);
    $r = procesar_convocatoria($url);
    printf("ok=%s · origen=%s · %.1fs\n", $r['ok'] ? 'sí' : 'no', $r['origen'], microtime(true) - $t);
    foreach ($r['avisos'] as $a) {
        echo "  aviso: $a\n";
    }
    $c = $r['campos'];
    foreach (['titulo', 'organizacion', 'descripcion_corta', 'fecha_limite', 'monto_o_beneficio', 'pais_o_ambito', 'enlace_aplicacion', 'imagen', 'url_pdf'] as $k) {
        $v = is_array($c[$k] ?? null) ? implode(' | ', $c[$k]) : (string)($c[$k] ?? '');
        echo str_pad("  $k:", 22) . mb_strimwidth($v, 0, 140, '…') . "\n";
    }
    echo '  requisitos: ' . count($c['requisitos']) . ' · documentos: ' . count($c['documentos_necesarios']) . "\n";
    if ($c['fecha_limite']) {
        echo '  semáforo: ' . semaforo($c['fecha_limite']) . ' · ' . cuenta_atras($c['fecha_limite']) . "\n";
    }
    if ($c['imagen'] && !is_file(RADAR_PUBLIC . '/' . $c['imagen'])) {
        echo "  ✘ la imagen no se guardó\n";
        $fallos++;
    }
    if (!$r['ok'] || $c['titulo'] === '') {
        $fallos++;
    }
}
@unlink((string)getenv('DB_PATH'));
exit($fallos ? 1 : 0);
