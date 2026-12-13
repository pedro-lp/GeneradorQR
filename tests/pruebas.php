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
    'wifi'     => [['ssid' => 'Mi;Red', 'wifi_pass' => 'a:b', 'seguridad' => 'WPA'], 'WIFI:T:WPA;S:Mi\;Red;P:a\\:b;H:false;;'],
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
$post = ['tipo' => 'wifi', 'ssid' => 'R', 'wifi_pass' => 'p', 'seguridad' => 'WPA'];
verificar('descargar wifi igual a mostrar', ejecutar($post, true) === pngDe(ejecutar($post + ['generar' => '1'])));

// Pagina: sin validacion del navegador en campos ocultos; el resultado se oculta al cambiar datos
$html = ejecutar(['generar' => '1', 'tipo' => 'texto', 'texto' => 'x']);
verificar('formulario con novalidate', strpos($html, '<form method="POST" action="index.php" novalidate>') !== false);
verificar('el QR se oculta al cambiar tipo o datos', strpos($html, "querySelector('.qr-result')") !== false);
verificar('la imagen no se encoge distinto al tamano elegido', strpos($html, 'max-width: 260px') === false);

echo $fallos === 0 ? "Todas las pruebas pasaron ($total)\n" : "$fallos de $total pruebas fallaron\n";
exit($fallos === 0 ? 0 : 1);
