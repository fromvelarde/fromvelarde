<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

requerir_login();

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$c = conv_obtener($id);
if (!$c) {
    http_response_code(404);
    cabecera('No encontrada');
    echo '<p class="alerta error">La convocatoria no existe.</p><p><a href="index.php">Volver al panel</a></p>';
    pie();
    exit;
}

$errores = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    $accion = $_POST['accion'] ?? '';
    if ($accion === 'eliminar') {
        conv_eliminar($id);
        redirigir('index.php');
    }
    if ($accion === 'guardar') {
        [$datos, $errores] = leer_formulario($c);
        if (!$errores) {
            conv_guardar($datos, $id);
            redirigir('convocatoria.php?id=' . $id);
        }
        $c = array_merge($c, $datos);
        $_GET['editar'] = 1;
    }
}

if (isset($_GET['editar'])) {
    cabecera('Editar · ' . $c['titulo']);
    echo '<h1>Editar convocatoria</h1>';
    foreach ($errores as $e) {
        echo '<p class="alerta error">' . h($e) . '</p>';
    }
    formulario_convocatoria($c, 'convocatoria.php?id=' . $id, ['id' => $id]);
    pie();
    exit;
}

$est = estados()[$c['estado']] ?? ['?', ''];
cabecera($c['titulo']);
?>
<?php if (isset($_GET['nueva'])): ?><p class="alerta ok">✅ Convocatoria guardada.</p><?php endif ?>

<article class="detalle c-<?= $c['color'] ?> <?= $c['atenuada'] ? 'atenuada' : '' ?>" data-id="<?= $c['id'] ?>">
  <div class="detalle-cabecera">
    <?= miniatura($c, 'detalle-img') ?>
    <div class="detalle-titulos">
      <p class="org"><?= h($c['organizacion']) ?></p>
      <h1><?= h($c['titulo']) ?></h1>
      <div class="fecha-grande c-<?= $c['color'] ?>">
        <span class="punto"></span>
        <div>
          <strong><?= h(ucfirst($c['cuenta_atras'])) ?></strong>
          <span><?= h(fecha_legible($c['fecha_limite'], $c['zona'])) ?></span>
        </div>
      </div>
      <div class="estado-fila">
        <label>Estado:
          <select data-estado-select="<?= $c['id'] ?>">
            <?php foreach (estados() as $k => [$n, $i]): ?>
              <option value="<?= $k ?>" <?= $c['estado'] === $k ? 'selected' : '' ?>><?= $i ?> <?= h($n) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <?php if ($c['atenuada']): ?><span class="sello"><?= $est[1] ?> <?= h($est[0]) ?></span><?php endif ?>
      </div>
      <?php if ($c['sugerir_se_me_paso']): ?>
        <p class="alerta aviso">La fecha ya pasó y sigue «<?= h($est[0]) ?>».
          <button type="button" class="btn mini" data-cambiar-estado="<?= $c['id'] ?>" data-estado="se_me_paso">Marcar «Se me pasó»</button></p>
      <?php endif ?>
    </div>
  </div>

  <div class="detalle-cuerpo">
    <section>
      <h2>Descripción</h2>
      <p><?= nl2br(h($c['descripcion'] ?: 'Sin descripción.')) ?></p>
      <dl class="datos">
        <?php if ($c['monto']): ?><dt>💶 Monto o beneficio</dt><dd><?= h($c['monto']) ?></dd><?php endif ?>
        <?php if ($c['ambito']): ?><dt>🌍 Ámbito</dt><dd><?= h($c['ambito']) ?></dd><?php endif ?>
      </dl>
      <div class="enlaces">
        <?php if ($c['enlace_aplicacion']): ?><a class="btn primario" href="<?= h($c['enlace_aplicacion']) ?>" target="_blank" rel="noopener noreferrer">📝 Ir a la solicitud</a><?php endif ?>
        <?php if ($c['url_original']): ?><a class="btn" href="<?= h($c['url_original']) ?>" target="_blank" rel="noopener noreferrer">🔗 Link original</a><?php endif ?>
      </div>
    </section>

    <?php foreach (['requisitos' => 'Requisitos', 'documentos' => 'Documentos necesarios'] as $lista => $tit): ?>
    <section class="checklist" data-lista="<?= $lista ?>">
      <h2><?= $tit ?> <small class="progreso"><?= count(array_filter($c[$lista], fn($i) => $i['hecho'])) ?>/<?= count($c[$lista]) ?></small></h2>
      <?php if (!$c[$lista]): ?>
        <p class="vacio">Nada apuntado. <a href="?id=<?= $c['id'] ?>&editar=1">Añadir</a></p>
      <?php else: ?>
      <ul>
        <?php foreach ($c[$lista] as $i => $item): ?>
          <li><label class="check"><input type="checkbox" data-check="<?= $i ?>" <?= $item['hecho'] ? 'checked' : '' ?>> <span><?= h($item['texto']) ?></span></label></li>
        <?php endforeach ?>
      </ul>
      <?php endif ?>
    </section>
    <?php endforeach ?>

    <section class="notas">
      <h2>Notas</h2>
      <textarea id="notas" rows="6" placeholder="Apuntes, contactos, ideas…"><?= h($c['notas']) ?></textarea>
      <p class="ayuda" id="notas-estado">Se guardan automáticamente.</p>
    </section>
  </div>

  <footer class="detalle-pie">
    <a class="btn" href="?id=<?= $c['id'] ?>&editar=1">✏️ Editar</a>
    <a class="btn" href="index.php">← Volver</a>
    <form method="post" class="en-linea" data-confirmar="¿Eliminar esta convocatoria? No se puede deshacer.">
      <?= csrf_campo() ?><input type="hidden" name="accion" value="eliminar">
      <button class="btn peligro">🗑️ Eliminar</button>
    </form>
  </footer>
</article>
<?php pie();
