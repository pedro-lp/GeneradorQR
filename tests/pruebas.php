<?php
// Pruebas de punta a punta: php tests/pruebas.php (usa zbarimg si esta disponible)
$fallos = 0;
$total = 0;
$zbar = trim((string)shell_exec('command -v zbarimg'));

function ejecutar($post, $descargar = false)
{
    $json = json_encode(['post' => $post, 'descargar' => $descargar]);
    return (string)shell_exec('php ' . escapeshellarg(__DIR__ . '/ejecutar.php') . ' ' . escapeshellarg($json) . ' 2>&1');
}

function verificar($nombre, $ok)
{
    global $fallos, $total;
    $total++;
    if (!$ok) {
        $fallos++;
        echo "FALLA: $nombre\n";
    }
}

function pngDe($html)
{
    return preg_match('#src="data:image/png;base64,([^"]+)"#', $html, $m) ? base64_decode($m[1]) : null;
}

function decodificar($png)
{
    global $zbar;
    $tmp = tempnam(sys_get_temp_dir(), 'qr');
    file_put_contents($tmp, $png);
    $r = shell_exec(escapeshellarg($zbar) . ' -q --raw ' . escapeshellarg($tmp) . ' 2>/dev/null');
    unlink($tmp);
    return rtrim((string)$r, "\n");
}

function error($html)
{
    return preg_match('#alert-danger">([^<]*)#', $html, $m) ? html_entity_decode($m[1]) : null;
}

// Contenido valido: tipo => [post, texto esperado en el QR]
$validos = [
    'texto'    => [['texto' => 'Hola mundo'], 'Hola mundo'],
    'url'      => [['url' => 'https://ejemplo.com/a?b=1'], 'https://ejemplo.com/a?b=1'],
    'telefono' => [['telefono' => '+52 (747) 123-4567'], 'tel:+527471234567'],
    'sms'      => [['tel_sms' => '747 123 4567', 'mensaje' => 'Hola'], 'smsto:7471234567:Hola'],
    'email'    => [['email' => 'a@b.com', 'asunto' => 'Hi', 'cuerpo' => 'x y'], 'mailto:a@b.com?subject=Hi&body=x%20y'],
    'vcard'    => [['nombre' => 'Ana; Perez', 'tel_vcard' => '7471234567', 'email_vcard' => 'a@b.com', 'empresa' => 'X'],
                   "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Ana\; Perez\r\nTEL:7471234567\r\nEMAIL:a@b.com\r\nORG:X\r\nEND:VCARD"],
    'wifi'     => [['ssid' => 'Mi;Red', 'wifi_pass' => 'a:b12345', 'seguridad' => 'WPA'], 'WIFI:T:WPA;S:Mi\;Red;P:a\\:b12345;H:false;;'],
];
foreach ($validos as $tipo => [$post, $esperado]) {
    $html = ejecutar($post + ['generar' => '1', 'tipo' => $tipo]);
    $png = pngDe($html);
    verificar("$tipo: genera QR", $png !== null && error($html) === null);
    if ($png !== null && $zbar !== '') {
        verificar("$tipo: contenido del QR", decodificar($png) === $esperado);
    }
}

// Email sin asunto ni cuerpo: no deja parametros vacios
$html = ejecutar(['generar' => '1', 'tipo' => 'email', 'email' => 'a@b.com']);
if ($zbar !== '' && pngDe($html) !== null) {
    verificar('email sin asunto ni cuerpo', decodificar(pngDe($html)) === 'mailto:a@b.com');
}
// Wifi sin contrasena
$html = ejecutar(['generar' => '1', 'tipo' => 'wifi', 'ssid' => 'Red', 'seguridad' => 'nopass', 'wifi_pass' => 'ignorada', 'oculto' => 'on']);
if ($zbar !== '' && pngDe($html) !== null) {
    verificar('wifi nopass oculta', decodificar(pngDe($html)) === 'WIFI:T:nopass;S:Red;H:true;;');
}

