<?php
declare(strict_types=1);

/**
 * Descarga y análisis de la página de una convocatoria:
 *  - HTML: título, texto principal, imagen (og:image o primera relevante), enlace a PDF de bases.
 *  - PDF: se guarda para enviarlo a Claude y se extrae texto con pdftotext si está disponible.
 */

const UA_NAVEGADOR = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 RadarConvocatorias/1.0';
const MAX_HTML = 8 * 1024 * 1024;
const MAX_PDF = 20 * 1024 * 1024;
const MAX_IMG = 8 * 1024 * 1024;
const MAX_TEXTO_IA = 120000; // caracteres de texto de página que se envían a Claude

class ErrorDescarga extends RuntimeException {}

/** Comprueba que la URL es http(s) y que el host no apunta a la red interna (anti-SSRF). */
function validar_url_publica(string $url): array
{
    $p = parse_url($url);
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) {
        throw new ErrorDescarga('La URL no es válida (debe empezar por http:// o https://).');
    }
    $host = strtolower(trim($p['host'], '[]'));
    if (env('PERMITIR_URLS_LOCALES') === '1') {
        return [$host, null];
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) {
        // Puede que el DNS lo resuelva un proxy; cURL fallará si no existe.
        if (getenv('HTTPS_PROXY') || getenv('https_proxy')) {
            return [$host, null];
        }
        throw new ErrorDescarga("No se pudo resolver el dominio $host.");
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new ErrorDescarga('Por seguridad no se permiten direcciones de red interna.');
        }
    }
    return [$host, $ips[0]];
}

/**
 * Descarga una URL siguiendo redirecciones (validando cada salto).
 * @return array{cuerpo:string, tipo:string, url:string, codigo:int}
 */
function descargar(string $url, int $max = MAX_HTML, int $timeout = 25): array
{
    for ($saltos = 0; $saltos < 6; $saltos++) {
        [$host, $ip] = validar_url_publica($url);
        $ch = curl_init($url);
        $cuerpo = '';
        $opts = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => UA_NAVEGADOR,
            CURLOPT_ENCODING => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,application/pdf,image/*;q=0.8,*/*;q=0.7',
                'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
            ],
            CURLOPT_WRITEFUNCTION => function ($ch, $trozo) use (&$cuerpo, $max) {
                $cuerpo .= $trozo;
                return strlen($cuerpo) > $max ? -1 : strlen($trozo);
            },
        ];
        $ca = env('CURL_CA_BUNDLE') ?: (is_file('/root/.ccr/ca-bundle.crt') ? '/root/.ccr/ca-bundle.crt' : null);
        if ($ca) {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        // Fijamos la IP validada para evitar DNS rebinding (si no hay proxy).
        if ($ip && !getenv('HTTPS_PROXY') && !getenv('https_proxy')) {
            $puerto = parse_url($url, PHP_URL_PORT) ?: (str_starts_with(strtolower($url), 'https') ? 443 : 80);
            $opts[CURLOPT_RESOLVE] = ["$host:$puerto:$ip"];
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $codigo = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $tipo = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $redir = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $err = curl_error($ch);
        curl_close($ch);

        if (!$ok && strlen($cuerpo) > $max) {
            throw new ErrorDescarga('El archivo es demasiado grande.');
        }
        if (!$ok) {
            throw new ErrorDescarga('No se pudo descargar la página: ' . ($err ?: 'error de red'));
        }
        if ($codigo >= 300 && $codigo < 400 && $redir) {
            $url = $redir;
            continue;
        }
        if ($codigo >= 400) {
            $msg = match (true) {
                in_array($codigo, [401, 403], true) => "La página respondió $codigo (requiere login o bloquea accesos automáticos).",
                $codigo === 404 => 'La página no existe (404).',
                default => "La página respondió con un error $codigo.",
            };
            throw new ErrorDescarga($msg);
        }
        return ['cuerpo' => $cuerpo, 'tipo' => strtolower($tipo), 'url' => $url, 'codigo' => $codigo];
    }
    throw new ErrorDescarga('Demasiadas redirecciones.');
}

