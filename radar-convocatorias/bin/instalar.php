<?php
declare(strict_types=1);
/**
 * Instalación por línea de comandos (opcional: también puedes crear la cuenta desde login.php).
 *   php bin/instalar.php                 -> crea la BD y pide usuario/contraseña
 *   php bin/instalar.php --ejemplos      -> además carga convocatorias de ejemplo
 *   php bin/instalar.php --usuario=ana --clave=xxxxxxxxxx [--ejemplos]
 *   php bin/instalar.php --reset-clave --usuario=ana --clave=nuevaclave
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$o = getopt('', ['usuario:', 'clave:', 'ejemplos', 'reset-clave']);
db();
echo "Base de datos lista en " . env('DB_PATH', RADAR_DATA . '/radar.sqlite') . "\n";

if (isset($o['reset-clave'])) {
    if (empty($o['usuario']) || strlen($o['clave'] ?? '') < 10) {
        exit("Uso: --reset-clave --usuario=NOMBRE --clave=NUEVA(10+ caracteres)\n");
    }
    $st = db()->prepare('UPDATE usuarios SET hash = ? WHERE usuario = ?');
    $st->execute([password_hash($o['clave'], PASSWORD_DEFAULT), $o['usuario']]);
    exit($st->rowCount() ? "Contraseña cambiada.\n" : "Usuario no encontrado.\n");
}

if (!hay_usuarios()) {
    $u = $o['usuario'] ?? readline('Usuario administrador: ');
    $c = $o['clave'] ?? (function () {
        echo 'Contraseña (mín. 10 caracteres): ';
        system('stty -echo 2>/dev/null');
        $c = trim((string)fgets(STDIN));
        system('stty echo 2>/dev/null');
        echo "\n";
        return $c;
    })();
    if (strlen($c) < 10) {
        exit("La contraseña debe tener al menos 10 caracteres.\n");
    }
    crear_usuario(trim($u), $c);
    echo "Usuario «" . trim($u) . "» creado.\n";
} else {
    echo "Ya existe un usuario (usa --reset-clave para cambiar la contraseña).\n";
}
if (!ajuste('ics_token')) {
    guardar_ajuste('ics_token', bin2hex(random_bytes(20)));
}
if (isset($o['ejemplos'])) {
    echo sembrar_ejemplos() . " convocatorias de ejemplo añadidas.\n";
}
echo "Listo.\n";
