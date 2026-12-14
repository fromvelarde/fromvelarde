<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verificar_csrf();
    cerrar_sesion();
}
redirigir('login.php');
