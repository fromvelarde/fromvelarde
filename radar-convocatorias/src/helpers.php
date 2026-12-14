<?php
declare(strict_types=1);

/** Escapa para HTML. */
function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Estados de gestión: clave => [etiqueta, icono]. */
function estados(): array
{
    return [
        'por_revisar' => ['Por revisar', '🔎'],
        'en_proceso'  => ['En proceso', '✍️'],
        'enviada'     => ['Enviada', '✅'],
        'se_me_paso'  => ['Se me pasó', '⌛'],
        'descartada'  => ['Descartada', '🚫'],
    ];
}

function estado_valido(string $e): bool
{
    return array_key_exists($e, estados());
}

/** URL absoluta del directorio público (para bookmarklet, ICS, emails). */
function url_base(): string
{
    $conf = env('APP_URL');
    if ($conf) {
        return rtrim($conf, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

function es_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function redirigir(string $a): never
{
    header('Location: ' . $a);
    exit;
}

function json_respuesta(array $datos, int $codigo = 200): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Cabeceras de seguridad para todas las páginas HTML. */
function cabeceras_seguridad(): void
{
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
}

/** Lista de líneas de texto -> array limpio. */
function lineas(string $texto): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $texto) as $l) {
        $l = trim(preg_replace('/^\s*([-*•·]|\d+[.)])\s+/u', '', $l));
        if ($l !== '') {
            $out[] = $l;
        }
    }
    return $out;
}

/** Ajustes clave/valor guardados en la BD. */
function ajuste(string $clave, ?string $defecto = null): ?string
{
    $st = db()->prepare('SELECT valor FROM ajustes WHERE clave = ?');
    $st->execute([$clave]);
    $v = $st->fetchColumn();
    return $v === false ? $defecto : (string)$v;
}

function guardar_ajuste(string $clave, string $valor): void
{
    db()->prepare('INSERT INTO ajustes (clave, valor) VALUES (?, ?) ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor')
        ->execute([$clave, $valor]);
}

/** Version de assets para invalidar caché del navegador. */
function asset(string $ruta): string
{
    $f = RADAR_PUBLIC . '/' . $ruta;
    return $ruta . (is_file($f) ? '?v=' . filemtime($f) : '');
}
