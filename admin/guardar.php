<?php
require_once __DIR__ . '/config.php';
session_start();

if (empty($_SESSION['lebeche_staff'])) {
  http_response_code(401);
  echo 'No autorizado';
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo 'Método no permitido';
  exit;
}

if (empty($_POST['csrf']) || empty($_SESSION['lebeche_csrf']) || !hash_equals($_SESSION['lebeche_csrf'], (string)$_POST['csrf'])) {
  http_response_code(403);
  echo 'Token inválido';
  exit;
}

$tipos = ['programacion', 'noticias', 'apps', 'datos', 'contenido', 'mantenimiento'];
$tipo = isset($_POST['tipo']) ? (string)$_POST['tipo'] : '';
if (!in_array($tipo, $tipos, true)) {
  http_response_code(400);
  echo 'Tipo no válido';
  exit;
}

$data = isset($_POST['data']) ? (string)$_POST['data'] : '';
$decoded = json_decode($data, true);
if (json_last_error() !== JSON_ERROR_NONE) {
  http_response_code(400);
  echo 'JSON no válido';
  exit;
}

function lebeche_error($codigo, $texto) {
  http_response_code($codigo);
  echo $texto;
  exit;
}

function lebeche_log($texto) {
  $dir = defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data/');
  @file_put_contents($dir . 'sync.log', date('c') . ' ' . $texto . "\n", FILE_APPEND);
}

// Mantenimiento: además de la sesión del panel, exige una segunda contraseña.
if ($tipo === 'mantenimiento') {
  $clave = isset($_POST['clave_mant']) ? (string)$_POST['clave_mant'] : '';
  if (!defined('MANT_CLAVE_HASH') || $clave === '' || !password_verify($clave, MANT_CLAVE_HASH)) {
    lebeche_error(403, 'Clave de mantenimiento incorrecta');
  }
}

if ($tipo === 'noticias' && is_array($decoded)) {
    foreach ($decoded as $i => $n) {
        if (empty($n['fecha'])) lebeche_error(400, 'No se guardó: la noticia ' . ($i + 1) . ' no tiene fecha.');
        if (isset($n['texto']) && mb_strlen($n['texto']) > 600) lebeche_error(400, 'No se guardó: la noticia ' . ($i + 1) . ' supera los 600 caracteres.');
    }
}
if ($tipo === 'programacion' && is_array($decoded) && !empty($decoded['proximos'])) {
    foreach ($decoded['proximos'] as $i => $e) {
        if (empty($e['fecha'])) lebeche_error(400, 'No se guardó: el evento ' . ($i + 1) . ' no tiene fecha.');
        if (isset($e['texto']) && mb_strlen($e['texto']) > 300) lebeche_error(400, 'No se guardó: el evento ' . ($i + 1) . ' supera los 300 caracteres.');
        if (isset($e['titulo']) && mb_strlen($e['titulo']) > 140) lebeche_error(400, 'No se guardó: el evento ' . ($i + 1) . ' tiene un título demasiado largo.');
    }
}
if ($tipo === 'apps' && is_array($decoded)) {
    foreach ($decoded as $i => $a) {
        if (isset($a['descripcion']) && mb_strlen($a['descripcion']) > 300) lebeche_error(400, 'No se guardó: el proyecto ' . ($i + 1) . ' supera los 300 caracteres.');
        if (isset($a['boton']) && mb_strlen($a['boton']) > 60) lebeche_error(400, 'No se guardó: el texto del botón del proyecto ' . ($i + 1) . ' es demasiado largo.');
        if (isset($a['aviso']) && mb_strlen($a['aviso']) > 60) lebeche_error(400, 'No se guardó: el aviso del proyecto ' . ($i + 1) . ' es demasiado largo.');
    }
}
if ($tipo === 'contenido' && is_array($decoded)) {
    $secc = isset($decoded['secciones']) && is_array($decoded['secciones']) ? $decoded['secciones'] : [];
    $permitidas = ['asociacion', 'programacion', 'noticias', 'apps', 'barrioteca', 'ubicacion', 'contacto'];
    $visibles = isset($secc['visibles']) && is_array($secc['visibles']) ? $secc['visibles'] : $permitidas;
    foreach ($visibles as $v) {
        if (!in_array($v, $permitidas, true)) lebeche_error(400, 'No se guardó: sección visible desconocida.');
    }
    $extras = isset($secc['extras']) && is_array($secc['extras']) ? $secc['extras'] : [];
    if (count($extras) > 12) lebeche_error(400, 'No se guardó: demasiadas secciones extra (máximo 12).');
    foreach ($extras as $i => $ex) {
        if (isset($ex['titulo']) && mb_strlen($ex['titulo']) > 140) lebeche_error(400, 'No se guardó: la sección extra ' . ($i + 1) . ' tiene un título demasiado largo.');
        if (isset($ex['etiqueta']) && mb_strlen($ex['etiqueta']) > 60) lebeche_error(400, 'No se guardó: la etiqueta de la sección extra ' . ($i + 1) . ' es demasiado larga.');
        if (isset($ex['intro']) && mb_strlen($ex['intro']) > 600) lebeche_error(400, 'No se guardó: la sección extra ' . ($i + 1) . ' supera los 600 caracteres.');
    }
}

if (!is_dir(DATA_DIR)) {
  @mkdir(DATA_DIR, 0775, true);
}

$archivo = DATA_DIR . $tipo . '.json';
$tmp = $archivo . '.tmp';
$json = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
  lebeche_error(500, 'No se pudo escribir (revisa los permisos de la carpeta data/)');
}

if (!@rename($tmp, $archivo)) {
  lebeche_error(500, 'No se pudo guardar el archivo');
}

// ---- Acciones tras guardar ----

// Programación → limpiar eventos vencidos antes de sincronizar
if ($tipo === 'programacion') {
    try {
        require_once __DIR__ . '/inc/limpieza.php';
        $limp = lebeche_limpiar_vencidos();
        if (!empty($limp['borrados'])) {
            lebeche_log('limpieza programacion: ' . json_encode($limp, JSON_UNESCAPED_UNICODE));
        }
    } catch (Throwable $e) {
        lebeche_log('limpieza programacion ERROR: ' . $e->getMessage());
    }
}

// Programación → sincronizar con el calendario de Nextcloud (web → Nextcloud)
if ($tipo === 'programacion' && defined('NC_APP_TOKEN') && NC_APP_TOKEN !== '') {
  try {
    require_once __DIR__ . '/inc/sync_calendario.php';
    $res = lebeche_sync_calendario();
    lebeche_log('sync programacion: ' . $res);
  } catch (Throwable $e) {
    lebeche_log('sync programacion ERROR: ' . $e->getMessage());
  }
}

// Mantenimiento → activar/desactivar el modo mantenimiento de Nextcloud
if ($tipo === 'mantenimiento' && defined('MANT_SCRIPT') && MANT_SCRIPT !== '') {
  $activo = !empty($decoded['activo']);
  $msg = isset($decoded['mensaje']) ? (string)$decoded['mensaje'] : '';
  $cmd = 'sudo -n ' . escapeshellarg(MANT_SCRIPT) . ' ' . ($activo ? 'on' : 'off') . ' ' . escapeshellarg($msg) . ' 2>&1';
  $out = @shell_exec($cmd);
  lebeche_log('mantenimiento ' . ($activo ? 'on' : 'off') . ' → ' . trim((string)$out));
}

echo 'ok';

