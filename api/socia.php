<?php
/**
 * socia.php — pasarela pública «Hazte socia».
 * Recibe el formulario de la web, valida, comprueba duplicados y añade la fila
 * al LIBRO DE SOCIES de Nextcloud por WebDAV (escritura con If-Match + reintentos).
 * Nunca responde con datos internos; los errores van al log.
 */

require_once __DIR__ . '/lib/xlsx.php';
require_once __DIR__ . '/../admin/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// ---- Configuración esperada (admin/config.php) ----
// NC_SOCIAS_BASE, NC_SOCIAS_USER, NC_SOCIAS_APP, NC_SOCIAS_PATH (ruta sin codificar)
// SMTP_SOCIAS_HOST, SMTP_SOCIAS_PORT, SMTP_SOCIAS_USER, SMTP_SOCIAS_PASS,
// SMTP_SOCIAS_FROM, SMTP_SOCIAS_AVISO

function socia_responder($codigo, $datos) {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}
function socia_error($codigo, $texto) {
    socia_responder($codigo, ['ok' => false, 'error' => $texto]);
}
function socia_log($texto) {
    $dir = defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data/');
    @file_put_contents($dir . 'altas_socias.jsonl', json_encode($texto, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}
function socia_limpiar($s) {
    return preg_replace('/\s+/u', ' ', trim((string)$s));
}
function socia_quitar_tildes($s) {
    $map = ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n',
            'Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ü'=>'U','Ñ'=>'N','ç'=>'c','Ç'=>'C'];
    return strtr($s, $map);
}
/** Iniciales de cada palabra de nombre + apellidos (A-Z, mayúsculas). */
function socia_iniciales($nombre, $apellidos) {
    $s = socia_quitar_tildes($nombre . ' ' . $apellidos);
    $s = strtoupper(preg_replace('/[^A-Z ]/', '', $s));
    $palabras = preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY);
    $out = '';
    foreach ($palabras as $p) { $out .= $p[0]; }
    return $out;
}
/** Teléfono: solo dígitos, últimos 9. Devuelve '' si no es válido. */
function socia_telefono($t) {
    if (!preg_match('/^[0-9+ ]+$/', $t)) return '';
    $d = preg_replace('/\D/', '', $t);
    if (strlen($d) < 9 || strlen($d) > 15) return '';
    return substr($d, -9);
}

// ---- Límite de intentos por IP (data/altas_rate.json) ----
function socia_limite($ip) {
    $dir = defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data/');
    $archivo = $dir . 'altas_rate.json';
    $ahora = time();
    $datos = [];
    if (is_file($archivo)) {
        $datos = json_decode((string)@file_get_contents($archivo), true);
        if (!is_array($datos)) $datos = [];
    }
    $lista = isset($datos[$ip]) && is_array($datos[$ip]) ? $datos[$ip] : [];
    $lista = array_values(array_filter($lista, function ($t) use ($ahora) { return $t > $ahora - 3600; }));
    if (count($lista) >= 6) {
        @file_put_contents($archivo, json_encode($datos), LOCK_EX);
        return false;
    }
    $lista[] = $ahora;
    $datos[$ip] = $lista;
    @file_put_contents($archivo, json_encode($datos), LOCK_EX);
    return true;
}

