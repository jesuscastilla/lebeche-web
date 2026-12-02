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
