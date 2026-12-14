<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$usuario = requerir_login();
$msg = [];
$err = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    switch ($_POST['accion'] ?? '') {
        case 'avisos':
            $email = trim((string)($_POST['email_avisos'] ?? ''));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $err[] = 'El email no es válido.';
                break;
            }
            guardar_ajuste('email_avisos', $email);
            guardar_ajuste('aviso_amarillo', empty($_POST['aviso_amarillo']) ? '0' : '1');
            guardar_ajuste('aviso_rojo', empty($_POST['aviso_rojo']) ? '0' : '1');
            $msg[] = 'Ajustes de recordatorios guardados.';
            break;
        case 'probar_email':
            $email = ajuste('email_avisos', env('MAIL_TO', ''));
            if (!$email) {
                $err[] = 'Primero guarda un email de destino.';
                break;
            }
            try {
                enviar_correo($email, 'Prueba del Radar de Convocatorias', "Si lees esto, los recordatorios funcionan. 🎉\n\n" . url_base());
                $msg[] = "Correo de prueba enviado a $email (driver: " . env('MAIL_DRIVER', 'mail') . ').';
            } catch (Throwable $e) {
                $err[] = 'No se pudo enviar: ' . $e->getMessage();
            }
            break;
        case 'revisar_ahora':
            $r = ejecutar_recordatorios();
            $msg[] = "Revisión hecha: {$r['enviados']} aviso(s) enviado(s).";
            foreach ($r['errores'] as $e) {
                $err[] = $e;
            }
            break;
        case 'regenerar_ics':
            guardar_ajuste('ics_token', bin2hex(random_bytes(20)));
            $msg[] = 'Nueva URL de calendario generada. La anterior deja de funcionar.';
            break;
        case 'clave':
            $st = db()->prepare('SELECT hash FROM usuarios WHERE id = ?');
            $st->execute([$usuario['id']]);
            $nueva = (string)($_POST['nueva'] ?? '');
            if (!password_verify((string)($_POST['actual'] ?? ''), (string)$st->fetchColumn())) {
                $err[] = 'La contraseña actual no es correcta.';
            } elseif (strlen($nueva) < 10) {
                $err[] = 'La nueva contraseña debe tener al menos 10 caracteres.';
            } elseif ($nueva !== ($_POST['nueva2'] ?? '')) {
                $err[] = 'Las contraseñas nuevas no coinciden.';
            } else {
                db()->prepare('UPDATE usuarios SET hash = ? WHERE id = ?')->execute([password_hash($nueva, PASSWORD_DEFAULT), $usuario['id']]);
                session_regenerate_id(true);
                $msg[] = 'Contraseña cambiada.';
            }
            break;
        case 'ejemplos':
            $n = sembrar_ejemplos();
            $msg[] = "$n convocatorias de ejemplo añadidas.";
            break;
    }
}

$base = url_base();
$token = ajuste('ics_token');
if (!$token) {
    $token = bin2hex(random_bytes(20));
    guardar_ajuste('ics_token', $token);
}
$urlIcs = $base . '/ics.php?token=' . $token;
$bookmarklet = "javascript:(function(){var s=String(window.getSelection()||'').slice(0,1500);"
    . "window.open('" . $base . "/agregar.php?url='+encodeURIComponent(location.href)+(s?'&texto='+encodeURIComponent(s):''),'_blank');})();";
$ultima = (int)ajuste('ultima_revision_avisos', '0');

cabecera('Ajustes', 'ajustes');
?>
<h1>Ajustes</h1>
<?php foreach ($msg as $m): ?><p class="alerta ok"><?= h($m) ?></p><?php endforeach ?>
<?php foreach ($err as $e): ?><p class="alerta error"><?= h($e) ?></p><?php endforeach ?>

<div class="ajustes-grid">
<section class="panel" id="bookmarklet">
  <h2>🔖 Bookmarklet «Guardar en Radar»</h2>
  <p>Arrastra este botón a tu barra de marcadores. Cuando estés en la página de una convocatoria, púlsalo: se abrirá el Radar con el link (y el texto que tengas seleccionado) listo para analizar.</p>
  <p><a class="btn primario bookmarklet" href="<?= h($bookmarklet) ?>" title="Arrástrame a la barra de marcadores">📡 Guardar en Radar</a></p>
  <details><summary>¿En el móvil o no puedes arrastrar?</summary>
    <p>Crea un marcador cualquiera, edítalo y pega esto como URL:</p>
    <textarea readonly rows="4" class="codigo" data-seleccionar><?= h($bookmarklet) ?></textarea>
  </details>
