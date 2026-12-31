<?php
require __DIR__ . '/vendor/autoload.php';

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QRMarkupSVG;

// Escapa para HTML
function h($v)
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Lee un campo POST como texto limpio
function campo($nombre)
{
    $v = $_POST[$nombre] ?? '';
    return is_string($v) ? trim($v) : '';
}

// Escapa \ ; , : " segun el formato WIFI:
function escaparWifi($v)
{
    return preg_replace('/([\\\;,:"])/', '\\\\$1', $v);
}

// Escapa \ ; , y saltos de linea para VCard
function escaparVcard($v)
{
    $v = str_replace(['\\', ';', ','], ['\\\\', '\;', '\\,'], $v);
    return str_replace(["\r\n", "\r", "\n"], '\\n', $v);
}

// Teléfono valido: digitos, + ( ) - . y espacios, con al menos 7 digitos
function telefonoValido($v)
{
    return preg_match('/^\+?[0-9 ()\-.]+$/', $v) === 1 && strlen(preg_replace('/\D/', '', $v)) >= 7;
}

// Deja solo +, digitos para los esquemas tel: y smsto:
function telefonoLimpio($v)
{
    return preg_replace('/[^0-9+]/', '', $v);
}

// Idioma del aviso de clave WiFi segun el navegador: es (por defecto), en o pt
function idiomaNavegador()
{
    $al = strtolower($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
    if (preg_match('/^\s*(en|pt|es)/', $al, $m)) return $m[1];
    return 'es';
}

// Avisos de largo de clave WiFi en es/en/pt
function mensajeClaveWifi($seg)
{
    $m = [
        'WPA' => [
            'es' => 'La contraseña WPA/WPA2/WPA3 debe tener entre 8 y 63 caracteres.',
            'en' => 'The WPA/WPA2/WPA3 password must be between 8 and 63 characters.',
            'pt' => 'A senha WPA/WPA2/WPA3 deve ter entre 8 e 63 caracteres.',
        ],
        'WEP' => [
            'es' => 'La clave WEP debe tener 5 o 13 caracteres ASCII, o 10 o 26 caracteres hexadecimales.',
            'en' => 'The WEP key must be 5 or 13 ASCII characters, or 10 or 26 hexadecimal characters.',
            'pt' => 'A chave WEP deve ter 5 ou 13 caracteres ASCII, ou 10 ou 26 caracteres hexadecimais.',
        ],
    ];
    return $m[$seg][idiomaNavegador()];
}

// Largo de clave segun el estandar: WPA 8-63; WEP 5/13 ASCII o 10/26 hex
function claveWifiValida($seg, $pass)
{
    if ($seg === 'WPA') {
        $n = mb_strlen($pass, 'UTF-8');
        return $n >= 8 && $n <= 63;
    }
    $n = strlen($pass);
    if (preg_match('/^[\x20-\x7E]+$/', $pass) !== 1) return false;
    if ($n === 5 || $n === 13) return true;
    return ($n === 10 || $n === 26) && ctype_xdigit($pass);
}

// Arma el contenido del QR; devuelve [contenido, error]
function construirContenido($tipo)
{
    switch ($tipo) {
        case 'texto':
            $texto = campo('texto');
            if ($texto === '') return [null, 'Escribe el texto.'];
            return [$texto, null];
        case 'url':
            $url = campo('url');
            if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                return [null, 'Escribe una URL válida que empiece con http:// o https://.'];
            }
            return [$url, null];
        case 'telefono':
            $tel = campo('telefono');
            if (!telefonoValido($tel)) return [null, 'Escribe un número de teléfono válido.'];
            return ['tel:' . telefonoLimpio($tel), null];
        case 'sms':
            $tel = campo('tel_sms');
            if (!telefonoValido($tel)) return [null, 'Escribe un número de teléfono válido para el SMS.'];
            return ['smsto:' . telefonoLimpio($tel) . ':' . campo('mensaje'), null];
        case 'email':
            $email = campo('email');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [null, 'Escribe un correo electrónico válido.'];
            $partes = [];
            if (campo('asunto') !== '') $partes[] = 'subject=' . rawurlencode(campo('asunto'));
            if (campo('cuerpo') !== '') $partes[] = 'body=' . rawurlencode(campo('cuerpo'));
            return ['mailto:' . $email . ($partes ? '?' . implode('&', $partes) : ''), null];
        case 'vcard':
            $nombre = campo('nombre');
            $tel = campo('tel_vcard');
            $email = campo('email_vcard');
            if ($nombre === '') return [null, 'Escribe el nombre del contacto.'];
            if ($tel === '' && $email === '') return [null, 'Escribe al menos un teléfono o un correo.'];
            if ($tel !== '' && !telefonoValido($tel)) return [null, 'El teléfono del contacto no es válido.'];
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return [null, 'El correo del contacto no es válido.'];
            $v = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:" . escaparVcard($nombre) . "\r\n";
            if ($tel !== '') $v .= 'TEL:' . escaparVcard($tel) . "\r\n";
            if ($email !== '') $v .= 'EMAIL:' . escaparVcard($email) . "\r\n";
            if (campo('empresa') !== '') $v .= 'ORG:' . escaparVcard(campo('empresa')) . "\r\n";
            return [$v . 'END:VCARD', null];
        case 'wifi':
            $ssid = campo('ssid');
            $seg = campo('seguridad');
            if (!in_array($seg, ['WPA', 'WEP', 'nopass'], true)) $seg = 'WPA';
            $pass = campo('wifi_pass');
            if ($ssid === '') return [null, 'Escribe el nombre de la red (SSID).'];
            if ($seg !== 'nopass' && $pass === '') return [null, 'Escribe la contraseña de la red.'];
            if ($seg !== 'nopass' && !claveWifiValida($seg, $pass)) return [null, mensajeClaveWifi($seg)];
            $c = 'WIFI:T:' . $seg . ';S:' . escaparWifi($ssid) . ';';
            if ($seg !== 'nopass') $c .= 'P:' . escaparWifi($pass) . ';';
            $c .= 'H:' . (isset($_POST['oculto']) ? 'true' : 'false') . ';;';
            return [$c, null];
    }
    return [null, 'Tipo de QR no válido.'];
}