// ---- WebDAV (curl con respaldo por streams) ----
function socia_dav_curl($metodo, $url, $cabeceras, $cuerpo) {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $cabeceras,
        CURLOPT_USERPWD => NC_SOCIAS_USER . ':' . NC_SOCIAS_APP,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_SSL_VERIFYPEER => true,
    ];
    if ($cuerpo !== null) $opts[CURLOPT_POSTFIELDS] = $cuerpo;
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    if ($res === false) {
        $err = curl_error($ch);
        curl_close($ch);
        return ['codigo' => 0, 'etag' => '', 'cuerpo' => '', 'error' => $err];
    }
    $tamCab = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $cab = substr($res, 0, $tamCab);
    $cuerpo2 = substr($res, $tamCab);
    preg_match('/^HTTP\/\S+\s+(\d+)/', $cab, $m);
    $etag = '';
    if (preg_match('/^ETag:\s*(.+)$/mi', $cab, $e)) $etag = trim($e[1]);
    return ['codigo' => $m ? (int)$m[1] : 0, 'etag' => $etag, 'cuerpo' => $cuerpo2, 'error' => ''];
}
function socia_dav_stream($metodo, $url, $cabeceras, $cuerpo) {
    $auth = base64_encode(NC_SOCIAS_USER . ':' . NC_SOCIAS_APP);
    array_unshift($cabeceras, 'Authorization: Basic ' . $auth);
    $ctx = stream_context_create([
        'http' => [
            'method' => $metodo,
            'header' => implode("\r\n", $cabeceras),
            'content' => ($cuerpo === null) ? '' : $cuerpo,
            'timeout' => 60,
            'ignore_errors' => true,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $cuerpo2 = @file_get_contents($url, false, $ctx);
    $codigo = 0;
    $etag = '';
    $cab = isset($http_response_header) ? $http_response_header : [];
    foreach ($cab as $linea) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $linea, $m)) $codigo = (int)$m[1];
        if (preg_match('/^ETag:\s*(.+)$/i', trim($linea), $e)) $etag = trim($e[1]);
    }
    return ['codigo' => $codigo, 'etag' => $etag, 'cuerpo' => $cuerpo2 === false ? '' : $cuerpo2, 'error' => ''];
}
function socia_dav($metodo, $url, $cabeceras, $cuerpo) {
    return function_exists('curl_init') ? socia_dav_curl($metodo, $url, $cabeceras, $cuerpo) : socia_dav_stream($metodo, $url, $cabeceras, $cuerpo);
}
function socia_url_libro() {
    $base = rtrim(NC_SOCIAS_BASE, '/');
    $segmentos = array_map('rawurlencode', explode('/', NC_SOCIAS_PATH));
    return $base . '/' . implode('/', $segmentos);
}

// ---- Correo (SMTP directo con STARTTLS; sin librerías) ----
function smtp_socias_enviar($para, $asunto, $cuerpo) {
    if (!defined('SMTP_SOCIAS_HOST') || SMTP_SOCIAS_HOST === '') return 'SMTP no configurado';
    $fp = @fsockopen(SMTP_SOCIAS_HOST, SMTP_SOCIAS_PORT, $errno, $errstr, 15);
    if (!$fp) return 'no conexion: ' . $errstr;
    stream_set_timeout($fp, 25);
    $leer = function () use ($fp) {
        $out = '';
        while ($l = fgets($fp, 515)) { $out .= $l; if (isset($l[3]) && $l[3] === ' ') break; }
        return $out;
    };
    $decir = function ($l) use ($fp) { fwrite($fp, $l . "\r\n"); };
    $fallo = function ($msg) use ($fp) { fclose($fp); return $msg; };
    if (substr($leer(), 0, 3) !== '220') return $fallo('no 220');
    $decir('EHLO corrientelebeche.es'); $leer();
    $decir('STARTTLS');
    if (substr($leer(), 0, 3) !== '220') return $fallo('no STARTTLS');
    if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return $fallo('no TLS');
    $decir('EHLO corrientelebeche.es'); $leer();
    $decir('AUTH LOGIN');
    if (substr($leer(), 0, 3) !== '334') return $fallo('no prompt auth');
    $decir(base64_encode(SMTP_SOCIAS_USER));
    if (substr($leer(), 0, 3) !== '334') return $fallo('no prompt usuario');
    $decir(base64_encode(SMTP_SOCIAS_PASS));
    if (substr($leer(), 0, 3) !== '235') return $fallo('auth fallida');
    $decir('MAIL FROM:<' . SMTP_SOCIAS_FROM . '>');
    if (substr($leer(), 0, 3) !== '250') return $fallo('no MAIL FROM');
    $decir('RCPT TO:<' . $para . '>');
    if (substr($leer(), 0, 3) !== '250') return $fallo('no RCPT TO');
    $decir('DATA');
    if (substr($leer(), 0, 3) !== '354') return $fallo('no DATA');
    $enc = function ($s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; };
    $cab = 'From: Lebeche <' . SMTP_SOCIAS_FROM . ">\r\n"
         . 'To: <' . $para . ">\r\n"
         . 'Subject: ' . $enc($asunto) . "\r\n"
         . "MIME-Version: 1.0\r\n"
         . "Content-Type: text/plain; charset=UTF-8\r\n"
         . "Content-Transfer-Encoding: base64\r\n\r\n"
         . chunk_split(base64_encode($cuerpo));
    $decir($cab);
    $decir('.');
    $resp = $leer();
    $decir('QUIT');
    fclose($fp);
    return (substr($resp, 0, 3) === '250') ? true : 'respuesta rara: ' . substr($resp, 0, 120);
}

