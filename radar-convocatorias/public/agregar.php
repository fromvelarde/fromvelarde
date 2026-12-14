<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

requerir_login();

/*
 * Flujo:
 *  GET  agregar.php?url=…            -> formulario de link (se envía solo con JS: bookmarklet / PWA)
 *  POST accion=analizar               -> descarga + IA -> vista previa editable
 *  POST accion=guardar                -> guarda y va al detalle
 *  GET  agregar.php?manual=1          -> vista previa vacía para rellenar a mano
 */

$accion = $_POST['accion'] ?? '';
$errores = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $accion === 'guardar') {
    verificar_csrf();
    [$datos, $errores] = leer_formulario();
    if (!$errores) {
        $id = conv_guardar($datos);
        redirigir('convocatoria.php?id=' . $id . '&nueva=1');
    }
    // Volvemos a mostrar la vista previa con los errores.
    $previa = $datos;
    cabecera('Revisar convocatoria', 'agregar');
    echo '<h1>Revisa y guarda</h1>';
    foreach ($errores as $e) {
        echo '<p class="alerta error">' . h($e) . '</p>';
    }
    formulario_convocatoria($previa, 'agregar.php');
    pie();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $accion === 'analizar') {
    verificar_csrf();
    @set_time_limit(300);
    $url = trim((string)($_POST['url'] ?? ''));
    $texto = trim((string)($_POST['texto'] ?? ''));
    if ($url === '' && $texto === '') {
        $errores[] = 'Pega un link o el texto de la convocatoria.';
    } else {
        $r = procesar_convocatoria($url, mb_substr($texto, 0, 100000));
        if ($r['ok']) {
            $c = $r['campos'];
            $previa = [
                'titulo' => $c['titulo'], 'organizacion' => $c['organizacion'], 'descripcion' => $c['descripcion_corta'],
                'fecha_limite' => $c['fecha_limite'], 'fecha_limite_texto_original' => $c['fecha_limite_texto_original'] ?? '',
                'zona' => $c['zona'], 'requisitos' => $c['requisitos'], 'documentos' => $c['documentos_necesarios'],
                'monto' => $c['monto_o_beneficio'], 'ambito' => $c['pais_o_ambito'], 'enlace_aplicacion' => $c['enlace_aplicacion'],
                'url_original' => $c['url_original'], 'imagen' => $c['imagen'], 'estado' => 'por_revisar', 'notas' => '',
            ];
            if (!empty($c['url_pdf'])) {
                $previa['notas'] = 'Bases (PDF): ' . $c['url_pdf'];
            }
            cabecera('Revisar convocatoria', 'agregar');
            ?>
            <h1>Vista previa <small class="origen"><?= $r['origen'] === 'claude' ? '✨ extraído con IA' : 'extracción básica' ?></small></h1>
            <?php foreach ($r['avisos'] as $a): ?><p class="alerta aviso"><?= h($a) ?></p><?php endforeach ?>
            <p class="ayuda">Revisa los datos (sobre todo la fecha límite) y pulsa Guardar.</p>
            <?php
            formulario_convocatoria($previa, 'agregar.php', ['_revisar_fecha' => 1]);
            pie();
            exit;
        }
        $errores = $r['avisos'];
        $falloUrl = $url;
    }
}

// Formulario inicial (link + texto opcional). Acepta datos del bookmarklet y del "share target" de la PWA.
$url = trim((string)($_GET['url'] ?? $_POST['url'] ?? ''));
$texto = trim((string)($_GET['texto'] ?? $_POST['texto'] ?? ''));
$compartido = trim((string)($_GET['text'] ?? '') . ' ' . (string)($_GET['title'] ?? ''));
if ($url === '' && $compartido !== '' && preg_match('#https?://[^\s<>"]+#i', $compartido, $m)) {
    $url = rtrim($m[0], '.,);');
}
if (!preg_match('#^https?://#i', $url)) {
    $url = $url !== '' ? '' : $url;
}

if (isset($_GET['manual'])) {
    cabecera('Añadir a mano', 'agregar');
    echo '<h1>Añadir convocatoria a mano</h1>';
    formulario_convocatoria(['zona' => RADAR_TZ, 'url_original' => $url, 'enlace_aplicacion' => $url], 'agregar.php');
    pie();
    exit;
}

$auto = $url !== '' && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['noauto']);
cabecera('Añadir convocatoria', 'agregar');
?>
<h1>Añadir convocatoria</h1>
<?php foreach ($errores as $e): ?><p class="alerta error"><?= h($e) ?></p><?php endforeach ?>

<form method="post" action="agregar.php" class="formulario analizar" id="form-analizar" <?= $auto ? 'data-auto-enviar="1"' : '' ?>>
  <?= csrf_campo() ?>
  <input type="hidden" name="accion" value="analizar">
  <label>Link de la convocatoria
    <input type="url" name="url" value="<?= h($url) ?>" placeholder="https://…" <?= $texto === '' ? 'autofocus' : '' ?>>
  </label>
  <details <?= ($texto !== '' || !empty($falloUrl)) ? 'open' : '' ?>>
    <summary>¿La página pide login o no se puede leer? Pega aquí el texto</summary>
    <label>Texto de la convocatoria (opcional)
      <textarea name="texto" rows="8" placeholder="Copia y pega el contenido de la página o de las bases…"><?= h($texto) ?></textarea>
    </label>
  </details>
  <div class="acciones">
    <button class="btn primario" id="btn-analizar">✨ Analizar</button>
    <a class="btn" href="agregar.php?manual=1<?= $url ? '&url=' . urlencode($url) : '' ?>">Rellenar a mano</a>
  </div>
  <div class="cargando" hidden>
    <span class="spinner"></span> Descargando la página y extrayendo los datos… puede tardar hasta un minuto.
  </div>
</form>
<p class="ayuda">También puedes usar el <a href="ajustes.php#bookmarklet">bookmarklet «Guardar en Radar»</a> o, en el móvil, instalar la app y usar «Compartir → Radar».</p>
<?php pie();
