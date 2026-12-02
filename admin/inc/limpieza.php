<?php
/**
 * Limpieza de eventos vencidos de la programación web.
 * Borra de data/programacion.json los eventos cuya fecha (o fechaFin + hora
 * final, en eventos multi-día) ya ha pasado, y sincroniza el calendario de
 * Nextcloud para eliminarlos también allí.
 *
 * Se usa desde dos sitios:
 *   1. admin/guardar.php (al guardar la programación).
 *   2. Cron diario del NAS (CLI): php /volume1/web/lebeche/admin/inc/limpieza.php
 */
date_default_timezone_set('Europe/Madrid');

/** Devuelve true si el evento ya terminó (fecha o fechaFin + hora pasadas). */
function lebeche_fecha_vencida($e) {
    $fecha = trim((string)($e['fecha'] ?? ''));
    // Sin fecha válida ("por confirmar"): se conserva.
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) return false;

    $fechaFin = trim((string)($e['fechaFin'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaFin) || $fechaFin < $fecha) {
        $fechaFin = $fecha;
    }

    $horaFin = trim((string)($e['horaFin'] ?? ''));
    if ($horaFin === '') $horaFin = trim((string)($e['hora'] ?? ''));

    if ($horaFin !== '' && preg_match('/^\d{1,2}:\d{2}$/', $horaFin)) {
        // Con hora: vence en fechaFin a las horaFin.
        $t = strtotime($fechaFin . ' ' . $horaFin . ':00');
        return $t !== false && $t < time();
    }
    // Sin hora: vence al final del último día (23:59:59).
    $t = strtotime($fechaFin . ' 23:59:59');
    return $t !== false && $t < time();
}

/** Limpia la programación y devuelve un resumen.
 *  $sincronizarSiempre: si es true, sincroniza con el calendario aunque no
 *  se haya borrado nada (sanea huérfanos). Lo usa el cron diario. */
function lebeche_limpiar_vencidos($sincronizarSiempre = false) {
    if (!defined('DATA_DIR')) {
        return ['ok' => false, 'error' => 'DATA_DIR no definido'];
    }
    $archivo = DATA_DIR . 'programacion.json';
    if (!is_file($archivo)) return ['ok' => true, 'borrados' => 0];

    $datos = json_decode(file_get_contents($archivo), true);
    if (!is_array($datos) || !is_array($datos['proximos'] ?? null)) {
        return ['ok' => true, 'borrados' => 0];
    }

    $antes = count($datos['proximos']);
    $datos['proximos'] = array_values(array_filter($datos['proximos'], function ($e) {
        return !lebeche_fecha_vencida($e);
    }));
    $borrados = $antes - count($datos['proximos']);

    if ($borrados > 0) {
        $json = json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp = $archivo . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $archivo)) {
            return ['ok' => false, 'error' => 'no se pudo escribir programacion.json'];
        }
        @chmod($archivo, 0664);
        @chown($archivo, 'http'); // el cron corre como root; devolver el fichero al usuario web
        @chgrp($archivo, 'http');
    }

    $res = ['ok' => true, 'borrados' => $borrados];

    // Sincronizar para borrarlos también del calendario de Nextcloud
    // (y sanear huérfanos cuando lo pide el cron).
    if ($borrados > 0 || $sincronizarSiempre) {
        $sync = 'no ejecutada (sin NC_APP_TOKEN)';
        if (defined('NC_APP_TOKEN') && NC_APP_TOKEN !== '') {
            try {
                require_once __DIR__ . '/sync_calendario.php';
                $sync = lebeche_sync_calendario();
            } catch (Throwable $e) {
                $sync = 'ERROR: ' . $e->getMessage();
            }
        }
        $res['sync'] = $sync;
    }
    return $res;
}

// Entrada por CLI (cron diario del NAS).
if (PHP_SAPI === 'cli') {
    $cfg = __DIR__ . '/../config.php';
    if (file_exists($cfg)) require $cfg;
    $r = lebeche_limpiar_vencidos(true);
    echo date('c') . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
