<?php
declare(strict_types=1);

/** Formulario de vista previa / edición de una convocatoria. */

function zonas_horarias(string $actual): array
{
    $z = ['Europe/Madrid', 'Atlantic/Canary', 'Europe/Lisbon', 'Europe/London', 'Europe/Paris', 'Europe/Berlin', 'Europe/Brussels', 'UTC',
        'America/New_York', 'America/Chicago', 'America/Los_Angeles', 'America/Mexico_City', 'America/Bogota', 'America/Lima',
        'America/Santiago', 'America/Argentina/Buenos_Aires', 'America/Sao_Paulo', 'Asia/Tokyo', 'Asia/Singapore', 'Australia/Sydney'];
    if ($actual && !in_array($actual, $z, true)) {
        array_unshift($z, $actual);
    }
    return $z;
}

function imagen_valida(string $ruta): bool
{
    return $ruta === '' || (bool)preg_match('#^uploads/[a-f0-9]{24}\.(jpg|png|gif|webp)$#', $ruta);
}

/**
 * $c: campos con las claves del modelo (titulo, organizacion, descripcion, fecha_limite, zona, requisitos[], documentos[] ...)
 */
function formulario_convocatoria(array $c, string $accion, array $extra = []): void
{
    $zona = $c['zona'] ?: RADAR_TZ;
    $local = '';
    if ($d = fecha_limite_dt($c['fecha_limite'] ?? null, $zona)) {
        $local = $d->setTimezone(new DateTimeZone($zona))->format('Y-m-d\TH:i');
    }
    $txt = fn(array $l) => implode("\n", array_map(fn($i) => is_array($i) ? $i['texto'] : $i, $l));
    $color = semaforo($c['fecha_limite'] ?? null, null, $zona);
    ?>
<form method="post" action="<?= h($accion) ?>" enctype="multipart/form-data" class="formulario ficha-form">
  <?= csrf_campo() ?>
  <input type="hidden" name="accion" value="guardar">
  <?php foreach ($extra as $k => $v): if (str_starts_with($k, '_')) continue; ?><input type="hidden" name="<?= h($k) ?>" value="<?= h((string)$v) ?>"><?php endforeach ?>
  <input type="hidden" name="imagen" value="<?= h($c['imagen'] ?? '') ?>">

  <div class="ficha-grid">
    <div class="ficha-imagen">
      <?php if (!empty($c['imagen'])): ?>
        <img src="<?= h($c['imagen']) ?>" alt="Imagen de la convocatoria">
        <label class="check"><input type="checkbox" name="quitar_imagen" value="1"> Quitar imagen</label>
      <?php else: ?>
        <div class="sin-imagen">Sin imagen</div>
      <?php endif ?>
      <label>Subir otra imagen <input type="file" name="imagen_archivo" accept="image/jpeg,image/png,image/webp,image/gif"></label>
      <label>…o URL de imagen <input type="url" name="imagen_url" placeholder="https://…"></label>
    </div>

    <div class="ficha-campos">
      <label>Título * <input name="titulo" required maxlength="300" value="<?= h($c['titulo'] ?? '') ?>"></label>
      <label>Organización <input name="organizacion" maxlength="200" value="<?= h($c['organizacion'] ?? '') ?>"></label>

      <fieldset class="fecha-campo c-borde-<?= $color ?>">
        <legend>Fecha límite <span class="pildora c-<?= $color ?>" data-pildora-fecha><?= h(cuenta_atras($c['fecha_limite'] ?? null, null, $zona)) ?></span></legend>
        <?php if (!empty($c['fecha_limite_texto_original'])): ?>
          <p class="ayuda">Texto original: «<?= h($c['fecha_limite_texto_original']) ?>»</p>
        <?php endif ?>
        <?php if (!empty($extra['_revisar_fecha'])): ?>
          <p class="ayuda aviso-fecha">⚠️ Comprueba la fecha y la hora: la IA puede equivocarse.</p>
        <?php endif ?>
        <div class="fila">
          <input type="datetime-local" name="fecha_local" value="<?= h($local) ?>" aria-label="Fecha y hora de cierre">
          <select name="zona" aria-label="Zona horaria">
            <?php foreach (zonas_horarias($zona) as $z): ?>
              <option <?= $z === $zona ? 'selected' : '' ?>><?= h($z) ?></option>
            <?php endforeach ?>
          </select>
        </div>
        <p class="ayuda">Déjala vacía si no tiene fecha límite.</p>
      </fieldset>

      <label>Descripción corta <textarea name="descripcion" rows="3" maxlength="2000"><?= h($c['descripcion'] ?? '') ?></textarea></label>
      <div class="fila2">
        <label>Monto o beneficio <input name="monto" maxlength="300" value="<?= h($c['monto'] ?? '') ?>"></label>
        <label>País o ámbito <input name="ambito" maxlength="120" value="<?= h($c['ambito'] ?? '') ?>"></label>
      </div>
      <label>Enlace de aplicación <input type="url" name="enlace_aplicacion" value="<?= h($c['enlace_aplicacion'] ?? '') ?>"></label>
      <label>Link original <input type="url" name="url_original" value="<?= h($c['url_original'] ?? '') ?>"></label>
      <div class="fila2">
        <label>Requisitos <small>(uno por línea)</small><textarea name="requisitos" rows="6"><?= h($txt($c['requisitos'] ?? [])) ?></textarea></label>
        <label>Documentos necesarios <small>(uno por línea)</small><textarea name="documentos" rows="6"><?= h($txt($c['documentos'] ?? [])) ?></textarea></label>
      </div>
      <div class="fila2">
        <label>Estado
          <select name="estado">
            <?php foreach (estados() as $k => [$n, $i]): ?>
              <option value="<?= $k ?>" <?= ($c['estado'] ?? 'por_revisar') === $k ? 'selected' : '' ?>><?= $i ?> <?= h($n) ?></option>
            <?php endforeach ?>
          </select>
        </label>
      </div>
      <label>Notas <textarea name="notas" rows="3"><?= h($c['notas'] ?? '') ?></textarea></label>
      <div class="acciones">
        <button class="btn primario">💾 Guardar</button>
        <a class="btn" href="<?= !empty($extra['id']) ? 'convocatoria.php?id=' . (int)$extra['id'] : 'index.php' ?>">Cancelar</a>
      </div>
    </div>
  </div>
</form>
<?php
}