</section>

<section class="panel">
  <h2>📱 App en el móvil (compartir link)</h2>
  <p>Abre el Radar en Chrome (Android) o Safari (iPhone) y elige <b>«Añadir a pantalla de inicio / Instalar app»</b>.
     En Android, después podrás usar <b>Compartir → Radar</b> desde cualquier app para enviar un link.
     En iPhone, usa el bookmarklet o pega el link en el panel.</p>
</section>

<section class="panel">
  <h2>📆 Calendario (.ics)</h2>
  <p>Suscríbete desde Google Calendar: <i>Otros calendarios → + → Desde URL</i> y pega:</p>
  <input readonly class="codigo" value="<?= h($urlIcs) ?>" data-seleccionar>
  <p class="ayuda">Esta URL es secreta (no requiere login). Google la actualiza cada varias horas.</p>
  <div class="acciones">
    <a class="btn" href="<?= h('ics.php?token=' . $token) ?>">Descargar .ics</a>
    <form method="post" class="en-linea" data-confirmar="¿Generar una nueva URL? La anterior dejará de funcionar.">
      <?= csrf_campo() ?><input type="hidden" name="accion" value="regenerar_ics"><button class="btn">Regenerar URL</button>
    </form>
  </div>
</section>

<section class="panel">
  <h2>✉️ Recordatorios por email</h2>
  <form method="post" class="formulario">
    <?= csrf_campo() ?><input type="hidden" name="accion" value="avisos">
    <label>Enviar avisos a <input type="email" name="email_avisos" value="<?= h(ajuste('email_avisos', env('MAIL_TO', ''))) ?>" placeholder="tu@email.com"></label>
    <label class="check"><input type="checkbox" name="aviso_amarillo" value="1" <?= ajuste('aviso_amarillo', '1') === '1' ? 'checked' : '' ?>> Avisar cuando pase a 🟡 amarillo (7 días o menos)</label>
    <label class="check"><input type="checkbox" name="aviso_rojo" value="1" <?= ajuste('aviso_rojo', '1') === '1' ? 'checked' : '' ?>> Avisar cuando pase a 🔴 rojo (1 día o menos)</label>
    <button class="btn primario">Guardar</button>
  </form>
  <p class="ayuda">Envío: <b><?= h(env('MAIL_DRIVER', 'mail')) ?></b><?= env('MAIL_DRIVER') === 'smtp' ? ' (' . h(env('SMTP_HOST', '')) . ')' : '' ?> ·
     Última revisión: <?= $ultima ? h(date('d/m/Y H:i', $ultima)) : 'nunca' ?>.
     Programa <code>cron/recordatorios.php</code> cada hora (ver README).</p>
  <div class="acciones">
    <form method="post" class="en-linea"><?= csrf_campo() ?><input type="hidden" name="accion" value="probar_email"><button class="btn">Enviar correo de prueba</button></form>
    <form method="post" class="en-linea"><?= csrf_campo() ?><input type="hidden" name="accion" value="revisar_ahora"><button class="btn">Revisar avisos ahora</button></form>
  </div>
</section>

<section class="panel">
  <h2>✨ Inteligencia artificial</h2>
  <?php if (claude_configurado()): ?>
    <p class="alerta ok">API de Anthropic configurada. Modelo: <code><?= h(env('ANTHROPIC_MODEL', 'claude-opus-5-5')) ?></code></p>
  <?php else: ?>
    <p class="alerta aviso">No hay <code>ANTHROPIC_API_KEY</code> en el archivo <code>.env</code>. Se usa una extracción básica sin IA.</p>
  <?php endif ?>
</section>

<section class="panel">
  <h2>🔑 Cambiar contraseña</h2>
  <form method="post" class="formulario">
    <?= csrf_campo() ?><input type="hidden" name="accion" value="clave">
    <label>Contraseña actual <input type="password" name="actual" required autocomplete="current-password"></label>
    <label>Nueva contraseña <input type="password" name="nueva" required minlength="10" autocomplete="new-password"></label>
    <label>Repite la nueva <input type="password" name="nueva2" required minlength="10" autocomplete="new-password"></label>
    <button class="btn">Cambiar</button>
  </form>
</section>

<section class="panel">
  <h2>🧪 Datos de ejemplo</h2>
  <form method="post" class="en-linea"><?= csrf_campo() ?><input type="hidden" name="accion" value="ejemplos"><button class="btn">Añadir convocatorias de ejemplo</button></form>
</section>
</div>
<?php pie();
