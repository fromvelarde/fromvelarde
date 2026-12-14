<?php
declare(strict_types=1);

/**
 * Extracción de datos con la API de Anthropic (Messages API, salida estructurada JSON).
 * Se usa cURL directamente para no depender de Composer en hosting compartido.
 */

function claude_configurado(): bool
{
    return (string)env('ANTHROPIC_API_KEY', '') !== '';
}

function esquema_convocatoria(): array
{
    $lista = ['type' => 'array', 'items' => ['type' => 'string']];
    return [
        'type' => 'object',
        'properties' => [
            'titulo' => ['type' => 'string'],
            'organizacion' => ['type' => 'string'],
            'descripcion_corta' => ['type' => 'string'],
            'fecha_limite' => ['type' => 'string'],
            'fecha_limite_texto_original' => ['type' => 'string'],
            'requisitos' => $lista,
            'documentos_necesarios' => $lista,
            'monto_o_beneficio' => ['type' => 'string'],
            'pais_o_ambito' => ['type' => 'string'],
            'enlace_aplicacion' => ['type' => 'string'],
        ],
        'required' => ['titulo', 'organizacion', 'descripcion_corta', 'fecha_limite', 'fecha_limite_texto_original',
            'requisitos', 'documentos_necesarios', 'monto_o_beneficio', 'pais_o_ambito', 'enlace_aplicacion'],
        'additionalProperties' => false,
    ];
}

function prompt_sistema(string $hoy, string $zona): string
{
    return <<<TXT
Eres un asistente que extrae datos de convocatorias (grants, ayudas, subvenciones, aceleradoras, premios, becas, concursos).
Recibirás el texto de la página web de la convocatoria y, a veces, el PDF de bases. Devuelve SOLO los datos que aparecen en el material; no inventes.

Reglas:
- Escribe todos los textos en español (traduce si el original está en otro idioma), salvo nombres propios.
- titulo: nombre oficial de la convocatoria/programa.
- organizacion: entidad que convoca.
- descripcion_corta: 2 o 3 frases claras sobre qué ofrece y a quién va dirigida.
- fecha_limite: fecha y hora de CIERRE del plazo de solicitud en ISO 8601 con desplazamiento horario, p. ej. "2027-01-15T14:00:00+01:00".
  * Si hay varias fases o fechas, usa el cierre de solicitudes más próximo que todavía no haya pasado (hoy es {$hoy}).
  * Si el texto indica una zona horaria (CET, UTC, EST, "hora peninsular"...), conviértela a desplazamiento correcto para esa fecha.
  * Si no indica zona, usa {$zona} (ten en cuenta horario de verano/invierno).
  * Si solo hay día sin hora, usa 23:59:00.
  * Si el año no aparece, deduce el más probable a partir de hoy.
  * Si no hay fecha límite (convocatoria abierta permanentemente o no se menciona), devuelve "".
- fecha_limite_texto_original: copia literal del fragmento donde aparece la fecha límite ("" si no hay).
- requisitos: lista de requisitos de elegibilidad, frases cortas.
- documentos_necesarios: lista de documentos/materiales a presentar.
- monto_o_beneficio: dotación económica o beneficios (importe con moneda), "" si no aparece.
- pais_o_ambito: país, región o ámbito geográfico (p. ej. "España", "Unión Europea", "Internacional").
- enlace_aplicacion: URL absoluta del formulario o página para presentar la solicitud si aparece; si no, "".
TXT;
}

/**
 * Llama a Claude y devuelve los campos normalizados.
 * @throws RuntimeException si la API falla.
 */