// ============================== FLUJO PRINCIPAL ==============================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    socia_error(405, 'Método no permitido');
}
foreach (['NC_SOCIAS_BASE', 'NC_SOCIAS_USER', 'NC_SOCIAS_APP', 'NC_SOCIAS_PATH'] as $c) {
    if (!defined($c) || constant($c) === '') socia_error(500, 'Pasarela no configurada');
}

$ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '0.0.0.0';
if (!socia_limite($ip)) {
    socia_error(429, 'Demasiados intentos en poco tiempo. Prueba más tarde o escríbenos a monderas@corrientelebeche.es');
}

$crudo = (string)file_get_contents('php://input');
if (strlen($crudo) > 65536) socia_error(413, 'Petición demasiado grande');
$json = json_decode($crudo, true);
if (!is_array($json)) socia_error(400, 'Datos no válidos');

$d = isset($json['datos']) && is_array($json['datos']) ? $json['datos'] : $json;
$ts = isset($json['ts']) ? $json['ts'] : '';

// Honeypot: el campo oculto "web" debe venir vacío.
if (($d['web'] ?? '') !== '') {
    socia_responder(200, ['ok' => true, 'mensaje' => '¡Gracias! Te confirmaremos por correo.']);
}

// Marca de tiempo: frena envíos automatizados instantáneos.
if (!is_numeric($ts) || $ts === '') socia_error(400, 'Marca de tiempo no válida');
$tsNum = (float)$ts;
if ($tsNum > 100000000000) $tsNum = $tsNum / 1000; // Date.now() llega en milisegundos
$edad = time() - (int)$tsNum;
if ($edad < 3) socia_error(429, 'Envío demasiado rápido. Vuelve a intentarlo.');
if ($edad > 7200) socia_error(400, 'El formulario ha caducado. Recarga la página y vuelve a intentarlo.');

// ---- Validación ----
$nombre = socia_limpiar($d['nombre'] ?? '');
$apellidos = socia_limpiar($d['apellidos'] ?? '');
$email = strtolower(socia_limpiar($d['email'] ?? ''));
$tlfn = socia_telefono($d['tlfn'] ?? '');
$pronombre = socia_limpiar($d['pronombre'] ?? '');
$como = socia_limpiar($d['como'] ?? '');
$consent = $d['consent'] ?? '';
$colab = $d['colaboracion'] ?? [];
if (is_string($colab)) $colab = [$colab];

if (mb_strlen($nombre) < 2 || mb_strlen($nombre) > 60 || preg_match('/[^\p{L} .\-´\']/u', $nombre) || !preg_match('/\p{L}/u', $nombre)) {
    socia_error(400, 'Revisa el nombre');
}
if (mb_strlen($apellidos) < 2 || mb_strlen($apellidos) > 80 || preg_match('/[^\p{L} .\-´\']/u', $apellidos) || !preg_match('/\p{L}/u', $apellidos)) {
    socia_error(400, 'Revisa los apellidos');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
    socia_error(400, 'Revisa el correo electrónico');
}
if ($tlfn === '') socia_error(400, 'Revisa el teléfono');
if (!in_array($pronombre, ['Él', 'Ella', 'Elle', 'Otros'], true)) {
    socia_error(400, 'Elige un pronombre de la lista');
}
$permitidas = ['Difundir y compartir eventos', 'Voluntariado', 'Coordinación', 'Donaciones'];
$colab = array_values(array_unique(array_filter(array_map('socia_limpiar', $colab), 'strlen')));
if (count($colab) > 4 || (bool)array_diff($colab, $permitidas)) socia_error(400, 'Opciones de colaboración no válidas');
if (mb_strlen($como) > 120) socia_error(400, 'El campo «cómo nos conociste» es demasiado largo');
if ($consent !== '1' && $consent !== 'on' && $consent !== true && $consent !== 'true') {
    socia_error(400, 'Debes aceptar la política de privacidad para darte de alta');
}

// ---- Escritura en el libro (GET → modificar → PUT con If-Match + reintentos) ----
$url = socia_url_libro();
$detalles = [];

