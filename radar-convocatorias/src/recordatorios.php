<?php
declare(strict_types=1);

/**
 * Recordatorios por email cuando una convocatoria pasa a amarillo o a rojo.
 * Cada aviso se envía una sola vez por convocatoria (se reinicia si cambias la fecha).
 * Se ignoran las convocatorias Enviadas, Descartadas o marcadas "Se me pasó".
 */
function ejecutar_recordatorios(?DateTimeImmutable $ahora = null, bool $verbose = false): array
{
    $destino = ajuste('email_avisos', env('MAIL_TO', ''));
    $avisarAmarillo = ajuste('aviso_amarillo', '1') === '1';
    $avisarRojo = ajuste('aviso_rojo', '1') === '1';
    $res = ['enviados' => 0, 'errores' => []];
    guardar_ajuste('ultima_revision_avisos', (string)time());

    if (!$destino || (!$avisarAmarillo && !$avisarRojo)) {
        if ($verbose) {
            echo "Avisos desactivados o sin email de destino (configúralo en Ajustes).\n";
        }
        return $res;
    }
    $filas = db()->query("SELECT * FROM convocatorias WHERE estado IN ('por_revisar','en_proceso') AND fecha_limite IS NOT NULL")->fetchAll();
    foreach ($filas as $fila) {
        $c = conv_hidratar($fila, $ahora);
        $tipo = null;
        if ($c['color'] === 'rojo' && !$fila['aviso_rojo'] && $avisarRojo) {
            $tipo = 'rojo';
        } elseif (in_array($c['color'], ['amarillo', 'rojo'], true) && !$fila['aviso_amarillo'] && $avisarAmarillo && $c['color'] !== 'rojo') {
            $tipo = 'amarillo';
        }
        if (!$tipo) {
            continue;
        }
        $emoji = $tipo === 'rojo' ? '🔴' : '🟡';
        $asunto = "$emoji {$c['titulo']}: {$c['cuenta_atras']}";
        $enlace = rtrim(env('APP_URL', ''), '/');
        $detalle = $enlace ? "$enlace/convocatoria.php?id={$c['id']}" : '';
        $texto = "Convocatoria: {$c['titulo']}\n"
            . ($c['organizacion'] ? "Organización: {$c['organizacion']}\n" : '')
            . 'Fecha límite: ' . fecha_legible($c['fecha_limite'], $c['zona']) . "\n"
            . "Estado: " . estados()[$c['estado']][0] . "\n"
            . "Cuenta atrás: {$c['cuenta_atras']}\n\n"
            . ($detalle ? "Ver en el Radar: $detalle\n" : '')
            . ($c['enlace_aplicacion'] ? "Aplicar: {$c['enlace_aplicacion']}\n" : '');
        $html = '<div style="font-family:system-ui,sans-serif;max-width:560px">'
            . '<p style="font-size:14px;color:#666">Radar de Convocatorias</p>'
            . '<h2 style="margin:0 0 8px">' . $emoji . ' ' . h($c['titulo']) . '</h2>'
            . '<p style="font-size:18px;margin:0 0 12px"><b>' . h($c['cuenta_atras']) . '</b></p>'
            . '<p>' . h(fecha_legible($c['fecha_limite'], $c['zona'])) . '<br>' . h($c['organizacion']) . '</p>'
            . ($detalle ? '<p><a href="' . h($detalle) . '">Abrir en el Radar</a></p>' : '')
            . ($c['enlace_aplicacion'] ? '<p><a href="' . h($c['enlace_aplicacion']) . '">Ir a la solicitud</a></p>' : '')
            . '</div>';
        try {
            enviar_correo($destino, $asunto, $texto, $html);
            $campo = $tipo === 'rojo' ? 'aviso_rojo = 1, aviso_amarillo = 1' : 'aviso_amarillo = 1';
            db()->prepare("UPDATE convocatorias SET $campo WHERE id = ?")->execute([$c['id']]);
            $res['enviados']++;
            if ($verbose) {
                echo "Aviso $tipo enviado: {$c['titulo']}\n";
            }
        } catch (Throwable $e) {
            $res['errores'][] = $c['titulo'] . ': ' . $e->getMessage();
            if ($verbose) {
                echo "ERROR con {$c['titulo']}: {$e->getMessage()}\n";
            }
        }
    }
    return $res;
}

/** "Pseudo-cron": si no hay cron, revisa avisos al visitar el dashboard (máx. 1 vez/hora). */
function recordatorios_en_visita(): void
{
    if (env('AVISOS_EN_VISITA', '1') !== '1') {
        return;
    }
    $ultima = (int)ajuste('ultima_revision_avisos', '0');
    if (time() - $ultima < 3600) {
        return;
    }
    try {
        ejecutar_recordatorios();
    } catch (Throwable) {
        // no bloquear la página por un fallo de correo
    }
}
