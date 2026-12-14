<?php
declare(strict_types=1);
/**
 * Pruebas del semáforo, la cuenta atrás, la normalización de fechas,
 * la detección heurística de fechas y los recordatorios.
 *   php tests/test_semaforo.php
 */
putenv('DB_PATH=' . sys_get_temp_dir() . '/radar_test_' . getmypid() . '.sqlite');
putenv('MAIL_DRIVER=log');
require __DIR__ . '/../src/bootstrap.php';

$fallos = 0;
$total = 0;
function comprobar(string $nombre, $obtenido, $esperado): void
{
    global $fallos, $total;
    $total++;
    if ($obtenido === $esperado) {
        echo "  ✔ $nombre\n";
    } else {
        $fallos++;
        echo "  ✘ $nombre\n      esperado: " . var_export($esperado, true) . "\n      obtenido: " . var_export($obtenido, true) . "\n";
    }
}

$tz = new DateTimeZone('Europe/Madrid');
$ahora = new DateTimeImmutable('2026-12-14 10:00:00', $tz); // lunes
$iso = fn(string $mod) => $ahora->modify($mod)->format('Y-m-d\TH:i:sP');

echo "Semáforo (ahora = 2026-12-14 10:00 Europe/Madrid)\n";
comprobar('+30 días → verde', semaforo($iso('+30 days'), $ahora), 'verde');
comprobar('+8 días → verde', semaforo($iso('+8 days'), $ahora), 'verde');
comprobar('+7 días y 1 min → verde', semaforo($iso('+7 days +1 minute'), $ahora), 'verde');
comprobar('+7 días exactos → amarillo', semaforo($iso('+7 days'), $ahora), 'amarillo');
comprobar('+5 días → amarillo', semaforo($iso('+5 days'), $ahora), 'amarillo');
comprobar('+25 horas → amarillo', semaforo($iso('+25 hours'), $ahora), 'amarillo');
comprobar('+24 horas exactas → rojo', semaforo($iso('+24 hours'), $ahora), 'rojo');
comprobar('+3 horas → rojo', semaforo($iso('+3 hours'), $ahora), 'rojo');
comprobar('+1 minuto → rojo', semaforo($iso('+1 minute'), $ahora), 'rojo');
comprobar('-1 minuto → negro', semaforo($iso('-1 minute'), $ahora), 'negro');
comprobar('-10 días → negro', semaforo($iso('-10 days'), $ahora), 'negro');
comprobar('sin fecha → gris', semaforo(null, $ahora), 'gris');
comprobar('fecha en otra zona (UTC) → rojo', semaforo('2026-12-14T20:00:00Z', $ahora), 'rojo');

echo "\nCuenta atrás\n";
comprobar('hoy 14:00', cuenta_atras('2026-12-14T14:00:00+01:00', $ahora), 'cierra hoy a las 14:00');
comprobar('hoy en 30 min', cuenta_atras('2026-12-14T10:30:00+01:00', $ahora), 'cierra hoy a las 10:30 (en 30 min)');
comprobar('mañana 23:59', cuenta_atras('2026-12-15T23:59:00+01:00', $ahora), 'cierra mañana a las 23:59');
comprobar('faltan 5 días', cuenta_atras('2026-12-19T12:00:00+01:00', $ahora), 'faltan 5 días');
comprobar('cerró hoy', cuenta_atras('2026-12-14T09:00:00+01:00', $ahora), 'cerró hoy a las 09:00');
comprobar('cerró ayer', cuenta_atras('2026-12-13T18:00:00+01:00', $ahora), 'cerró ayer a las 18:00');
comprobar('cerró hace 3 días', cuenta_atras('2026-12-11T18:00:00+01:00', $ahora), 'cerró hace 3 días');
comprobar('UTC mostrado en Madrid', cuenta_atras('2026-12-14T13:00:00Z', $ahora), 'cierra hoy a las 14:00');

