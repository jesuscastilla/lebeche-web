<?php
// Plantilla de configuración del panel Staff de la web de Lebeche.
//
// 1. Copia este archivo como `config.php` (en esta misma carpeta admin/).
// 2. Rellena STAFF_USUARIO, STAFF_HASH y STAFF_SALT.
//    Para generar el hash, consulta docs/GUIA_NAS_SYNOLOGY_WEB_STATION.md (sección "Panel Staff").
//
// Nota: `config.example.php` SÍ se sube a Git. `config.php` está en `.gitignore`
// para no exponer las credenciales en el repositorio.

define('STAFF_USUARIO', 'lebeche');
define('STAFF_HASH', '');
define('STAFF_SALT', '');
define('STAFF_ITER', 100000);
define('DATA_DIR', __DIR__ . '/../data/');

// ---- Sincronización con el calendario de Nextcloud (web → Nextcloud) ----
// Genera la contraseña de aplicación en Nextcloud con:
//   occ user:auth-tokens:add --password-from-env --name programacion-web-sync lebeche
define('NC_USER', 'lebeche');
define('NC_APP_TOKEN', '');
define('NC_CALENDAR_URL', 'https://nube.corrientelebeche.es/remote.php/dav/calendars/lebeche/programacion-web/');

// ---- Modo mantenimiento (script del NAS que activa/desactiva Nextcloud) ----
// Script: /usr/local/bin/lebeche-mantenimiento.sh  (requiere sudoers NOPASSWD para el usuario web)
define('MANT_SCRIPT', '/usr/local/bin/lebeche-mantenimiento.sh');

// ---- Contraseña adicional del interruptor de mantenimiento ----
// Hash bcrypt de la contraseña (generar con: php -r "echo password_hash('clave', PASSWORD_DEFAULT);")
// Valor de ejemplo: hash de "toor". En producción, pon aquí tu propio hash.
define('MANT_CLAVE_HASH', '$2y$10$8zXtipWsWnJOEBpwNyC5Y.p2sOTNvVh.RdhKynVJVKFseSpOLx2y2');

// ---- Alta de socias (pasarela web → LIBRO DE SOCIES de Nextcloud) ----
// App password de Nextcloud para NC_SOCIAS_USER (p. ej.: occ user:add-app-password lebeche)
define('NC_SOCIAS_BASE', 'https://nube.corrientelebeche.es');
define('NC_SOCIAS_USER', 'lebeche');
define('NC_SOCIAS_APP', '');
define('NC_SOCIAS_PATH', 'remote.php/dav/files/lebeche/C. RAÍZ/Comisión Organización Interna/LIBRO DE SOCIES.xlsx');
define('SMTP_SOCIAS_HOST', 'smtp.dominioabsoluto.net');
define('SMTP_SOCIAS_PORT', 587);
define('SMTP_SOCIAS_USER', 'monderas@corrientelebeche.es');
define('SMTP_SOCIAS_PASS', '');
define('SMTP_SOCIAS_FROM', 'monderas@corrientelebeche.es');
define('SMTP_SOCIAS_AVISO', 'monderas@corrientelebeche.es');