/** Lee y valida el POST del formulario. Devuelve [datos, errores]. */
function leer_formulario(?array $anterior = null): array
{
    $errores = [];
    $s = fn($k, $max = 2000) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
    $zona = $s('zona', 64) ?: RADAR_TZ;
    if (!in_array($zona, DateTimeZone::listIdentifiers(), true)) {
        $zona = RADAR_TZ;
    }
    $fechaLocal = $s('fecha_local', 32);
    $fecha = $fechaLocal !== '' ? normalizar_fecha($fechaLocal, $zona) : null;
    if ($fechaLocal !== '' && !$fecha) {
        $errores[] = 'La fecha límite no es válida.';
    }
    $url = function ($k) use ($s, &$errores) {
        $v = $s($k, 2000);
        if ($v !== '' && !preg_match('#^https?://#i', $v)) {
            $errores[] = "El campo $k debe ser una URL http(s).";
            return '';
        }
        return $v;
    };
    $estado = $s('estado', 20);
    $d = [
        'titulo' => $s('titulo', 300),
        'organizacion' => $s('organizacion', 200),
        'descripcion' => $s('descripcion'),
        'fecha_limite' => $fecha,
        'zona' => $zona,
        'monto' => $s('monto', 300),
        'ambito' => $s('ambito', 120),
        'enlace_aplicacion' => $url('enlace_aplicacion'),
        'url_original' => $url('url_original'),
        'estado' => estado_valido($estado) ? $estado : 'por_revisar',
        'notas' => $s('notas', 20000),
    ];
    $req = lineas((string)($_POST['requisitos'] ?? ''));
    $docs = lineas((string)($_POST['documentos'] ?? ''));
    $d['requisitos'] = $anterior ? fusionar_checklist($anterior['requisitos'], $req) : $req;
    $d['documentos'] = $anterior ? fusionar_checklist($anterior['documentos'], $docs) : $docs;
    if ($d['titulo'] === '') {
        $errores[] = 'El título es obligatorio.';
    }

    // Imagen: subida > URL > la actual (validada).
    $img = (string)($_POST['imagen'] ?? '');
    $d['imagen'] = imagen_valida($img) ? $img : '';
    if (!empty($_POST['quitar_imagen'])) {
        $d['imagen'] = '';
    }
    if (!empty($_FILES['imagen_archivo']['tmp_name']) && is_uploaded_file($_FILES['imagen_archivo']['tmp_name'])) {
        if ($_FILES['imagen_archivo']['size'] > MAX_IMG) {
            $errores[] = 'La imagen es demasiado grande (máx. 8 MB).';
        } else {
            $nueva = guardar_imagen_bytes((string)file_get_contents($_FILES['imagen_archivo']['tmp_name']));
            $nueva ? $d['imagen'] = $nueva : $errores[] = 'El archivo subido no es una imagen válida (JPG, PNG, WebP o GIF).';
        }
    } elseif (($iu = $s('imagen_url', 2000)) !== '') {
        $nueva = guardar_imagen_remota($iu);
        $nueva ? $d['imagen'] = $nueva : $errores[] = 'No se pudo descargar una imagen válida de esa URL.';
    }
    return [$d, $errores];
}
