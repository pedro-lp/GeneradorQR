proyecto creado con la finalidad de administrar de una manera mas facil el acceso a distinto tipo de informacion a través de un QR facil de manejar, realizado en PHP, version web realizada para el acceso desde cualquier lugar con internet

> Sitio en línea: https://generadorqr.pedrodev.uk

Requiere PHP 8.2 o superior con la extensión GD. Instalación: `composer install --no-dev` (usa chillerlan/php-qrcode). El QR se genera en memoria; no se escribe nada en disco.

Pruebas: `php tests/pruebas.php` (usa zbarimg si esta instalado para decodificar los QR).