function es_pdf(array $r): bool
{
    return str_contains($r['tipo'], 'pdf') || str_starts_with($r['cuerpo'], '%PDF');
}

/** Resuelve una URL relativa respecto a una base. */
function url_absoluta(string $rel, string $base): string
{
    $rel = trim(html_entity_decode($rel, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($rel === '') {
        return '';
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $rel)) {
        return $rel;
    }
    $b = parse_url($base);
    $esquema = $b['scheme'] ?? 'https';
    $host = $b['host'] ?? '';
    $puerto = isset($b['port']) ? ':' . $b['port'] : '';
    if (str_starts_with($rel, '//')) {
        return "$esquema:$rel";
    }
    if (str_starts_with($rel, '/')) {
        $ruta = $rel;
    } else {
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
        if (str_starts_with($rel, '?') || str_starts_with($rel, '#')) {
            $ruta = ($b['path'] ?? '/') . $rel;
        } else {
            $ruta = $dir . $rel;
        }
    }
    // Normaliza ./ y ../
    [$camino, $resto] = array_pad(preg_split('/(?=[?#])/', $ruta, 2), 2, '');
    $partes = [];
    foreach (explode('/', $camino) as $seg) {
        if ($seg === '..') {
            array_pop($partes);
        } elseif ($seg !== '.') {
            $partes[] = $seg;
        }
    }
    $camino = implode('/', $partes);
    if (!str_starts_with($camino, '/')) {
        $camino = '/' . $camino;
    }
    return "$esquema://$host$puerto$camino$resto";
}

/** Convierte el HTML a UTF-8 y devuelve un DOMDocument. */
function cargar_dom(string $html, string $tipo = ''): DOMDocument
{
    $charset = null;
    if (preg_match('/charset=([\w-]+)/i', $tipo, $m)) {
        $charset = $m[1];
    } elseif (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', $html, $m)) {
        $charset = $m[1];
    }
    if ($charset && strtoupper($charset) !== 'UTF-8') {
        $conv = @mb_convert_encoding($html, 'UTF-8', $charset);
        if ($conv !== false) {
            $html = $conv;
        }
    } elseif (!mb_check_encoding($html, 'UTF-8')) {
        $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
    }
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    return $dom;
}

function meta(DOMXPath $xp, array $nombres): string
{
    foreach ($nombres as $n) {
        $q = sprintf('//meta[translate(@property,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="%1$s" or translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="%1$s"]/@content', $n);
        $v = $xp->query($q);
        if ($v && $v->length && trim($v->item(0)->nodeValue) !== '') {
            return trim($v->item(0)->nodeValue);
        }
    }
    return '';
}

function limpiar_texto(string $t): string
{
    $t = preg_replace('/[ \t\x{00A0}]+/u', ' ', $t);
    $t = preg_replace('/\s*\n\s*/u', "\n", $t);
    $t = preg_replace('/\n{3,}/', "\n\n", $t);
    return trim($t);
}

/** Texto legible de un nodo, con saltos de línea en bloques. */
function texto_nodo(DOMNode $n): string
{
    $out = '';
    foreach ($n->childNodes as $h) {
        if ($h instanceof DOMText) {
            $out .= $h->nodeValue;
        } elseif ($h instanceof DOMElement) {
            $tag = strtolower($h->tagName);
            $bloque = in_array($tag, ['p', 'div', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'br', 'section', 'article', 'header', 'footer', 'ul', 'ol', 'table', 'dt', 'dd', 'blockquote', 'pre'], true);
            $pref = $tag === 'li' ? "\n- " : ($bloque ? "\n" : '');
            $out .= $pref . texto_nodo($h) . ($bloque ? "\n" : '');
        }
    }
    return $out;
}

/**
 * Analiza el HTML de una página de convocatoria.
 * @return array{titulo:string, descripcion:string, texto:string, imagen:string, pdfs:array, organizacion:string}
 */
function analizar_html(string $html, string $urlBase, string $tipo = ''): array
{
    $dom = cargar_dom($html, $tipo);
    $xp = new DOMXPath($dom);

    $baseTag = $xp->query('//base/@href');
    if ($baseTag && $baseTag->length) {
        $urlBase = url_absoluta($baseTag->item(0)->nodeValue, $urlBase);
    }

    $titulo = meta($xp, ['og:title', 'twitter:title']);
    if ($titulo === '') {
        $t = $xp->query('//title');
        $titulo = $t && $t->length ? trim($t->item(0)->textContent) : '';
    }
    $descripcion = meta($xp, ['og:description', 'description', 'twitter:description']);
    $organizacion = meta($xp, ['og:site_name', 'application-name', 'author']);

    // Imagen: og:image > twitter:image > primera imagen relevante del contenido.
    $imagen = meta($xp, ['og:image:secure_url', 'og:image', 'og:image:url', 'twitter:image', 'twitter:image:src']);
    if ($imagen === '') {
        $l = $xp->query('//link[@rel="image_src"]/@href');
        $imagen = $l && $l->length ? $l->item(0)->nodeValue : '';
    }
    if ($imagen === '') {
        $imagen = primera_imagen_relevante($xp);
    }
    $imagen = $imagen !== '' ? url_absoluta($imagen, $urlBase) : '';

    // Enlaces a PDF (bases, reglamento...), ordenados por relevancia.
    $pdfs = [];
    foreach ($xp->query('//a[@href]') as $a) {
        $href = trim($a->getAttribute('href'));
        $txt = trim(preg_replace('/\s+/u', ' ', $a->textContent));
        $esPdf = preg_match('/\.pdf($|[?#])/i', $href);
        $palabras = preg_match('/\b(bases|convocatoria|reglamento|condiciones|call|guidelines|terms|rules|pliego|orden|extracto)\b/iu', $txt . ' ' . $href);
        if (!$esPdf) {
            continue;
        }
        $abs = url_absoluta($href, $urlBase);
        if (!isset($pdfs[$abs])) {
            $pdfs[$abs] = ['url' => $abs, 'texto' => mb_substr($txt, 0, 120), 'puntos' => $palabras ? 2 : 1];
        }
    }
    uasort($pdfs, fn($x, $y) => $y['puntos'] <=> $x['puntos']);

    // Texto principal: quitamos ruido y preferimos <main>/<article>.
    foreach (['//script', '//style', '//noscript', '//svg', '//iframe', '//template', '//form//select', '//nav', '//*[@aria-hidden="true"]', '//*[contains(@class,"cookie")]'] as $q) {
        foreach (iterator_to_array($xp->query($q)) as $n) {
            $n->parentNode?->removeChild($n);
        }
    }
    $texto = '';
    foreach (['//main', '//article', '//*[@role="main"]', '//*[@id="content"]', '//*[@id="main"]'] as $q) {
        $n = $xp->query($q);
        if ($n && $n->length) {
            $cand = limpiar_texto(texto_nodo($n->item(0)));
            if (mb_strlen($cand) > 400) {
                $texto = $cand;
                break;
            }
        }
    }
    if ($texto === '') {
        $body = $xp->query('//body');
        $texto = $body && $body->length ? limpiar_texto(texto_nodo($body->item(0))) : limpiar_texto(strip_tags($html));
    }

    return [
        'titulo' => limpiar_texto($titulo),
        'descripcion' => limpiar_texto($descripcion),
        'organizacion' => limpiar_texto($organizacion),
        'texto' => $texto,
        'imagen' => $imagen,
        'pdfs' => array_values($pdfs),
    ];
}

function primera_imagen_relevante(DOMXPath $xp): string
{
    $candidatas = $xp->query('//main//img | //article//img | //body//img');
    foreach ($candidatas as $img) {
        /** @var DOMElement $img */
        $src = $img->getAttribute('src') ?: $img->getAttribute('data-src');
        if ($src === '' && $img->hasAttribute('srcset')) {
            $src = trim(explode(' ', trim(explode(',', $img->getAttribute('srcset'))[0]))[0]);
        }
        if ($src === '' || str_starts_with($src, 'data:') || preg_match('/\.svg($|\?)/i', $src)) {
            continue;
        }
        $pista = strtolower($src . ' ' . $img->getAttribute('class') . ' ' . $img->getAttribute('alt') . ' ' . $img->getAttribute('id'));
        if (preg_match('/logo|icon|sprite|avatar|pixel|tracking|badge|banner-cookie|emoji|flag/', $pista)) {
            continue;
        }
        $w = (int)$img->getAttribute('width');
        $hgt = (int)$img->getAttribute('height');
        if (($w && $w < 150) || ($hgt && $hgt < 100)) {
            continue;
        }
        return $src;
    }
    return '';
}

/** Extrae texto de un PDF con pdftotext (si existe en el servidor). */
function texto_pdf(string $bytes): string
{
    if (!function_exists('shell_exec') || in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
        return '';
    }
    $bin = trim((string)@shell_exec('command -v pdftotext 2>/dev/null'));
    if ($bin === '') {
        return '';
    }
    $tmp = tempnam(sys_get_temp_dir(), 'radar');
    file_put_contents($tmp, $bytes);
    $out = (string)@shell_exec(escapeshellarg($bin) . ' -layout -enc UTF-8 ' . escapeshellarg($tmp) . ' - 2>/dev/null');
    @unlink($tmp);
    return limpiar_texto($out);
}

/**
 * Descarga una imagen remota y la guarda en public/uploads.
 * Devuelve la ruta relativa ("uploads/abc.jpg") o '' si no es una imagen válida.
 */
function guardar_imagen_remota(string $url): string
{
    if ($url === '') {
        return '';
    }
    try {
        $r = descargar($url, MAX_IMG, 20);
    } catch (Throwable) {
        return '';
    }
    return guardar_imagen_bytes($r['cuerpo']);
}

/** Valida bytes de imagen (por contenido, no por extensión) y los guarda. */
function guardar_imagen_bytes(string $bytes): string
{
    $info = @getimagesizefromstring($bytes);
    $ext = match ($info[2] ?? 0) {
        IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp',
        default => null,
    };
    if (!$ext || ($info[0] ?? 0) < 32 || ($info[1] ?? 0) < 32) {
        return '';
    }
    if (!is_dir(RADAR_UPLOADS)) {
        @mkdir(RADAR_UPLOADS, 0775, true);
    }
    $bytes = reducir_imagen($bytes, $info) ?? $bytes;
    $nombre = substr(hash('sha256', $bytes), 0, 24) . '.' . $ext;
    file_put_contents(RADAR_UPLOADS . '/' . $nombre, $bytes);
    return 'uploads/' . $nombre;
}

/** Si GD está disponible, reduce imágenes enormes a 1200 px de ancho (mismo formato). */
function reducir_imagen(string $bytes, array $info): ?string
{
    if (!function_exists('imagecreatefromstring') || $info[0] <= 1200 || $info[2] === IMAGETYPE_GIF) {
        return null;
    }
    $src = @imagecreatefromstring($bytes);
    if (!$src) {
        return null;
    }
    $dst = imagescale($src, 1200);
    if (!$dst) {
        return null;
    }
    ob_start();
    match ($info[2]) {
        IMAGETYPE_PNG => imagepng($dst, null, 8),
        IMAGETYPE_WEBP => function_exists('imagewebp') ? imagewebp($dst, null, 82) : imagepng($dst),
        default => imagejpeg($dst, null, 85),
    };
    return ob_get_clean() ?: null;
}

/**
 * Proceso completo a partir de una URL (y/o texto pegado).
 * Devuelve los campos sugeridos para la vista previa + avisos.
 */
function procesar_convocatoria(string $url, string $textoPegado = ''): array
{
    $avisos = [];
    $pagina = ['titulo' => '', 'descripcion' => '', 'organizacion' => '', 'texto' => '', 'imagen' => '', 'pdfs' => []];
    $pdfBytes = null;
    $pdfUrl = '';
    $urlFinal = $url;

    if ($url !== '') {
        try {
            $r = descargar($url);
            $urlFinal = $r['url'];
            if (es_pdf($r)) {
                $pdfBytes = $r['cuerpo'];
                $pdfUrl = $r['url'];
            } else {
                $pagina = analizar_html($r['cuerpo'], $r['url'], $r['tipo']);
                if (mb_strlen($pagina['texto']) < 200 && $textoPegado === '') {
                    $avisos[] = 'La página tiene muy poco texto (puede requerir login o cargarse con JavaScript). Revisa los datos o pega el texto a mano.';
                }
                // Si la página enlaza un PDF de bases, lo descargamos también.
                foreach (array_slice($pagina['pdfs'], 0, 2) as $pdf) {
                    try {
                        $rp = descargar($pdf['url'], MAX_PDF, 40);
                        if (es_pdf($rp)) {
                            $pdfBytes = $rp['cuerpo'];
                            $pdfUrl = $rp['url'];
                            break;
                        }
                    } catch (Throwable $e) {
                        $avisos[] = 'No se pudo descargar el PDF enlazado (' . $pdf['url'] . '): ' . $e->getMessage();
                    }
                }
            }
        } catch (ErrorDescarga $e) {
            $avisos[] = $e->getMessage() . ($textoPegado === '' ? ' Puedes pegar el texto de la convocatoria o rellenar los datos a mano.' : '');
            if ($textoPegado === '') {
                return ['ok' => false, 'campos' => campos_vacios($url), 'avisos' => $avisos, 'origen' => 'error'];
            }
        }
    }

    $textoPdf = $pdfBytes ? texto_pdf($pdfBytes) : '';
    $texto = trim($textoPegado . "\n\n" . $pagina['texto']);

    // Imagen principal guardada en local.
    $imagenLocal = $pagina['imagen'] ? guardar_imagen_remota($pagina['imagen']) : '';

    $origen = 'heuristica';
    $campos = null;
    if (claude_configurado()) {
        try {
            $campos = extraer_con_claude($texto, $urlFinal, $pdfBytes, $textoPdf, $pagina);
            $origen = 'claude';
        } catch (Throwable $e) {
            $avisos[] = 'La IA no pudo procesar la convocatoria: ' . $e->getMessage() . ' Se usó una extracción básica.';
        }
    } else {
        $avisos[] = 'No hay API key de Anthropic configurada: se usó una extracción básica sin IA. Revisa bien los campos.';
    }
    $campos ??= extraer_heuristica($texto . "\n" . $textoPdf, $pagina, $urlFinal);

    $campos['url_original'] = $url !== '' ? $url : $urlFinal;
    $campos['imagen'] = $imagenLocal;
    $campos['url_pdf'] = $pdfUrl;
    if ($campos['enlace_aplicacion'] === '') {
        $campos['enlace_aplicacion'] = $urlFinal;
    }
    return ['ok' => true, 'campos' => $campos, 'avisos' => $avisos, 'origen' => $origen];
}

function campos_vacios(string $url = ''): array
{
    return [
        'titulo' => '', 'organizacion' => '', 'descripcion_corta' => '', 'fecha_limite' => null,
        'zona' => RADAR_TZ, 'requisitos' => [], 'documentos_necesarios' => [], 'monto_o_beneficio' => '',
        'pais_o_ambito' => '', 'enlace_aplicacion' => $url, 'url_original' => $url, 'imagen' => '', 'url_pdf' => '',
    ];
}

/**
 * Extracción básica sin IA: metadatos + búsqueda de la fecha límite junto a palabras clave.
 */
function extraer_heuristica(string $texto, array $pagina, string $url): array
{
    $c = campos_vacios($url);
    $titulo = $pagina['titulo'];
    if ($titulo === '' && preg_match('/^#{1,2}\s+(.+)$/m', $texto, $m)) {
        $titulo = trim(strip_tags($m[1]), " #*_");  // documento Markdown
    }
    $c['titulo'] = $titulo ?: mb_substr(strtok(trim($texto), "\n") ?: '', 0, 150);
    $c['organizacion'] = $pagina['organizacion'] ?: (parse_url($url, PHP_URL_HOST) ?: '');
    $desc = $pagina['descripcion'];
    if ($desc === '') {
        $desc = mb_substr(preg_replace('/\s+/u', ' ', $texto), 0, 300);
    }
    $c['descripcion_corta'] = $desc;
    $c['fecha_limite'] = buscar_fecha_limite($texto);
    return $c;
}

/** Busca una fecha (es/en) cerca de palabras como "plazo", "fecha límite", "deadline". */
function buscar_fecha_limite(string $texto, ?DateTimeImmutable $hoy = null): ?string
{
    $hoy ??= new DateTimeImmutable('now', new DateTimeZone(RADAR_TZ));
    $mesesEs = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7,
        'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];
    $mesesEn = ['january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6, 'july' => 7,
        'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    $reMesEs = implode('|', array_keys($mesesEs));
    $reMesEn = implode('|', array_keys($mesesEn));
    $reHora = '(?:\D{0,25}?(\d{1,2})[:.h](\d{2})\s*(?:h|horas)?)?';

    $patrones = [
        // 15 de enero de 2027 [a las 14:00]
        ['/(\d{1,2})\s+de\s+(' . $reMesEs . ')(?:\s+de(?:l)?\s+(\d{4}))?' . $reHora . '/iu', fn($m) => [$m[3] ?? '', $mesesEs[mb_strtolower($m[2])], $m[1], $m[4] ?? '', $m[5] ?? '']],
        // January 15, 2027 / 15 January 2027
        ['/\b(' . $reMesEn . ')\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})' . $reHora . '/iu', fn($m) => [$m[3], $mesesEn[strtolower($m[1])], $m[2], $m[4] ?? '', $m[5] ?? '']],
        ['/\b(\d{1,2})(?:st|nd|rd|th)?\s+(' . $reMesEn . ')\.?,?\s+(\d{4})' . $reHora . '/iu', fn($m) => [$m[3], $mesesEn[strtolower($m[2])], $m[1], $m[4] ?? '', $m[5] ?? '']],
        // 2027-01-15 [14:00]
        ['/\b(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/', fn($m) => [$m[1], (int)$m[2], $m[3], $m[4] ?? '', $m[5] ?? '']],
        // 15/01/2027 [14:00]
        ['/\b(\d{1,2})[\/.](\d{1,2})[\/.](\d{4})' . $reHora . '/', fn($m) => [$m[3], (int)$m[2], $m[1], $m[4] ?? '', $m[5] ?? '']],
    ];
    $clave = '/(plazo|fecha l[ií]mite|cierre|cierra|hasta el|deadline|due|closes?|closing|submission|solicitudes|inscripci[oó]n|apply by|presentaci[oó]n)/iu';

    $candidatos = [];
    foreach ($patrones as [$re, $fn]) {
        if (!preg_match_all($re, $texto, $todas, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($todas as $mm) {
            $pos = $mm[0][1];
            $m = array_map(fn($x) => is_array($x) ? $x[0] : $x, $mm);
            [$y, $mes, $d, $hh, $mi] = $fn($m);
            $y = $y !== '' ? (int)$y : (int)$hoy->format('Y');
            if (!checkdate((int)$mes, (int)$d, $y)) {
                continue;
            }
            $hora = ($hh !== '' && (int)$hh < 24) ? sprintf('%02d:%02d', (int)$hh, (int)$mi) : '23:59';
            $iso = sprintf('%04d-%02d-%02dT%s:00', $y, $mes, $d, $hora);
            $antes = substr($texto, max(0, $pos - 160), min(160, $pos));
            $puntos = preg_match($clave, $antes) ? 10 : 0;
            $candidatos[] = ['iso' => $iso, 'puntos' => $puntos, 'pos' => $pos];
        }
    }
    if (!$candidatos) {
        return null;
    }
    // Preferimos: cerca de palabra clave, luego fechas futuras, luego la última mencionada.
    $ahora = $hoy->format('Y-m-d\TH:i:s');
    usort($candidatos, function ($a, $b) use ($ahora) {
        $fa = $a['iso'] >= $ahora ? 1 : 0;
        $fb = $b['iso'] >= $ahora ? 1 : 0;
        return [$b['puntos'], $fb, $b['pos']] <=> [$a['puntos'], $fa, $a['pos']];
    });
    return normalizar_fecha($candidatos[0]['iso'], RADAR_TZ);
}