// Wifi: largo de la clave segun el estandar (WPA 8-63; WEP 5 o 13 ASCII, 10 o 26 hex)
$claves = [
    'WPA 7 (corta)'        => ['WPA', str_repeat('a', 7), false],
    'WPA 8'                => ['WPA', str_repeat('a', 8), true],
    'WPA 63'               => ['WPA', str_repeat('a', 63), true],
    'WPA 64 (larga)'       => ['WPA', str_repeat('a', 64), false],
    'WEP 4'                => ['WEP', 'abcd', false],
    'WEP 5 ascii'          => ['WEP', 'abcde', true],
    'WEP 13 ascii'         => ['WEP', 'abcdefghijklm', true],
    'WEP 10 hex'           => ['WEP', '0123456789', true],
    'WEP 26 hex'           => ['WEP', 'abcdef0123456789ABCDEF0123', true],
    'WEP 10 no hex'        => ['WEP', 'abcdefghij', false],
    'WEP 6'                => ['WEP', 'abcdef', false],
    'WEP 5 con acento'     => ['WEP', 'caf' . "\u{e9}" . 'x', false],
];
foreach ($claves as $nombre => [$seg, $clave, $ok]) {
    $html = ejecutar(['generar' => '1', 'tipo' => 'wifi', 'ssid' => 'Red', 'seguridad' => $seg, 'wifi_pass' => $clave]);
    verificar("wifi clave $nombre: " . ($ok ? 'acepta' : 'rechaza'), $ok ? (pngDe($html) !== null && error($html) === null) : (pngDe($html) === null && error($html) !== null));
}
$html = ejecutar(['generar' => '1', 'tipo' => 'wifi', 'ssid' => 'Red', 'seguridad' => 'WPA', 'wifi_pass' => 'corta']);
verificar('wifi clave corta: mensaje es', strpos((string)error($html), '8 y 63') !== false);
$html = ejecutar(['generar' => '1', 'tipo' => 'wifi', 'ssid' => 'Red', 'seguridad' => 'WPA', 'wifi_pass' => 'corta', 'lang' => 'en-US,en;q=0.9']);
verificar('wifi clave corta: mensaje en', strpos((string)error($html), 'between 8 and 63') !== false);
$html = ejecutar(['generar' => '1', 'tipo' => 'wifi', 'ssid' => 'Red', 'seguridad' => 'WPA', 'wifi_pass' => 'corta', 'lang' => 'pt-BR,pt;q=0.9']);
verificar('wifi clave corta: mensaje pt', strpos((string)error($html), 'entre 8 e 63') !== false);
$html = ejecutar(['generar' => '1', 'tipo' => 'wifi', 'ssid' => 'Red', 'seguridad' => 'WEP', 'wifi_pass' => 'abcdef']);
verificar('wifi WEP: mensaje menciona 5 o 13', strpos((string)error($html), '5 o 13') !== false);

// Acentos y ene: el QR debe leerse igual (UTF-8 con ECI 26) en todos los lectores
if ($zbar !== '') {
    $html = ejecutar(['generar' => '1', 'tipo' => 'wifi', 'ssid' => "Caf\u{e9} \u{d1}andú", 'seguridad' => 'WPA', 'wifi_pass' => "contrase\u{f1}a-\u{e1}\u{e9}\u{ed}"]);
    verificar('wifi con acentos y ene: contenido UTF-8', pngDe($html) !== null && decodificar(pngDe($html)) === "WIFI:T:WPA;S:Caf\u{e9} \u{d1}and\u{fa};P:contrase\u{f1}a-\u{e1}\u{e9}\u{ed};H:false;;");
    $html = ejecutar(['generar' => '1', 'tipo' => 'texto', 'texto' => "Caf\u{e9} \u{d1}and\u{fa}"]);
    verificar('texto con acentos y ene: contenido UTF-8', pngDe($html) !== null && decodificar(pngDe($html)) === "Caf\u{e9} \u{d1}and\u{fa}");
}

// Entradas invalidas: tipo => post
$invalidos = [
    'texto vacio'        => ['tipo' => 'texto', 'texto' => '   '],
    'url sin esquema'    => ['tipo' => 'url', 'url' => 'ejemplo.com'],
    'url ftp'            => ['tipo' => 'url', 'url' => 'ftp://a.com'],
    'telefono corto'     => ['tipo' => 'telefono', 'telefono' => '12345'],
    'telefono con letras' => ['tipo' => 'telefono', 'telefono' => '747abc4567'],
    'sms telefono malo'  => ['tipo' => 'sms', 'tel_sms' => 'hola', 'mensaje' => 'x'],
    'email malo'         => ['tipo' => 'email', 'email' => 'a@'],
    'vcard sin nombre'   => ['tipo' => 'vcard', 'tel_vcard' => '7471234567'],
    'vcard sin contacto' => ['tipo' => 'vcard', 'nombre' => 'Ana'],
    'vcard tel malo'     => ['tipo' => 'vcard', 'nombre' => 'Ana', 'tel_vcard' => 'x'],
    'vcard email malo'   => ['tipo' => 'vcard', 'nombre' => 'Ana', 'email_vcard' => 'x'],
    'wifi sin ssid'      => ['tipo' => 'wifi', 'wifi_pass' => 'abc'],
    'wifi sin clave'     => ['tipo' => 'wifi', 'ssid' => 'Red', 'seguridad' => 'WPA'],
];
foreach ($invalidos as $nombre => $post) {
    $html = ejecutar($post + ['generar' => '1']);
    verificar("invalido ($nombre): muestra error y no QR", error($html) !== null && pngDe($html) === null);
}
$html = ejecutar(['generar' => '1', 'tipo' => 'texto', 'texto' => str_repeat('a', 3000)]);
verificar('texto demasiado largo: error claro', error($html) !== null && strpos(error($html), 'demasiado largo') !== false);

