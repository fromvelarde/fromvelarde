<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

/** API JSON interna (requiere sesión + CSRF en cabecera X-CSRF-Token). */

requerir_login(true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_respuesta(['error' => 'Método no permitido'], 405);
}
verificar_csrf();

$entrada = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
$accion = (string)($entrada['accion'] ?? '');

switch ($accion) {
    case 'estado':
        $ids = array_filter(array_map('intval', (array)($entrada['ids'] ?? [$entrada['id'] ?? 0])));
        $estado = (string)($entrada['estado'] ?? '');
        if (!$ids || !estado_valido($estado)) {
            json_respuesta(['error' => 'Datos no válidos'], 422);
        }
        foreach ($ids as $id) {
            db()->prepare("UPDATE convocatorias SET estado = ?, actualizado = datetime('now') WHERE id = ?")->execute([$estado, $id]);
        }
        json_respuesta(['ok' => true]);

    case 'check':
        $c = conv_obtener((int)($entrada['id'] ?? 0));
        $lista = (string)($entrada['lista'] ?? '');
        $i = (int)($entrada['indice'] ?? -1);
        if (!$c || !in_array($lista, ['requisitos', 'documentos'], true) || !isset($c[$lista][$i])) {
            json_respuesta(['error' => 'Elemento no encontrado'], 404);
        }
        $c[$lista][$i]['hecho'] = !empty($entrada['hecho']);
        conv_guardar([$lista => $c[$lista]], $c['id']);
        $hechos = count(array_filter($c[$lista], fn($x) => $x['hecho']));
        json_respuesta(['ok' => true, 'hechos' => $hechos, 'total' => count($c[$lista])]);

    case 'notas':
        $c = conv_obtener((int)($entrada['id'] ?? 0));
        if (!$c) {
            json_respuesta(['error' => 'No encontrada'], 404);
        }
        conv_guardar(['notas' => mb_substr((string)($entrada['notas'] ?? ''), 0, 20000)], $c['id']);
        json_respuesta(['ok' => true]);

    case 'previsualizar_fecha':
        // Recalcula color y cuenta atrás mientras se edita la fecha en el formulario.
        $zona = (string)($entrada['zona'] ?? RADAR_TZ);
        if (!in_array($zona, DateTimeZone::listIdentifiers(), true)) {
            $zona = RADAR_TZ;
        }
        $iso = normalizar_fecha((string)($entrada['fecha'] ?? ''), $zona);
        json_respuesta(['color' => semaforo($iso, null, $zona), 'texto' => cuenta_atras($iso, null, $zona)]);

    default:
        json_respuesta(['error' => 'Acción desconocida'], 400);
}