// Genera el QR en memoria; devuelve data URI (o PNG binario si $binario)
function generarSVG($contenido)
{
    $opciones = new QROptions([
        'eccLevel'      => EccLevel::H,
        'quietzoneSize' => 4,
        'outputInterface' => QRMarkupSVG::class,
        'outputBase64' => false,
        'svgViewBoxSize' => 0,
    ]);
    if (preg_match('/^[\x00-\x7F]*$/', $contenido) === 1) return (new QRCode($opciones))->render($contenido);
    $qr = new QRCode($opciones);
    $qr->addEciSegment(26, $contenido);
    return $qr->render();
}

function generarQR($contenido, $tam, $binario)
{
    $opciones = new QROptions([
        'eccLevel'      => EccLevel::H,
        'scale'         => $tam,
        'quietzoneSize' => 4,
        'outputInterface' => QRGdImagePNG::class,
        'outputBase64'  => !$binario,
    ]);
    // Con acentos o ñ se fuerza UTF-8 (ECI 26) para que todos los lectores lo lean igual; el ASCII va sin ECI
    if (preg_match('/^[\x00-\x7F]*$/', $contenido) === 1) return (new QRCode($opciones))->render($contenido);
    $qr = new QRCode($opciones);
    $qr->addEciSegment(26, $contenido);
    return $qr->render();
}

