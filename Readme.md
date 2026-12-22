proyecto creado con la finalidad de administrar de una manera mas facil el acceso a distinto tipo de informacion a través de un QR facil de manejar, realizado en PHP, version web realizada para el acceso desde cualquier lugar con internet

> Sitio en línea: https://generadorqr.pedrodev.uk

Requiere PHP 8.2 o superior con la extensión GD. Instalación: `composer install --no-dev` (usa chillerlan/php-qrcode). El QR se genera en memoria; no se escribe nada en disco.

Pruebas: `php tests/pruebas.php` (usa zbarimg si esta instalado para decodificar los QR).

WiFi: la clave se valida según el estándar (WPA/WPA2/WPA3: 8 a 63 caracteres; WEP: 5 o 13 caracteres ASCII, o 10 o 26 hexadecimales). Si el contenido tiene acentos o ñ, el QR lleva la marca de codificación UTF-8 (ECI 26); el contenido solo ASCII no la lleva. Limitación: no se probó en lectores físicos distintos de zbarimg.
