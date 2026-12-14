<?php
declare(strict_types=1);

function cabecera(string $titulo, string $activo = '', bool $conNav = true): void
{
    cabeceras_seguridad();
    header('Content-Type: text/html; charset=utf-8');
    $csrf = session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['uid']) ? csrf_token() : '';
    ?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#0f172a">
<?php if ($csrf): ?><meta name="csrf" content="<?= h($csrf) ?>"><?php endif ?>
<title><?= h($titulo) ?> · Radar de Convocatorias</title>
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<link rel="stylesheet" href="<?= h(asset('assets/app.css')) ?>">
<script src="<?= h(asset('assets/tema.js')) ?>"></script>
<script src="<?= h(asset('assets/app.js')) ?>" defer></script>
</head>
<body>
<?php if ($conNav): ?>
<header class="barra">
  <a class="marca" href="index.php"><img src="assets/icon.svg" alt="" width="28" height="28"> <span>Radar</span></a>
  <nav>
    <a href="index.php" class="<?= $activo === 'inicio' ? 'activo' : '' ?>">Panel</a>
    <a href="agregar.php" class="<?= $activo === 'agregar' ? 'activo' : '' ?>">+ Añadir</a>
    <a href="ajustes.php" class="<?= $activo === 'ajustes' ? 'activo' : '' ?>">Ajustes</a>
  </nav>
  <div class="barra-der">
    <button type="button" class="btn-icono" id="tema" title="Cambiar modo claro/oscuro" aria-label="Cambiar modo claro/oscuro">🌓</button>
    <form method="post" action="logout.php" class="en-linea"><?= csrf_campo() ?><button class="btn-icono btn-salir" title="Cerrar sesión">Salir</button></form>
  </div>
</header>
<?php endif ?>
<main class="contenido">
<?php
}

function pie(): void
{
    ?>
</main>
</body>
</html>
<?php
}

/** Miniatura o marcador de posición con iniciales. */
function miniatura(array $c, string $clase = 'mini'): string
{
    if ($c['imagen']) {
        return '<img class="' . h($clase) . '" src="' . h($c['imagen']) . '" alt="" loading="lazy">';
    }
    $ini = mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N} ]/u', '', $c['titulo']), 0, 1) ?: '?');
    $tono = crc32($c['titulo']) % 360;
    return '<span class="' . h($clase) . ' placeholder" style="--tono:' . $tono . '">' . h($ini) . '</span>';
}
