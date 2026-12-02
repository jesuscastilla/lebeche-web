<?php
/**
 * Sincronización unidireccional: web de Lebeche → calendario de Nextcloud.
 * Crea/actualiza un VEVENT por evento de data/programacion.json y elimina los
 * VEVENT cuyo UID ya no existe en la web. Solo gestiona UIDs "web-".
 * Requiere en config.php: NC_USER, NC_APP_TOKEN, NC_CALENDAR_URL.
 */

function lebeche_caldav_req($method, $url, $body = null, $extraHeaders = []) {
    $ch = curl_init($url);
    $headers = array_merge(['Content-Type: text/calendar; charset=utf-8'], $extraHeaders);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => NC_USER . ':' . NC_APP_TOKEN,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) throw new RuntimeException('cURL error: ' . $err);
    return [$code, $res];
}

function lebeche_evento_ics($uid, $e) {
    $fecha = preg_replace('/[^0-9]/', '', (string)($e['fecha'] ?? ''));
    if (strlen($fecha) !== 8) return null;

    $escapar = function ($t) {
        return str_replace(["\r\n", "\n", ';', ',', '\\'], ['\\n', '\\n', '\\;', '\\,', '\\\\'], (string)$t);
    };

    $lineas = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Lebeche//Programacion//ES', 'CALSCALE:GREGORIAN',
        'BEGIN:VEVENT', 'UID:' . $uid, 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
    ];

    $hora = !empty($e['hora']) ? preg_replace('/[^0-9]/', '', (string)$e['hora']) : '';
    $horaFin = !empty($e['horaFin']) ? preg_replace('/[^0-9]/', '', (string)$e['horaFin']) : '';
    $fechaFinRaw = !empty($e['fechaFin']) ? preg_replace('/[^0-9]/', '', (string)$e['fechaFin']) : '';
    $fechaFin = (strlen($fechaFinRaw) === 8 && $fechaFinRaw >= $fecha) ? $fechaFinRaw : $fecha;

    if ($hora !== '') {
        $finHora = $horaFin !== '' ? $horaFin : $hora;
        $lineas[] = 'DTSTART;TZID=Europe/Madrid:' . $fecha . 'T' . $hora . '00';
        $lineas[] = 'DTEND;TZID=Europe/Madrid:' . $fechaFin . 'T' . $finHora . '00';
    } else {
        $fin = new DateTime($fechaFin . ' +1 day');
        $lineas[] = 'DTSTART;VALUE=DATE:' . $fecha;
        $lineas[] = 'DTEND;VALUE=DATE:' . $fin->format('Ymd');
    }

    $lineas[] = 'SUMMARY:' . $escapar($e['titulo'] ?? 'Evento Lebeche');
    $desc = trim((string)($e['texto'] ?? ''));
    if (!empty($e['etiqueta'])) $desc .= ' · ' . $e['etiqueta'];
    if ($desc !== '') $lineas[] = 'DESCRIPTION:' . $escapar($desc);
    if (!empty($e['lugar'])) $lineas[] = 'LOCATION:' . $escapar($e['lugar']);
    $lineas[] = 'URL:https://www.corrientelebeche.es/lebeche/#programacion';
    $lineas[] = 'END:VEVENT';
    $lineas[] = 'END:VCALENDAR';

    return implode("\r\n", $lineas);
}

function lebeche_caldav_listar() {
    $xml = '<?xml version="1.0" encoding="utf-8" ?>'
        . '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
        . '<d:prop><d:getetag/></d:prop>'
        . '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
        . '<c:prop-filter name="UID"><c:text-match collation="i;octet">web-</c:text-match></c:prop-filter>'
        . '</c:comp-filter></c:comp-filter></c:filter>'
        . '</c:calendar-query>';

    [$code, $body] = lebeche_caldav_req('REPORT', NC_CALENDAR_URL, $xml, [
        'Content-Type: application/xml; charset=utf-8', 'Depth: 1',
    ]);

    if ($code === 404) return [];
    if ($code < 200 || $code >= 300) throw new RuntimeException('REPORT devolvio ' . $code);

    $sx = @simplexml_load_string($body);
    if ($sx === false) return [];

    $resultado = [];
    $ns = $sx->getNamespaces(true);
    foreach ($sx->children($ns['d'])->response as $resp) {
        $href = (string)$resp->children($ns['d'])->href;
        if (preg_match('#([^/]+)\.ics$#', $href, $m)) {
            $uid = $m[1];
            if (strpos($uid, 'web-') === 0) $resultado[$uid] = $href;
        }
    }
    return $resultado;
}

function lebeche_sync_calendario() {
    $json = @file_get_contents(DATA_DIR . 'programacion.json');
    $prog = json_decode($json, true);
    $eventos = (is_array($prog) && !empty($prog['proximos'])) ? $prog['proximos'] : [];

    $uidDe = function ($e) {
        $base = (string)($e['titulo'] ?? '') . '|' . (string)($e['fecha'] ?? '') . '|' . (string)($e['hora'] ?? '');
        return 'web-' . substr(hash('sha1', $base), 0, 20);
    };

    $deseados = [];
    foreach ($eventos as $e) {
        if (empty($e['fecha']) || empty($e['titulo'])) continue;
        $deseados[$uidDe($e)] = $e;
    }

    $existentes = lebeche_caldav_listar();
    $borrados = 0;
    foreach ($existentes as $uid => $href) {
        if (!isset($deseados[$uid])) {
            lebeche_caldav_req('DELETE', NC_CALENDAR_URL . $uid . '.ics');
            $borrados++;
        }
    }

    $creados = 0;
    foreach ($deseados as $uid => $e) {
        $ics = lebeche_evento_ics($uid, $e);
        if ($ics === null) continue;
        $existe = isset($existentes[$uid]);
        if ($existe) {
            lebeche_caldav_req('PUT', NC_CALENDAR_URL . $uid . '.ics', $ics);
        } else {
            [$code] = lebeche_caldav_req('PUT', NC_CALENDAR_URL . $uid . '.ics', $ics, ['If-None-Match: *']);
            if ($code === 412) lebeche_caldav_req('PUT', NC_CALENDAR_URL . $uid . '.ics', $ics);
        }
        $creados++;
    }

    return 'ok: ' . count($deseados) . ' en web, ' . $creados . ' creados/actualizados, ' . $borrados . ' borrados';
}