<?php
declare(strict_types=1);

/** Sesión segura, login, CSRF y límite de intentos. */

const MAX_INTENTOS = 5;
const VENTANA_INTENTOS = 900; // 15 min
const INACTIVIDAD_MAX = 60 * 60 * 24 * 14; // 14 días

function iniciar_sesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $dirSes = RADAR_DATA . '/sesiones';
    if (!is_dir($dirSes)) {
        @mkdir($dirSes, 0700, true);
    }
    if (is_dir($dirSes) && is_writable($dirSes)) {
        session_save_path($dirSes);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)INACTIVIDAD_MAX);
    session_name('radar_sid');
    session_set_cookie_params([
        'lifetime' => INACTIVIDAD_MAX,
        'path' => '/',
        'secure' => es_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    if (isset($_SESSION['ultimo']) && time() - $_SESSION['ultimo'] > INACTIVIDAD_MAX) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['ultimo'] = time();
}

function usuario_actual(): ?array
{
    iniciar_sesion();
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $st = db()->prepare('SELECT id, usuario FROM usuarios WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    return $st->fetch() ?: null;
}

function hay_usuarios(): bool
{
    return (int)db()->query('SELECT COUNT(*) FROM usuarios')->fetchColumn() > 0;
}

/** Exige login; en páginas redirige, en API responde 401. */
function requerir_login(bool $api = false): array
{
    $u = usuario_actual();
    if ($u) {
        return $u;
    }
    if ($api) {
        json_respuesta(['error' => 'No has iniciado sesión'], 401);
    }
    $volver = $_SERVER['REQUEST_URI'] ?? '';
    redirigir('login.php' . ($volver ? '?volver=' . urlencode($volver) : ''));
}

function crear_usuario(string $usuario, string $clave): void
{
    db()->prepare('INSERT INTO usuarios (usuario, hash) VALUES (?, ?)')
        ->execute([$usuario, password_hash($clave, PASSWORD_DEFAULT)]);
}

function ip_cliente(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'cli';
}

function demasiados_intentos(): bool
{
    db()->prepare('DELETE FROM intentos_login WHERE ts < ?')->execute([time() - VENTANA_INTENTOS]);
    $st = db()->prepare('SELECT COUNT(*) FROM intentos_login WHERE ip = ?');
    $st->execute([ip_cliente()]);
    return (int)$st->fetchColumn() >= MAX_INTENTOS;
}

function intentar_login(string $usuario, string $clave): bool
{
    $st = db()->prepare('SELECT id, hash FROM usuarios WHERE usuario = ?');
    $st->execute([$usuario]);
    $u = $st->fetch();
    // Verificamos siempre un hash para no revelar si el usuario existe por tiempo de respuesta.
    $hash = $u['hash'] ?? password_hash('usuario-inexistente', PASSWORD_DEFAULT);
    if (!password_verify($clave, $hash) || !$u) {
        db()->prepare('INSERT INTO intentos_login (ip, ts) VALUES (?, ?)')->execute([ip_cliente(), time()]);
        return false;
    }
    if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE usuarios SET hash = ? WHERE id = ?')->execute([password_hash($clave, PASSWORD_DEFAULT), $u['id']]);
    }
    db()->prepare('DELETE FROM intentos_login WHERE ip = ?')->execute([ip_cliente()]);
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return true;
}

function cerrar_sesion(): void
{
    iniciar_sesion();
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    session_destroy();
}

function csrf_token(): string
{
    iniciar_sesion();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_campo(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/** Valida el token CSRF (campo "csrf" o cabecera X-CSRF-Token). */
function verificar_csrf(): void
{
    iniciar_sesion();
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        http_response_code(403);
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            json_respuesta(['error' => 'Token CSRF inválido. Recarga la página.'], 403);
        }
        exit('Token CSRF inválido. Vuelve atrás y recarga la página.');
    }
}