// Tamano elegido contra el PNG, y descargar contra mostrar
foreach ([5 => 165, 10 => 330, 15 => 495, 20 => 660] as $tam => $px) {
    $post = ['tipo' => 'url', 'url' => 'https://a.com', 'tamano' => (string)$tam];
    $html = ejecutar($post + ['generar' => '1']);
    $png = pngDe($html);
    $dim = $png !== null ? getimagesizefromstring($png) : false;
    verificar("tamano $tam: PNG de {$px}px", $dim !== false && $dim[0] === $px);
    verificar("tamano $tam: la pantalla indica {$px} x {$px}", strpos($html, "$px &times; $px px") !== false);
    verificar("tamano $tam: descargar igual a mostrar", ejecutar($post, true) === $png);
}
$post = ['tipo' => 'wifi', 'ssid' => 'R', 'wifi_pass' => 'clave1234', 'seguridad' => 'WPA'];
verificar('descargar wifi igual a mostrar', ejecutar($post, true) === pngDe(ejecutar($post + ['generar' => '1'])));

// Pagina: sin validacion del navegador en campos ocultos; el resultado se oculta al cambiar datos
$html = ejecutar(['generar' => '1', 'tipo' => 'texto', 'texto' => 'x']);
verificar('formulario con novalidate', strpos($html, '<form method="POST" action="index.php" novalidate>') !== false);
verificar('el QR se oculta al cambiar tipo o datos', strpos($html, "'.qr-result") !== false);
verificar('la imagen no se encoge distinto al tamano elegido', strpos($html, 'max-width: 260px') === false);

// Al cambiar tipo o datos no debe quedar ni QR viejo ni mensaje de error viejo
verificar('el error viejo tambien se oculta al cambiar tipo o datos', strpos($html, "querySelectorAll('.qr-result, .alert-danger')") !== false);

// SEO: titulo, descripcion, idioma, canonical, Open Graph, JSON-LD y archivos para buscadores
verificar('seo: lang es', strpos($html, '<html lang="es">') !== false);
verificar('seo: title descriptivo', strpos($html, '<title>Generador de códigos QR gratis: texto, URL, WiFi, contacto y más</title>') !== false);
verificar('seo: meta description', preg_match('#<meta name="description" content="[^"]{60,}">#u', $html) === 1);
verificar('seo: canonical', strpos($html, '<link rel="canonical" href="https://generadorqr.pedrodev.uk/">') !== false);
verificar('seo: Open Graph', strpos($html, 'property="og:title"') !== false && strpos($html, 'property="og:url" content="https://generadorqr.pedrodev.uk/"') !== false && strpos($html, 'property="og:description"') !== false);
verificar('seo: un solo h1', substr_count($html, '<h1') === 1);
preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $mj);
$ld = json_decode($mj[1] ?? '', true);
verificar('seo: JSON-LD WebApplication gratis en es', is_array($ld) && $ld['@type'] === 'WebApplication' && $ld['url'] === 'https://generadorqr.pedrodev.uk/' && $ld['inLanguage'] === 'es' && (string)$ld['offers']['price'] === '0' && !empty($ld['name']));
$robots = (string)@file_get_contents(__DIR__ . '/../robots.txt');
verificar('seo: robots.txt con Allow y Sitemap', strpos($robots, 'Allow: /') !== false && strpos($robots, 'Sitemap: https://generadorqr.pedrodev.uk/sitemap.xml') !== false);
$sitemap = (string)@file_get_contents(__DIR__ . '/../sitemap.xml');
verificar('seo: sitemap.xml con la pagina principal', strpos($sitemap, '<loc>https://generadorqr.pedrodev.uk/</loc>') !== false && @simplexml_load_string($sitemap) !== false);

echo $fallos === 0 ? "Todas las pruebas pasaron ($total)\n" : "$fallos de $total pruebas fallaron\n";
exit($fallos === 0 ? 0 : 1);
