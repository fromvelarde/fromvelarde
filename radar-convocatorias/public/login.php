<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

iniciar_sesion();
$primeraVez = !hay_usuarios();
$error = '';
$volver = (string)($_GET['volver'] ?? $_POST['volver'] ?? 'index.php');
// Solo redirecciones internas.
if (!preg_match('#^/[^/\\\\]|^[a-z_]+\.php#i', $volver) || str_contains($volver, '//')) {
    $volver = 'index.php';
}

if (usuario_actual()) {
    redirigir($volver);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    $usuario = trim((string)($_POST['usuario'] ?? ''));
    $clave = (string)($_POST['clave'] ?? '');
    if ($primeraVez) {
        if (!preg_match('/^[\w.@-]{3,40}$/u', $usuario)) {
            $error = 'El usuario debe tener entre 3 y 40 caracteres (letras, números, . _ - @).';
        } elseif (strlen($clave) < 10) {
            $error = 'La contraseña debe tener al menos 10 caracteres.';
        } elseif ($clave !== ($_POST['clave2'] ?? '')) {
            $error = 'Las contraseñas no coinciden.';
        } elseif (hay_usuarios()) {
            $error = 'Ya existe una cuenta.';
        } else {
            crear_usuario($usuario, $clave);
            guardar_ajuste('ics_token', bin2hex(random_bytes(20)));
            if (!empty($_POST['ejemplos'])) {
                sembrar_ejemplos();
            }
            intentar_login($usuario, $clave);
            redirigir('index.php');
        }
    } elseif (demasiados_intentos()) {
        $error = 'Demasiados intentos fallidos. Espera 15 minutos.';
    } elseif (intentar_login($usuario, $clave)) {
        redirigir($volver);
    } else {
        $error = 'Usuario o contraseña incorrectos.';
    }
}

cabecera($primeraVez ? 'Crear cuenta' : 'Entrar', '', false);
?>
<div class="caja-login">
  <h1><img src="assets/icon.svg" alt="" width="40" height="40"> Radar de Convocatorias</h1>
  <?php if ($primeraVez): ?>
    <p class="ayuda">Primera vez: crea la cuenta de administrador. Solo se puede crear una vez desde aquí.</p>
  <?php endif ?>
  <?php if ($error): ?><p class="alerta error"><?= h($error) ?></p><?php endif ?>
  <form method="post" class="formulario">
    <?= csrf_campo() ?>
    <input type="hidden" name="volver" value="<?= h($volver) ?>">
    <label>Usuario <input name="usuario" required autocomplete="username" autofocus value="<?= h($_POST['usuario'] ?? '') ?>"></label>
    <label>Contraseña <input type="password" name="clave" required autocomplete="<?= $primeraVez ? 'new-password' : 'current-password' ?>" <?= $primeraVez ? 'minlength="10"' : '' ?>></label>
    <?php if ($primeraVez): ?>
      <label>Repite la contraseña <input type="password" name="clave2" required autocomplete="new-password" minlength="10"></label>
      <label class="check"><input type="checkbox" name="ejemplos" value="1" checked> Cargar convocatorias de ejemplo</label>
    <?php endif ?>
    <button class="btn primario"><?= $primeraVez ? 'Crear cuenta' : 'Entrar' ?></button>
  </form>
</div>
<?php pie();
