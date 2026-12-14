<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

requerir_login();
recordatorios_en_visita();

$convs = conv_todas();           // semáforo recalculado en cada carga
$res = resumen($convs);
$pasadas = array_values(array_filter($convs, fn($c) => $c['sugerir_se_me_paso']));

// Datos para las vistas JS (calendario, kanban, lista).
$datosJs = array_map(fn($c) => [
    'id' => $c['id'], 'titulo' => $c['titulo'], 'organizacion' => $c['organizacion'], 'ambito' => $c['ambito'],
    'estado' => $c['estado'], 'color' => $c['color'], 'cuenta_atras' => $c['cuenta_atras'],
    'fecha_legible' => $c['fecha_legible'], 'fecha_dia' => $c['fecha_dia'], 'ts' => $c['ts_limite'],
    'imagen' => $c['imagen'], 'monto' => $c['monto'], 'atenuada' => $c['atenuada'],
    'sugerir' => $c['sugerir_se_me_paso'],
    'progreso' => [
        count(array_filter(array_merge($c['requisitos'], $c['documentos']), fn($i) => $i['hecho'])),
        count($c['requisitos']) + count($c['documentos']),
    ],
], $convs);

$estadosJs = array_map(fn($e) => ['nombre' => $e[0], 'icono' => $e[1]], estados());

cabecera('Panel', 'inicio');
?>
<form class="pegar-link" method="get" action="agregar.php">
  <input type="url" name="url" placeholder="Pega aquí el link de una convocatoria…" required aria-label="URL de la convocatoria">
  <button class="btn primario">Analizar</button>
</form>

<section class="resumen" aria-label="Resumen por color">
  <?php foreach (['verde' => 'Más de 7 días', 'amarillo' => '7 días o menos', 'rojo' => '1 día o menos', 'negro' => 'Fecha pasada'] as $col => $desc): ?>
    <button type="button" class="tarjeta-resumen c-<?= $col ?>" data-filtro-color="<?= $col ?>" title="Ver en la lista">
      <span class="num"><?= $res['cuenta'][$col] ?></span>
      <span class="et"><?= h(nombre_color($col)) ?></span>
      <span class="desc"><?= h($desc) ?></span>
    </button>
  <?php endforeach ?>
</section>

<?php if ($pasadas): ?>
<section class="alerta aviso sugerencia">
  <strong>⌛ <?= count($pasadas) ?> convocatoria<?= count($pasadas) > 1 ? 's' : '' ?> ya cerró y sigue pendiente.</strong>
  ¿Marcarlas como «Se me pasó»?
  <ul>
    <?php foreach ($pasadas as $p): ?>
      <li>
        <a href="convocatoria.php?id=<?= $p['id'] ?>"><?= h($p['titulo']) ?></a> <small>(<?= h($p['cuenta_atras']) ?>)</small>
        <button type="button" class="btn mini" data-cambiar-estado="<?= $p['id'] ?>" data-estado="se_me_paso">Sí, se me pasó</button>
      </li>
    <?php endforeach ?>
  </ul>
  <?php if (count($pasadas) > 1): ?>
    <button type="button" class="btn" data-todas-se-me-paso="<?= h(implode(',', array_column($pasadas, 'id'))) ?>">Marcar todas</button>
  <?php endif ?>
</section>
<?php endif ?>

<section class="urgentes">
  <h2>Las 5 más urgentes</h2>
  <?php if (!$res['urgentes']): ?>
    <p class="vacio">No hay convocatorias abiertas pendientes. <a href="agregar.php">Añade una</a>.</p>
  <?php else: ?>
  <ol class="lista-urgentes">
    <?php foreach ($res['urgentes'] as $u): ?>
      <li class="c-<?= $u['color'] ?>">
        <a href="convocatoria.php?id=<?= $u['id'] ?>">
          <?= miniatura($u) ?>
          <span class="u-texto">
            <span class="u-titulo"><?= h($u['titulo']) ?></span>
            <span class="u-org"><?= h($u['organizacion']) ?></span>
          </span>
          <span class="pildora c-<?= $u['color'] ?>"><?= h($u['cuenta_atras']) ?></span>
        </a>
      </li>
    <?php endforeach ?>
  </ol>
  <?php endif ?>
</section>

<section class="vistas">
  <div class="pestanas" role="tablist">
    <button type="button" role="tab" data-vista="calendario">📅 Calendario</button>
    <button type="button" role="tab" data-vista="kanban">🗂️ Tablero</button>
    <button type="button" role="tab" data-vista="lista">📋 Lista</button>
  </div>
  <div id="vista-calendario" class="vista" hidden></div>
  <div id="vista-kanban" class="vista" hidden></div>
  <div id="vista-lista" class="vista" hidden></div>
</section>

<script type="application/json" id="datos-convocatorias"><?= json_encode($datosJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="datos-estados"><?= json_encode($estadosJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php pie();