echo "\nNormalización de fechas\n";
comprobar('solo fecha → 23:59 Madrid (invierno)', normalizar_fecha('2027-01-15'), '2027-01-15T23:59:00+01:00');
comprobar('solo fecha → 23:59 Madrid (verano)', normalizar_fecha('2027-07-15'), '2027-07-15T23:59:00+02:00');
comprobar('sin zona → Madrid', normalizar_fecha('2027-03-01T14:00'), '2027-03-01T14:00:00+01:00');
comprobar('con Z → convertida a Madrid', normalizar_fecha('2027-03-01T12:00:00Z'), '2027-03-01T13:00:00+01:00');
comprobar('vacía → null', normalizar_fecha(''), null);
comprobar('basura → null', normalizar_fecha('no es fecha'), null);

echo "\nDetección heurística de fechas (sin IA)\n";
$hoy = new DateTimeImmutable('2026-12-14', $tz);
comprobar('«plazo ... 15 de enero de 2027 a las 14:00 h»',
    buscar_fecha_limite("Publicado el 1 de diciembre de 2026.\nEl plazo de presentación finaliza el 15 de enero de 2027 a las 14:00 h.", $hoy),
    '2027-01-15T14:00:00+01:00');
comprobar('«Deadline: March 3, 2027»', buscar_fecha_limite('Applications open now. Deadline: March 3, 2027', $hoy), '2027-03-03T23:59:00+01:00');
comprobar('«hasta el 20/02/2027»', buscar_fecha_limite('Inscripciones hasta el 20/02/2027', $hoy), '2027-02-20T23:59:00+01:00');

echo "\nRecordatorios por email (driver log)\n";
@unlink(RADAR_DATA . '/correo.log.test');
guardar_ajuste('email_avisos', 'yo@example.com');
$idA = conv_guardar(['titulo' => 'Amarilla', 'fecha_limite' => $iso('+3 days'), 'zona' => 'Europe/Madrid', 'estado' => 'por_revisar']);
$idR = conv_guardar(['titulo' => 'Roja', 'fecha_limite' => $iso('+5 hours'), 'zona' => 'Europe/Madrid', 'estado' => 'en_proceso']);
$idV = conv_guardar(['titulo' => 'Verde', 'fecha_limite' => $iso('+20 days'), 'zona' => 'Europe/Madrid', 'estado' => 'por_revisar']);
$idE = conv_guardar(['titulo' => 'Enviada roja', 'fecha_limite' => $iso('+5 hours'), 'zona' => 'Europe/Madrid', 'estado' => 'enviada']);
$r1 = ejecutar_recordatorios($ahora);
comprobar('1ª pasada: 2 avisos (amarilla + roja)', $r1['enviados'], 2);
$r2 = ejecutar_recordatorios($ahora);
comprobar('2ª pasada: 0 avisos (no se repiten)', $r2['enviados'], 0);
$r3 = ejecutar_recordatorios($ahora->modify('+2 days 12 hours'));
comprobar('la amarilla pasa a roja: 1 aviso nuevo', $r3['enviados'], 1);
conv_guardar(['fecha_limite' => $iso('+4 days')], $idR);
$r4 = ejecutar_recordatorios($ahora);
comprobar('cambiar la fecha reinicia avisos: 1 aviso', $r4['enviados'], 1);

echo "\nHidratación / sugerencias\n";
$idP = conv_guardar(['titulo' => 'Pasada', 'fecha_limite' => $iso('-2 days'), 'zona' => 'Europe/Madrid', 'estado' => 'en_proceso']);
$cP = conv_hidratar(db()->query("SELECT * FROM convocatorias WHERE id = $idP")->fetch(), $ahora);
comprobar('vencida en proceso → sugerir «Se me pasó»', $cP['sugerir_se_me_paso'], true);
$cE = conv_hidratar(db()->query("SELECT * FROM convocatorias WHERE id = $idE")->fetch(), $ahora);
comprobar('enviada → atenuada', $cE['atenuada'], true);
comprobar('enviada conserva color de fecha (rojo)', $cE['color'], 'rojo');

@unlink((string)getenv('DB_PATH'));
echo "\n" . ($total - $fallos) . "/$total pruebas correctas\n";
exit($fallos ? 1 : 0);