function extraer_con_claude(string $texto, string $url, ?string $pdfBytes, string $textoPdf, array $pagina): array
{
    $zona = RADAR_TZ;
    $hoy = (new DateTimeImmutable('now', new DateTimeZone($zona)))->format('Y-m-d H:i P');

    $contenido = [];
    // El PDF de bases se envía como documento (Claude lee texto y tablas); si es muy grande, solo su texto.
    if ($pdfBytes !== null && strlen($pdfBytes) <= 15 * 1024 * 1024) {
        $contenido[] = [
            'type' => 'document',
            'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($pdfBytes)],
            'title' => 'Bases de la convocatoria (PDF)',
        ];
    } elseif ($textoPdf !== '') {
        $texto .= "\n\n=== TEXTO DEL PDF DE BASES ===\n" . $textoPdf;
    }
    if (mb_strlen($texto) > MAX_TEXTO_IA) {
        $texto = mb_substr($texto, 0, MAX_TEXTO_IA) . "\n[... texto recortado ...]";
    }
    $meta = "URL: $url\n";
    if ($pagina['titulo'] ?? '') {
        $meta .= 'Título de la página: ' . $pagina['titulo'] . "\n";
    }
    if ($pagina['descripcion'] ?? '') {
        $meta .= 'Meta descripción: ' . $pagina['descripcion'] . "\n";
    }
    $contenido[] = [
        'type' => 'text',
        'text' => $meta . "\n=== TEXTO DE LA PÁGINA ===\n" . ($texto !== '' ? $texto : '(sin texto; usa el PDF adjunto)')
            . "\n\nExtrae los datos de esta convocatoria.",
    ];

    $cuerpo = [
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        'max_tokens' => 16000,
        'system' => prompt_sistema($hoy, $zona),
        'messages' => [['role' => 'user', 'content' => $contenido]],
        'output_config' => [
            'effort' => env('ANTHROPIC_EFFORT', 'low'),
            'format' => ['type' => 'json_schema', 'schema' => esquema_convocatoria()],
        ],
        // Si un clasificador de seguridad rechaza la petición, la API reintenta con otro modelo.
        'fallbacks' => 'default',
    ];

    $resp = llamar_api_anthropic($cuerpo);

    if (($resp['stop_reason'] ?? '') === 'refusal') {
        throw new RuntimeException('El modelo rechazó procesar este contenido.');
    }
    if (($resp['stop_reason'] ?? '') === 'max_tokens') {
        throw new RuntimeException('La respuesta de la IA quedó incompleta.');
    }
    $json = '';
    foreach ($resp['content'] ?? [] as $bloque) {
        if (($bloque['type'] ?? '') === 'text') {
            $json .= $bloque['text'];
        }
    }
    $datos = json_decode($json, true);
    if (!is_array($datos)) {
        throw new RuntimeException('La IA devolvió un JSON no válido.');
    }
    return normalizar_campos_ia($datos, $url);
}

function normalizar_campos_ia(array $d, string $url): array
{
    $str = fn($k) => trim((string)($d[$k] ?? ''));
    $lst = fn($k) => array_values(array_filter(array_map(fn($x) => trim((string)$x), (array)($d[$k] ?? [])), 'strlen'));
    $enlace = $str('enlace_aplicacion');
    if ($enlace !== '' && !preg_match('#^https?://#i', $enlace)) {
        $enlace = url_absoluta($enlace, $url);
    }
    return [
        'titulo' => $str('titulo'),
        'organizacion' => $str('organizacion'),
        'descripcion_corta' => $str('descripcion_corta'),
        'fecha_limite' => normalizar_fecha($str('fecha_limite'), RADAR_TZ),
        'fecha_limite_texto_original' => $str('fecha_limite_texto_original'),
        'zona' => RADAR_TZ,
        'requisitos' => $lst('requisitos'),
        'documentos_necesarios' => $lst('documentos_necesarios'),
        'monto_o_beneficio' => $str('monto_o_beneficio'),
        'pais_o_ambito' => $str('pais_o_ambito'),
        'enlace_aplicacion' => $enlace,
    ];
}

/** POST /v1/messages con reintentos ante 429/5xx/529. */
function llamar_api_anthropic(array $cuerpo): array
{
    $base = rtrim(env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'), '/');
    $payload = json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ultimoError = '';
    for ($intento = 0; $intento < 3; $intento++) {
        $ch = curl_init($base . '/v1/messages');
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 240,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'x-api-key: ' . env('ANTHROPIC_API_KEY'),
                'anthropic-version: 2026-10-21',
                'anthropic-beta: server-side-fallback-2026-07-01',
            ],
        ];
        $ca = env('CURL_CA_BUNDLE') ?: (is_file('/root/.ccr/ca-bundle.crt') ? '/root/.ccr/ca-bundle.crt' : null);
        if ($ca) {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $codigo = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            $ultimoError = 'Error de red con la API: ' . $err;
        } else {
            $resp = json_decode($raw, true) ?: [];
            if ($codigo === 200) {
                return $resp;
            }
            $msg = $resp['error']['message'] ?? substr((string)$raw, 0, 300);
            $ultimoError = "API de Anthropic ($codigo): $msg";
            if (in_array($codigo, [400, 401, 403, 404, 413], true)) {
                break; // errores que no se arreglan reintentando
            }
        }
        sleep(2 ** $intento);
    }
    throw new RuntimeException($ultimoError);
}
