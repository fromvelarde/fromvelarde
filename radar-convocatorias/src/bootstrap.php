<?php
declare(strict_types=1);

/**
 * Arranque común: configuración (.env), zona horaria, errores, autoload de src/.
 */

define('RADAR_ROOT', dirname(__DIR__));
define('RADAR_PUBLIC', RADAR_ROOT . '/public');
define('RADAR_UPLOADS', RADAR_PUBLIC . '/uploads');
define('RADAR_DATA', RADAR_ROOT . '/data');

/** Carga un archivo .env sencillo (CLAVE=valor, # comentarios, comillas opcionales). */
function radar_cargar_env(string $ruta): void
{
    if (!is_file($ruta)) {
        return;
    }
    foreach (file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linea) {
        $linea = trim($linea);
        if ($linea === '' || $linea[0] === '#' || !str_contains($linea, '=')) {
            continue;
        }
        [$k, $v] = array_map('trim', explode('=', $linea, 2));
        if ($v !== '' && ($v[0] === '"' || $v[0] === "'") && str_ends_with($v, $v[0])) {
            $v = substr($v, 1, -1);
        }
        // Las variables de entorno reales (Docker, panel del hosting) tienen prioridad.
        if (getenv($k) === false) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
        }
    }
}

function env(string $clave, ?string $defecto = null): ?string
{
    $v = getenv($clave);
    return ($v === false || $v === '') ? $defecto : $v;
}

radar_cargar_env(RADAR_ROOT . '/.env');

define('RADAR_TZ', env('APP_TIMEZONE', 'Europe/Madrid'));
date_default_timezone_set(RADAR_TZ);

if (env('APP_DEBUG') === '1') {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}

if (!is_dir(RADAR_DATA)) {
    @mkdir(RADAR_DATA, 0775, true);
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/semaforo.php';
require_once __DIR__ . '/convocatorias.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/extractor.php';
require_once __DIR__ . '/anthropic.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/recordatorios.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/formulario.php';
