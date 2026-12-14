<?php
declare(strict_types=1);

/** Acceso a datos de convocatorias. */

function conv_obtener(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM convocatorias WHERE id = ?');
    $st->execute([$id]);
    $c = $st->fetch();
    return $c ? conv_hidratar($c) : null;
}

function conv_todas(): array
{
    $filas = db()->query('SELECT * FROM convocatorias ORDER BY fecha_limite IS NULL, fecha_limite')->fetchAll();
    return array_map('conv_hidratar', $filas);
}

/** Decodifica JSON y calcula semáforo y cuenta atrás (se recalcula en cada carga). */
function conv_hidratar(array $c, ?DateTimeImmutable $ahora = null): array
{
    $c['id'] = (int)$c['id'];
    $c['requisitos'] = json_decode($c['requisitos'] ?: '[]', true) ?: [];
    $c['documentos'] = json_decode($c['documentos'] ?: '[]', true) ?: [];
    $c['color'] = semaforo($c['fecha_limite'], $ahora, $c['zona']);
    $c['cuenta_atras'] = cuenta_atras($c['fecha_limite'], $ahora, $c['zona']);
    $c['fecha_legible'] = fecha_legible($c['fecha_limite'], $c['zona'], false);
    $d = fecha_limite_dt($c['fecha_limite'], $c['zona']);
    $c['fecha_dia'] = $d ? $d->setTimezone(new DateTimeZone($c['zona'] ?: RADAR_TZ))->format('Y-m-d') : null;
    $c['ts_limite'] = $d ? $d->getTimestamp() : null;
    // Sugerir "Se me pasó" si venció y sigue pendiente.
    $c['sugerir_se_me_paso'] = $c['color'] === 'negro' && in_array($c['estado'], ['por_revisar', 'en_proceso'], true);
    $c['atenuada'] = in_array($c['estado'], ['enviada', 'descartada'], true);
    return $c;
}

/** Convierte una lista de textos (o items) a items de checklist. */
function items_checklist(array $lista): array
{
    $out = [];
    foreach ($lista as $it) {
        if (is_array($it)) {
            $t = trim((string)($it['texto'] ?? ''));
            if ($t !== '') {
                $out[] = ['texto' => $t, 'hecho' => !empty($it['hecho'])];
            }
        } elseif (trim((string)$it) !== '') {
            $out[] = ['texto' => trim((string)$it), 'hecho' => false];
        }
    }
    return $out;
}

/** Conserva el estado "hecho" de los items que no cambian de texto. */
function fusionar_checklist(array $viejos, array $nuevosTextos): array
{
    $hechos = [];
    foreach ($viejos as $v) {
        $hechos[$v['texto']] = !empty($v['hecho']);
    }
    return array_map(fn($t) => ['texto' => $t, 'hecho' => $hechos[$t] ?? false], $nuevosTextos);
}

const CAMPOS_CONV = ['titulo', 'organizacion', 'descripcion', 'fecha_limite', 'zona', 'requisitos', 'documentos',
    'monto', 'ambito', 'enlace_aplicacion', 'url_original', 'imagen', 'estado', 'notas'];