$tipos = ['texto', 'url', 'telefono', 'sms', 'email', 'vcard', 'wifi'];
$qrGenerado = null;
$error = null;
$tipoActual = 'texto';
$tamActual = 10;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['generar']) || isset($_GET['descargar']))) {
    $tipoActual = in_array($_POST['tipo'] ?? '', $tipos, true) ? $_POST['tipo'] : 'texto';
    $tam = (int)($_POST['tamano'] ?? 10);
    $tamActual = in_array($tam, [5, 10, 15, 20, 30], true) ? $tam : 10;
    [$contenido, $error] = construirContenido($tipoActual);
    if ($error === null && $contenido !== null) {
        try {
            if (isset($_GET['descargar']) && ($_POST['tamano'] ?? '') === 'svg') {
                $svg = generarSVG($contenido);
                header('Content-Type: image/svg+xml');
                header('Content-Disposition: attachment; filename="qr-' . $tipoActual . '.svg"');
                header('Cache-Control: no-store');
                echo $svg;
                exit;
            }
            if (isset($_GET['descargar'])) {
                $png = generarQR($contenido, $tamActual, true);
                header('Content-Type: image/png');
                header('Content-Disposition: attachment; filename="qr-' . $tipoActual . '.png"');
                header('Content-Length: ' . strlen($png));
                header('Cache-Control: no-store');
                echo $png;
                exit;
            }
            $qrGenerado = generarQR($contenido, $tamActual, false);
        } catch (Throwable $e) {
            $error = 'No se pudo generar el QR (el contenido puede ser demasiado largo).';
        }
    }
}
$dimQR = null;
if ($qrGenerado) {
    $info = getimagesizefromstring(base64_decode(substr($qrGenerado, strpos($qrGenerado, ',') + 1)));
    if ($info !== false) $dimQR = $info[0] . ' &times; ' . $info[1] . ' px';
}
$ocultoMarcado = isset($_POST['oculto']);
$segActual = $_POST['seguridad'] ?? 'WPA';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Generador de códigos QR gratis: texto, URL, WiFi, contacto y más</title>
    <meta name="description" content="Genera códigos QR gratis en línea: texto, enlaces web, teléfono, SMS, correo, contacto (VCard) y WiFi. Elige el tamaño y descarga la imagen PNG sin registrarte.">
    <link rel="canonical" href="https://generadorqr.pedrodev.uk/">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="es_MX">
    <meta property="og:site_name" content="Generador de códigos QR">
    <meta property="og:title" content="Generador de códigos QR gratis: texto, URL, WiFi, contacto y más">
    <meta property="og:description" content="Genera códigos QR gratis en línea: texto, enlaces web, teléfono, SMS, correo, contacto (VCard) y WiFi. Descarga la imagen PNG.">
    <meta property="og:url" content="https://generadorqr.pedrodev.uk/">
    <script type="application/ld+json">
    {
        "@context": "https://schema.org",
        "@type": "WebApplication",
        "name": "Generador de códigos QR",
        "url": "https://generadorqr.pedrodev.uk/",
        "description": "Genera códigos QR gratis de texto, URL, teléfono, SMS, correo, contacto y WiFi, y descárgalos en PNG.",
        "applicationCategory": "UtilitiesApplication",
        "operatingSystem": "Cualquiera (navegador web)",
        "inLanguage": "es",
        "offers": { "@type": "Offer", "price": "0", "priceCurrency": "MXN" }
    }
    </script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
          integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <style>
        body { background: linear-gradient(135deg, #e0f7fa, #e8f5e9); min-height: 100vh; }
        .card { border-radius: 16px; box-shadow: 0 4px 24px rgba(0,0,0,.10); }
        .tipo-btn {
            cursor: pointer; border-radius: 12px; padding: 18px 10px;
            transition: all .15s; text-align: center; border: 2px solid #dee2e6;
            background: #fff;
        }
        .tipo-btn:hover  { border-color: #17a2b8; background: #e0f7fa; }
        .tipo-btn.active { border-color: #17a2b8; background: #17a2b8; color: #fff; }
        .tipo-btn .icono { font-size: 2rem; display: block; }
        .qr-result img   { max-width: 100%; border-radius: 12px; box-shadow: 0 2px 12px rgba(0,0,0,.15); }
        footer { background: #000; color: #fff; padding: 12px 24px; text-align: center; font-size: 14px; }
        .form-section { display: none; }
        .form-section.activo { display: block; }
    </style>
</head>
<body>

<nav class="navbar navbar-dark bg-info" data-bs-theme="dark">
    <div class="container-fluid">
        <h1 class="navbar-brand fw-bold mb-0">&#x25A3; Generador de Códigos QR</h1>
    </div>
</nav>

<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-12 col-lg-9">

            <!-- Selector de tipo -->
            <div class="card mb-4">
                <div class="card-body">
                    <h5 class="card-title text-center mb-3">¿Qué tipo de QR deseas generar?</h5>
                    <div class="row text-center" id="selector-tipos">
                        <?php
                        $etiquetas = [
                            'texto' => ['📝', 'Texto'], 'url' => ['🔗', 'URL / Link'], 'telefono' => ['📞', 'Teléfono'],
                            'sms' => ['💬', 'SMS'], 'email' => ['📧', 'Email'], 'vcard' => ['👤', 'Contacto'], 'wifi' => ['📶', 'WiFi'],
                        ];
                        foreach ($etiquetas as $clave => $et): ?>
                        <div class="col-6 col-sm-4 col-md-3 mb-3">
                            <div class="tipo-btn <?= $tipoActual === $clave ? 'active' : '' ?>" data-tipo="<?= h($clave) ?>">
                                <span class="icono"><?= $et[0] ?></span><?= h($et[1]) ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Formulario -->
            <div class="card mb-4">
                <div class="card-body">
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= h($error) ?></div>
                    <?php endif; ?>

                    <form method="POST" action="index.php" novalidate>
                        <input type="hidden" name="tipo" id="tipo-hidden" value="<?= h($tipoActual) ?>">

                        <!-- TEXTO -->
                        <div class="form-section <?= $tipoActual === 'texto' ? 'activo' : '' ?>" id="form-texto">
                            <h6 class="text-info mb-3">📝 Texto libre</h6>
                            <div class="mb-3">
                                <label class="form-label">Texto</label>
                                <textarea class="form-control" name="texto" rows="3"
                                    placeholder="Escribe cualquier texto..."><?= h($_POST['texto'] ?? '') ?></textarea>
                            </div>
                        </div>

                        <!-- URL -->
                        <div class="form-section <?= $tipoActual === 'url' ? 'activo' : '' ?>" id="form-url">
                            <h6 class="text-info mb-3">🔗 URL / Link</h6>
                            <div class="mb-3">
                                <label class="form-label">Dirección web</label>
                                <input class="form-control" type="url" name="url"
                                    placeholder="https://ejemplo.com"
                                    value="<?= h($_POST['url'] ?? '') ?>">
                            </div>
                        </div>

                        <!-- TELÉFONO -->
                        <div class="form-section <?= $tipoActual === 'telefono' ? 'activo' : '' ?>" id="form-telefono">
                            <h6 class="text-info mb-3">📞 Teléfono</h6>
                            <div class="mb-3">
                                <label class="form-label">Número de teléfono</label>
                                <input class="form-control" type="tel" name="telefono"
                                    placeholder="(747) 123-4567"
                                    value="<?= h($_POST['telefono'] ?? '') ?>">
                            </div>
                        </div>

                        <!-- SMS -->
                        <div class="form-section <?= $tipoActual === 'sms' ? 'activo' : '' ?>" id="form-sms">
                            <h6 class="text-info mb-3">💬 SMS</h6>
                            <div class="mb-3">
                                <label class="form-label">Número de teléfono</label>
                                <input class="form-control" type="tel" name="tel_sms"
                                    placeholder="(747) 123-4567"
                                    value="<?= h($_POST['tel_sms'] ?? '') ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Mensaje</label>
                                <textarea class="form-control" name="mensaje" rows="2"
                                    placeholder="Escribe el mensaje..."><?= h($_POST['mensaje'] ?? '') ?></textarea>
                            </div>
                        </div>

                        <!-- EMAIL -->
                        <div class="form-section <?= $tipoActual === 'email' ? 'activo' : '' ?>" id="form-email">
                            <h6 class="text-info mb-3">📧 Email</h6>
                            <div class="mb-3">
                                <label class="form-label">Correo electrónico</label>
                                <input class="form-control" type="email" name="email"
                                    placeholder="ejemplo@correo.com"
                                    value="<?= h($_POST['email'] ?? '') ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Asunto</label>
                                <input class="form-control" type="text" name="asunto"
                                    placeholder="Asunto del correo"
                                    value="<?= h($_POST['asunto'] ?? '') ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Cuerpo del mensaje</label>
                                <textarea class="form-control" name="cuerpo" rows="2"
                                    placeholder="Contenido del correo..."><?= h($_POST['cuerpo'] ?? '') ?></textarea>
                            </div>
                        </div>

                        <!-- VCARD -->
                        <div class="form-section <?= $tipoActual === 'vcard' ? 'activo' : '' ?>" id="form-vcard">
                            <h6 class="text-info mb-3">👤 Contacto (VCard)</h6>
                            <div class="row g-3">
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Nombre completo</label>
                                    <input class="form-control" type="text" name="nombre"
                                        placeholder="Pedro López"
                                        value="<?= h($_POST['nombre'] ?? '') ?>">
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Teléfono</label>
                                    <input class="form-control" type="tel" name="tel_vcard"
                                        placeholder="(747) 123-4567"
                                        value="<?= h($_POST['tel_vcard'] ?? '') ?>">
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Correo electrónico</label>
                                    <input class="form-control" type="email" name="email_vcard"
                                        placeholder="ejemplo@correo.com"
                                        value="<?= h($_POST['email_vcard'] ?? '') ?>">
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Empresa <small class="text-muted">(opcional)</small></label>
                                    <input class="form-control" type="text" name="empresa"
                                        placeholder="Nombre de la empresa"
                                        value="<?= h($_POST['empresa'] ?? '') ?>">
                                </div>
                            </div>
                        </div>

                        <!-- WIFI -->
                        <div class="form-section <?= $tipoActual === 'wifi' ? 'activo' : '' ?>" id="form-wifi">
                            <h6 class="text-info mb-3">📶 WiFi</h6>
                            <div class="row g-3">
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Nombre de la red (SSID)</label>
                                    <input class="form-control" type="text" name="ssid"
                                        placeholder="MiRedWiFi"
                                        value="<?= h($_POST['ssid'] ?? '') ?>">
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Contraseña</label>
                                    <input class="form-control" type="text" name="wifi_pass"
                                        placeholder="Contraseña" autocomplete="off"
                                        value="<?= h($_POST['wifi_pass'] ?? '') ?>">
                                </div>
                                <div class="col-12 col-md-6">
                                    <label class="form-label">Tipo de seguridad</label>
                                    <select class="form-select" name="seguridad">
                                        <option value="WPA"    <?= $segActual === 'WPA'    ? 'selected' : '' ?>>WPA / WPA2</option>
                                        <option value="WEP"    <?= $segActual === 'WEP'    ? 'selected' : '' ?>>WEP</option>
                                        <option value="nopass" <?= $segActual === 'nopass' ? 'selected' : '' ?>>Sin contraseña</option>
                                    </select>
                                </div>
                                <div class="col-12 col-md-6 d-flex align-items-end">
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" name="oculto" id="oculto"
                                            <?= $ocultoMarcado ? 'checked' : '' ?>>
                                        <label class="form-check-label" for="oculto">Red oculta</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <hr>
                        <div class="row g-3 align-items-end justify-content-center">
                            <div class="col-12 col-sm-5 col-md-4">
                                <label class="form-label">Tamaño de la imagen</label>
                                <select class="form-select" name="tamano">
                                    <option value="5"  <?= $tamActual === 5  ? 'selected' : '' ?>>Pequeño (5 px/módulo)</option>
                                    <option value="10" <?= $tamActual === 10 ? 'selected' : '' ?>>Mediano (10 px/módulo)</option>
                                    <option value="15" <?= $tamActual === 15 ? 'selected' : '' ?>>Grande (15 px/módulo)</option>
                                    <option value="20" <?= $tamActual === 20 ? 'selected' : '' ?>>Extra grande (20 px/módulo)</option>
                                    <option value="30" <?= $tamActual === 30 ? 'selected' : '' ?>>Redes sociales (≈1000 px)</option>
                                    <option value="svg">Lona o impresión grande (SVG vectorial, sin perder calidad)</option>
                                </select>
                            </div>
                            <div class="col-12 col-sm-5 col-md-4 text-center">
                                <button type="submit" name="generar" class="btn btn-info btn-lg w-100">
                                    Generar QR
                                </button>
                            </div>
                        </div>

                        <?php if ($qrGenerado): ?>
                        <div class="text-center mt-4 qr-result">
                            <h5 class="text-success mb-3">✅ ¡QR generado!</h5>
                            <img src="<?= h($qrGenerado) ?>" alt="Código QR generado">
                            <?php if ($dimQR): ?><div class="text-muted small mt-2"><?= $dimQR ?></div><?php endif; ?>
                            <div class="mt-3">
                                <button type="submit" formaction="index.php?descargar" class="btn btn-success">
                                    Descargar QR
                                </button>
                            </div>
                        </div>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

        </div>
    </div>
</div>

<footer>
    <p>Pedro Alberto Lopez Pacheco</p>
</footer>

<script>
    document.querySelectorAll('.tipo-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var tipo = this.dataset.tipo;
            document.querySelectorAll('.tipo-btn').forEach(function(b) { b.classList.remove('active'); });
            this.classList.add('active');
            document.getElementById('tipo-hidden').value = tipo;
            document.querySelectorAll('.form-section').forEach(function(f) { f.classList.remove('activo'); });
            document.getElementById('form-' + tipo).classList.add('activo');
        });
    });
    // El QR mostrado y el error viejo dejan de valer al cambiar tipo o datos: se ocultan (Descargar no baja otro distinto)
    function ocultarResultado() {
        document.querySelectorAll('.qr-result, .alert-danger').forEach(function(r) { r.style.display = 'none'; });
    }
    document.querySelectorAll('.tipo-btn').forEach(function(b) { b.addEventListener('click', ocultarResultado); });
    document.querySelector('form').addEventListener('input', ocultarResultado);
    document.querySelector('form').addEventListener('change', ocultarResultado);
    // Sin contraseña: el campo se desactiva para que no parezca que se usa
    var segSelect = document.querySelector('select[name="seguridad"]');
    function ajustarClaveWifi() {
        document.querySelector('input[name="wifi_pass"]').disabled = (segSelect.value === 'nopass');
    }
    segSelect.addEventListener('change', ajustarClaveWifi);
    ajustarClaveWifi();
</script>
</body>
</html>