for ($intento = 1; $intento <= 3; $intento++) {
    $tmpIn = tempnam(sys_get_temp_dir(), 'libro');
    $res = socia_dav('GET', $url, [], null);
    if ($res['codigo'] !== 200 || $res['cuerpo'] === '') {
        @unlink($tmpIn);
        socia_log(['nivel' => 'error', 'paso' => 'get', 'http' => $res['codigo'], 'ip' => $ip]);
        socia_error(502, 'No pudimos guardar tu alta en este momento. Inténtalo de nuevo en un rato o escríbenos a monderas@corrientelebeche.es');
    }
    file_put_contents($tmpIn, $res['cuerpo']);

    try {
        $xlsx = new LebecheXlsx($tmpIn);
        $filas = $xlsx->leerFilas();
    } catch (Throwable $e) {
        @unlink($tmpIn);
        socia_log(['nivel' => 'error', 'paso' => 'parse', 'msg' => $e->getMessage(), 'ip' => $ip]);
        socia_error(502, 'No pudimos guardar tu alta en este momento. Inténtalo de nuevo en un rato o escríbenos a monderas@corrientelebeche.es');
    }

    // Duplicados: correo (col 6) o teléfono (col 7).
    $dup = null;
    foreach ($filas as $nr => $fila) {
        if ($nr === 1) continue;
        $mailFila = strtolower(trim((string)($fila[6] ?? '')));
        $tlfFila = preg_replace('/\D/', '', (string)($fila[7] ?? ''));
        if ($tlfFila !== '') $tlfFila = substr($tlfFila, -9);
        if (($mailFila !== '' && $mailFila === $email) || ($tlfFila !== '' && $tlfFila === $tlfn)) {
            $dup = $fila;
            break;
        }
    }
    if ($dup !== null) {
        @unlink($tmpIn);
        $numViejo = trim((string)($dup[1] ?? ''));
        socia_log(['nivel' => 'info', 'tipo' => 'duplicado', 'email' => $email, 'ip' => $ip]);
        socia_responder(200, [
            'ok' => true,
            'ya' => true,
            'numero' => ($numViejo !== '' ? (int)$numViejo : null),
            'mensaje' => '¡Ey! Ya estás en nuestro libro de socias. Si quieres cambiar algo, escríbenos a monderas@corrientelebeche.es',
        ]);
    }

    // Siguiente número
    $maxNum = 0;
    foreach ($filas as $nr => $fila) {
        $v = trim((string)($fila[1] ?? ''));
        if (preg_match('/^\d+$/', $v)) $maxNum = max($maxNum, (int)$v);
    }
    $num = $maxNum + 1;

    // Código de socia: 3 primeras iniciales + últimos 3 dígitos del teléfono (sin guion)
    $ini = socia_iniciales($nombre, $apellidos);
    if (strlen($ini) < 3) $ini = str_pad($ini, 3, 'X');
    $sufijo = substr($tlfn, -3);
    $codigos = [];
    foreach ($filas as $nr => $fila) {
        if ($nr === 1) continue;
        $c = strtoupper(str_replace('-', '', trim((string)($fila[2] ?? ''))));
        if ($c !== '') $codigos[$c] = true;
    }
    $codigo = '';
    $len = strlen($ini);
    for ($k = 3; $k <= $len && $codigo === ''; $k++) {
        if (!isset($codigos[substr($ini, 0, $k) . $sufijo])) $codigo = substr($ini, 0, $k) . $sufijo;
    }
    if ($codigo === '') {
        for ($j = 0; $j < 26 && $codigo === ''; $j++) {
            $cand = $ini . chr(65 + $j) . $sufijo;
            if (!isset($codigos[$cand])) $codigo = $cand;
        }
    }
    if ($codigo === '') $codigo = $ini . $sufijo;

    $fecha = date('Y-m-d');
    $colabTxt = implode(', ', $colab);
    $valores = [
        1 => $num, 2 => $codigo, 3 => $nombre, 4 => $apellidos, 5 => 'Morrallera',
        6 => $email, 7 => $tlfn, 8 => $pronombre, 9 => '',
        10 => $fecha, 11 => 'Sí', 12 => $colabTxt, 13 => $como,
    ];
    $cabecerasNuevas = [10 => 'Fecha de alta', 11 => 'Alta web', 12 => 'Colaboración', 13 => 'Cómo nos conoce'];

    try {
        $xlsx->anadirFila($valores, $cabecerasNuevas);
        $tmpOut = tempnam(sys_get_temp_dir(), 'libroout');
        $xlsx->guardar($tmpOut);
        $cuerpo = (string)file_get_contents($tmpOut);
        @unlink($tmpOut);
    } catch (Throwable $e) {
        @unlink($tmpIn);
        socia_log(['nivel' => 'error', 'paso' => 'escribir-xlsx', 'msg' => $e->getMessage(), 'ip' => $ip]);
        socia_error(502, 'No pudimos guardar tu alta en este momento. Inténtalo de nuevo en un rato o escríbenos a monderas@corrientelebeche.es');
    }
    @unlink($tmpIn);

    $put = socia_dav('PUT', $url, [
        'If-Match: ' . $res['etag'],
        'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ], $cuerpo);
    if (in_array($put['codigo'], [200, 201, 204], true)) {
        $detalles = ['numero' => $num, 'codigo' => $codigo, 'etag' => $put['etag'], 'intento' => $intento];
        break;
    }
    if ($intento >= 3) {
        socia_log(['nivel' => 'error', 'paso' => 'put', 'http' => $put['codigo'], 'ip' => $ip]);
        socia_error(502, 'No pudimos guardar tu alta en este momento. Inténtalo de nuevo en un rato o escríbenos a monderas@corrientelebeche.es');
    }
    // 412/409/5xx → reintentar desde el principio (relee y recalcula)
}

// ---- Éxito ----
socia_log([
    'nivel' => 'info', 'tipo' => 'alta',
    'nombre' => $nombre, 'apellidos' => $apellidos, 'email' => $email,
    'numero' => $detalles['numero'], 'codigo' => $detalles['codigo'],
    'colaboracion' => $colab, 'como' => $como, 'ip' => $ip,
    'etag' => $detalles['etag'] ?? '', 'consentimiento' => true,
]);

// Correos (si fallan, no invalidan el alta)
$correos = ['acuse' => 'no-enviado', 'aviso' => 'no-enviado'];
$asuntoAcuse = '¡Ya eres socia de Lebeche!';
$cuerpoAcuse = "¡Hola $nombre!\n\nTe hemos dado de alta en el libro de socias de la Asociación Cultural y Vecinal Lebeche con el número {$detalles['numero']} (código {$detalles['codigo']}).\n\nLa cuota anual es desde 12 € (opcional si no puedes pagarla). En breve nos pondremos en contacto contigo para contarte cómo pagarla: por Bizum, transferencia o en efectivo en Acalencá.\n\n¡Bienvenida a la corriente!\n\nAsociación Cultural y Vecinal Lebeche\nhttps://www.corrientelebeche.es · monderas@corrientelebeche.es\n";
try { $correos['acuse'] = smtp_socias_enviar($email, $asuntoAcuse, $cuerpoAcuse); } catch (Throwable $e) { $correos['acuse'] = 'excepcion'; }

$asuntoAviso = "Alta socia nº {$detalles['numero']}: $nombre $apellidos";
$cuerpoAviso = "Nueva alta desde la web:\n\n- Nº socia: {$detalles['numero']}\n- Código: {$detalles['codigo']}\n- Nombre: $nombre\n- Apellidos: $apellidos\n- Correo: $email\n- Teléfono: $tlfn\n- Pronombre(s): $pronombre\n- Colaboración: " . ($colabTxt !== '' ? $colabTxt : '—') . "\n- Cómo nos conoce: " . ($como !== '' ? $como : '—') . "\n- Fecha: $fecha\n\nSe ha añadido al archivo «LIBRO DE SOCIES.xlsx» de Nextcloud.\n";
try { $correos['aviso'] = smtp_socias_enviar(SMTP_SOCIAS_AVISO, $asuntoAviso, $cuerpoAviso); } catch (Throwable $e) { $correos['aviso'] = 'excepcion'; }
socia_log(['nivel' => 'info', 'tipo' => 'correos', 'email' => $email, 'acuse' => $correos['acuse'], 'aviso' => $correos['aviso']]);

socia_responder(200, [
    'ok' => true,
    'mensaje' => "¡Gracias, $nombre! Ya estás apuntada como socia con el número {$detalles['numero']}. En breve te escribimos a $email para contarte cómo pagar la cuota.",
    'numero' => $detalles['numero'],
]);