function conv_guardar(array $d, ?int $id = null): int
{
    $datos = [];
    foreach (CAMPOS_CONV as $k) {
        if (array_key_exists($k, $d)) {
            $datos[$k] = in_array($k, ['requisitos', 'documentos'], true)
                ? json_encode(items_checklist($d[$k]), JSON_UNESCAPED_UNICODE)
                : $d[$k];
        }
    }
    if ($id === null) {
        $datos += ['estado' => 'por_revisar', 'zona' => RADAR_TZ];
        $cols = array_keys($datos);
        $sql = 'INSERT INTO convocatorias (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        db()->prepare($sql)->execute(array_values($datos));
        return (int)db()->lastInsertId();
    }
    $anterior = conv_obtener($id);
    $sets = array_map(fn($k) => "$k = ?", array_keys($datos));
    $vals = array_values($datos);
    // Si cambia la fecha, se reinician los avisos enviados.
    if ($anterior && array_key_exists('fecha_limite', $datos) && $datos['fecha_limite'] !== $anterior['fecha_limite']) {
        $sets[] = 'aviso_amarillo = 0';
        $sets[] = 'aviso_rojo = 0';
    }
    $sets[] = "actualizado = datetime('now')";
    $vals[] = $id;
    db()->prepare('UPDATE convocatorias SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    return $id;
}

function conv_eliminar(int $id): void
{
    $c = conv_obtener($id);
    if ($c && $c['imagen'] && str_starts_with($c['imagen'], 'uploads/')) {
        $f = RADAR_PUBLIC . '/' . $c['imagen'];
        $enUso = db()->prepare('SELECT COUNT(*) FROM convocatorias WHERE imagen = ? AND id <> ?');
        $enUso->execute([$c['imagen'], $id]);
        if (is_file($f) && (int)$enUso->fetchColumn() === 0) {
            @unlink($f);
        }
    }
    db()->prepare('DELETE FROM convocatorias WHERE id = ?')->execute([$id]);
}

/** Datos para el dashboard: resumen por color y 5 más urgentes. */
function resumen(array $convs): array
{
    $cuenta = ['verde' => 0, 'amarillo' => 0, 'rojo' => 0, 'negro' => 0, 'gris' => 0];
    foreach ($convs as $c) {
        if ($c['estado'] === 'descartada') {
            continue;
        }
        $cuenta[$c['color']]++;
    }
    $abiertas = array_filter($convs, fn($c) => $c['ts_limite'] !== null && $c['ts_limite'] >= time()
        && !in_array($c['estado'], ['enviada', 'descartada', 'se_me_paso'], true));
    usort($abiertas, fn($a, $b) => $a['ts_limite'] <=> $b['ts_limite']);
    return ['cuenta' => $cuenta, 'urgentes' => array_slice(array_values($abiertas), 0, 5)];
}

/** Datos de ejemplo con fechas relativas a hoy, para ver todos los colores. */
function sembrar_ejemplos(): int
{
    $tz = new DateTimeZone(RADAR_TZ);
    $hoy = new DateTimeImmutable('now', $tz);
    $f = fn(string $mod) => $hoy->modify($mod)->format('Y-m-d\TH:i:sP');
    $ej = [
        ['Programa Acelerador Impacto Verde', 'Fundación Ejemplo', 'Programa de aceleración de 6 meses para startups con impacto medioambiental. Incluye mentoría, red de inversores y espacio de trabajo.', $f('+30 days 14:00'), 'por_revisar', '50.000 € + mentoría', 'España',
            ['Startup constituida hace menos de 5 años', 'Equipo de al menos 2 personas', 'Producto mínimo viable'], ['Pitch deck (PDF)', 'Vídeo de 2 minutos', 'Escrituras de constitución']],
        ['Beca de Investigación Joven Talento', 'Instituto de Ciencia Ejemplo', 'Beca de un año para investigadores menores de 35 años en áreas STEM. Dotación mensual y presupuesto para viajes.', $f('+12 days 23:59'), 'en_proceso', '1.800 €/mes durante 12 meses', 'Unión Europea',
            ['Menor de 35 años', 'Doctorado o máster en curso'], ['CV', 'Carta de motivación', 'Dos cartas de recomendación', 'Expediente académico']],
        ['Premio a la Innovación Social', 'Ayuntamiento Ejemplo', 'Premio anual para proyectos que mejoren la vida de los barrios mediante tecnología.', $f('+5 days 12:00'), 'por_revisar', '10.000 €', 'Local',
            ['Proyecto en funcionamiento', 'Sede en el municipio'], ['Memoria del proyecto', 'Presupuesto']],
        ['Grant de Código Abierto', 'Open Source Foundation (ejemplo)', 'Ayudas para mantenedores de proyectos de software libre con impacto en infraestructura crítica.', $f('+3 days 18:00'), 'en_proceso', 'Hasta 25.000 USD', 'Internacional',
            ['Proyecto con licencia OSI', 'Mantenedor activo'], ['Plan de trabajo', 'Hitos y presupuesto']],
        ['Convocatoria Pyme Digital', 'Agencia Ejemplo de Desarrollo', 'Subvención para la digitalización de pequeñas empresas.', $f('+20 hours'), 'en_proceso', 'Hasta el 70 % del proyecto', 'España',
            ['Pyme con menos de 50 empleados'], ['Certificado de estar al corriente con Hacienda', 'Presupuestos de proveedores']],
        ['Residencia Artística Mediterránea', 'Centro Cultural Ejemplo', 'Residencia de 2 meses para artistas digitales con alojamiento incluido.', $f('-3 days 14:00'), 'por_revisar', 'Alojamiento + 3.000 €', 'Mediterráneo',
            ['Portafolio de obra reciente'], ['Portafolio', 'Propuesta de proyecto']],
        ['Hackathon Ciudades Inteligentes', 'Red de Ciudades Ejemplo', 'Competición de 48 horas con premios para soluciones urbanas.', $f('-10 days 09:00'), 'enviada', '5.000 € al ganador', 'Europa',
            ['Equipos de 3 a 5 personas'], ['Formulario de inscripción']],
        ['Fondo Semilla Biotech', 'Capital Ejemplo', 'Inversión pre-semilla para startups biotecnológicas.', $f('+45 days 17:00'), 'descartada', '100.000 € (préstamo participativo)', 'España',
            ['Base tecnológica propia'], ['Plan de negocio']],
    ];
    $n = 0;
    foreach ($ej as [$t, $o, $d, $fecha, $estado, $monto, $ambito, $req, $docs]) {
        conv_guardar([
            'titulo' => $t, 'organizacion' => $o, 'descripcion' => $d, 'fecha_limite' => $fecha,
            'zona' => RADAR_TZ, 'estado' => $estado, 'monto' => $monto, 'ambito' => $ambito,
            'requisitos' => $req, 'documentos' => $docs, 'url_original' => 'https://example.com/convocatoria-de-ejemplo',
            'enlace_aplicacion' => 'https://example.com/aplicar', 'notas' => 'Convocatoria de ejemplo: puedes borrarla.',
        ]);
        $n++;
    }
    return $n;
}
