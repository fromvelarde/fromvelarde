<?php
declare(strict_types=1);

/**
 * Semáforo por fecha límite.
 *   verde    : faltan más de 7 días
 *   amarillo : faltan 7 días o menos (y más de 1)
 *   rojo     : falta 1 día (24 h) o menos
 *   negro    : la fecha ya pasó
 *   gris     : sin fecha límite
 */

function fecha_limite_dt(?string $iso, string $zona = 'Europe/Madrid'): ?DateTimeImmutable
{
    if (!$iso) {
        return null;
    }
    try {
        $tz = new DateTimeZone($zona ?: RADAR_TZ);
        return new DateTimeImmutable($iso, $tz);
    } catch (Throwable) {
        return null;
    }
}

function semaforo(?string $iso, ?DateTimeImmutable $ahora = null, string $zona = 'Europe/Madrid'): string
{
    $limite = fecha_limite_dt($iso, $zona);
    if (!$limite) {
        return 'gris';
    }
    $ahora ??= new DateTimeImmutable('now');
    $seg = $limite->getTimestamp() - $ahora->getTimestamp();
    if ($seg < 0) {
        return 'negro';
    }
    if ($seg <= 86400) {
        return 'rojo';
    }
    if ($seg <= 7 * 86400) {
        return 'amarillo';
    }
    return 'verde';
}

function nombre_color(string $c): string
{
    return [
        'verde' => 'Verde', 'amarillo' => 'Amarillo', 'rojo' => 'Rojo',
        'negro' => 'Cerrada', 'gris' => 'Sin fecha',
    ][$c] ?? $c;
}

/**
 * Texto de cuenta atrás en español, calculado en la zona de la convocatoria:
 * "cierra hoy a las 14:00", "cierra mañana a las 23:59", "faltan 5 días",
 * "cerró ayer", "cerró hace 3 días".
 */
function cuenta_atras(?string $iso, ?DateTimeImmutable $ahora = null, string $zona = 'Europe/Madrid'): string
{
    $limite = fecha_limite_dt($iso, $zona);
    if (!$limite) {
        return 'sin fecha límite';
    }
    $tz = new DateTimeZone($zona ?: RADAR_TZ);
    $limite = $limite->setTimezone($tz);
    $ahora = ($ahora ?? new DateTimeImmutable('now'))->setTimezone($tz);

    $hora = $limite->format('H:i');
    // Diferencia en días de calendario (en la zona de la convocatoria).
    $dLim = new DateTimeImmutable($limite->format('Y-m-d'), $tz);
    $dHoy = new DateTimeImmutable($ahora->format('Y-m-d'), $tz);
    $dias = (int)$dHoy->diff($dLim)->format('%r%a');
    $seg = $limite->getTimestamp() - $ahora->getTimestamp();

    if ($seg < 0) {
        if ($dias === 0) {
            return "cerró hoy a las $hora";
        }
        if ($dias === -1) {
            return "cerró ayer a las $hora";
        }
        return 'cerró hace ' . abs($dias) . ' días';
    }
    if ($dias === 0) {
        $min = intdiv($seg, 60);
        if ($min < 60) {
            return "cierra hoy a las $hora (en $min min)";
        }
        return "cierra hoy a las $hora";
    }
    if ($dias === 1) {
        return "cierra mañana a las $hora";
    }
    return "faltan $dias días";
}

/** Formato legible: "lun 15 dic 2026, 14:00 (Europe/Madrid)". */
function fecha_legible(?string $iso, string $zona = 'Europe/Madrid', bool $conZona = true): string
{
    $d = fecha_limite_dt($iso, $zona);
    if (!$d) {
        return 'Sin fecha';
    }
    $d = $d->setTimezone(new DateTimeZone($zona ?: RADAR_TZ));
    $dias = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
    $meses = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $s = $dias[(int)$d->format('w')] . ' ' . $d->format('j') . ' ' . $meses[(int)$d->format('n')] . ' ' . $d->format('Y') . ', ' . $d->format('H:i');
    return $conZona ? "$s ($zona)" : $s;
}

/**
 * Normaliza una fecha de la IA/formulario a ISO 8601 con desplazamiento.
 * - Solo fecha -> 23:59 de ese día.
 * - Sin zona -> se interpreta en $zona (por defecto Europe/Madrid).
 */
function normalizar_fecha(?string $valor, string $zona = 'Europe/Madrid'): ?string
{
    $valor = trim((string)$valor);
    if ($valor === '') {
        return null;
    }
    try {
        $tz = new DateTimeZone($zona ?: RADAR_TZ);
    } catch (Throwable) {
        $tz = new DateTimeZone('Europe/Madrid');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
        $valor .= 'T23:59:00';
    }
    try {
        $d = new DateTimeImmutable($valor, $tz);
    } catch (Throwable) {
        return null;
    }
    // Si traía su propia zona/desplazamiento la respetamos, pero lo mostramos en $tz.
    return $d->setTimezone($tz)->format('Y-m-d\TH:i:sP');
}
