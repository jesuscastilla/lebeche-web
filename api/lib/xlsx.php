<?php
/**
 * LebecheXlsx — utilidades mínimas para leer y añadir filas a un .xlsx simple
 * (sin fórmulas, tablas ni validaciones), sin dependencias externas.
 * Usado por la pasarela «Hazte socia» sobre el LIBRO DE SOCIES de Lebeche.
 *
 * Estrategia: reescribir solo xl/worksheets/sheet1.xml dentro del zip,
 * usando cadenas en línea (<c t="inlineStr"><is><t>…</t></is></c>) para las
 * celdas nuevas y copiando el estilo (s) de la fila anterior por columna.
 */

final class LebecheXlsx
{
    private $zip;
    private $sheetPath = 'xl/worksheets/sheet1.xml';
    private $stringsPath = 'xl/sharedStrings.xml';
    private $sheetXml = '';
    private $strings = [];

    public function __construct($archivo)
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Falta la extensión zip de PHP');
        }
        $this->zip = new ZipArchive();
        if ($this->zip->open($archivo) !== true) {
            throw new RuntimeException('No se pudo abrir el xlsx');
        }
        $xml = $this->zip->getFromName($this->sheetPath);
        if ($xml === false) {
            throw new RuntimeException('No se encontró ' . $this->sheetPath);
        }
        $this->sheetXml = $xml;
        $this->cargarCadenas();
    }

    private function cargarCadenas()
    {
        $xml = $this->zip->getFromName($this->stringsPath);
        if ($xml === false) return;
        $sx = new SimpleXMLElement($xml);
        $i = 0;
        foreach ($sx->si as $si) {
            $texto = '';
            if (isset($si->r)) {
                foreach ($si->r as $r) { if (isset($r->t)) $texto .= (string)$r->t; }
            } elseif (isset($si->t)) {
                $texto = (string)$si->t;
            }
            $this->strings[$i++] = $texto;
        }
    }

    /** A=1 … Z=26, AA=27 … */
    public static function colNum($letra)
    {
        $n = 0;
        $letra = strtoupper((string)$letra);
        for ($i = 0; $i < strlen($letra); $i++) {
            $n = $n * 26 + (ord($letra[$i]) - 64);
        }
        return $n;
    }

    public static function colLetra($num)
    {
        $s = '';
        $num = (int)$num;
        while ($num > 0) {
            $num--;
            $s = chr(65 + ($num % 26)) . $s;
            $num = intdiv($num, 26);
        }
        return $s;
    }

    private function valorCelda($c)
    {
        $t = isset($c['t']) ? (string)$c['t'] : '';
        if ($t === 's') {
            $idx = (int)(string)$c->v;
            return isset($this->strings[$idx]) ? $this->strings[$idx] : '';
        }
        if ($t === 'inlineStr') {
            $txt = '';
            if (isset($c->is->t)) $txt .= (string)$c->is->t;
            if (isset($c->is->r)) { foreach ($c->is->r as $r) { if (isset($r->t)) $txt .= (string)$r->t; } }
            return $txt;
        }
        if (isset($c->v)) return (string)$c->v;
        return '';
    }

    /**
     * Devuelve las filas como [nºFila => [nºColumna => valor]].
     */
    public function leerFilas()
    {
        $sx = new SimpleXMLElement($this->sheetXml);
        $filas = [];
        foreach ($sx->sheetData->row as $row) {
            $r = (int)$row['r'];
            $arr = [];
            foreach ($row->c as $c) {
                if (!isset($c['r'])) continue;
                $col = self::colNum(preg_replace('/[^A-Za-z]/', '', (string)$c['r']));
                if ($col > 0) $arr[$col] = $this->valorCelda($c);
            }
            $filas[$r] = $arr;
        }
        return $filas;
    }

    /**
     * Añade cabeceras nuevas en la fila 1 (solo si faltan). No toca las filas de datos.
     */
    public function anadirCabeceras($cabecerasNuevas)
    {
        if (!$cabecerasNuevas) return;
        $sx = new SimpleXMLElement($this->sheetXml);
        $sheetData = $sx->sheetData;
        $hdrStyles = [];
        $row1 = null;
        foreach ($sheetData->row as $row) {
            $r = (int)$row['r'];
            if ($r === 1) {
                $row1 = $row;
                foreach ($row->c as $c) {
                    if (!isset($c['r']) || !isset($c['s'])) continue;
                    $col = self::colNum(preg_replace('/[^A-Za-z]/', '', (string)$c['r']));
                    $hdrStyles[$col] = (string)$c['s'];
                }
                break;
            }
        }
        if ($row1 === null) throw new RuntimeException('El xlsx no tiene fila de cabecera');
        $estiloHdrExtra = isset($hdrStyles[9]) ? $hdrStyles[9] : null;
        $existentes = [];
        foreach ($row1->c as $c) {
            if (isset($c['r'])) $existentes[(string)$c['r']] = true;
        }
        foreach ($cabecerasNuevas as $colNum => $texto) {
            $ref = self::colLetra($colNum) . '1';
            if (isset($existentes[$ref])) continue;
            $celda = $row1->addChild('c');
            $celda['r'] = $ref;
            $celda['t'] = 'inlineStr';
            if ($estiloHdrExtra !== null) $celda['s'] = $estiloHdrExtra;
            $is = $celda->addChild('is');
            $t = $is->addChild('t', $texto);
            $t->addAttribute('xml:space', 'preserve');
        }
        $this->sheetXml = $sx->asXML();
    }

    /**
     * Añade una fila (array nºColumna=>valor) al final y, opcionalmente,
     * cabeceras nuevas en la fila 1 (array nºColumna=>texto) si no existen.
     * Devuelve el número de fila usado.
     */
    public function anadirFila($valores, $cabecerasNuevas = [])
    {
        $sx = new SimpleXMLElement($this->sheetXml);
        $sheetData = $sx->sheetData;

        $maxR = 0;
        $hdrStyles = [];
        foreach ($sheetData->row as $row) {
            $r = (int)$row['r'];
            if ($r > $maxR) $maxR = $r;
            if ($r === 1) {
                foreach ($row->c as $c) {
                    if (!isset($c['r']) || !isset($c['s'])) continue;
                    $col = self::colNum(preg_replace('/[^A-Za-z]/', '', (string)$c['r']));
                    $hdrStyles[$col] = (string)$c['s'];
                }
            }
        }
        $numFila = $maxR + 1;
        $estiloHdrExtra = isset($hdrStyles[9]) ? $hdrStyles[9] : null;

        // Cabeceras nuevas en la fila 1 (si faltan)
        if ($cabecerasNuevas) {
            $row1 = null;
            foreach ($sheetData->row as $row) { if ((int)$row['r'] === 1) { $row1 = $row; break; } }
            if ($row1 === null) throw new RuntimeException('El xlsx no tiene fila de cabecera');
            $existentes = [];
            foreach ($row1->c as $c) {
                if (isset($c['r'])) $existentes[(string)$c['r']] = true;
            }
            foreach ($cabecerasNuevas as $colNum => $texto) {
                $ref = self::colLetra($colNum) . '1';
                if (isset($existentes[$ref])) continue;
                $celda = $row1->addChild('c');
                $celda['r'] = $ref;
                $celda['t'] = 'inlineStr';
                if ($estiloHdrExtra !== null) $celda['s'] = $estiloHdrExtra;
                $is = $celda->addChild('is');
                $t = $is->addChild('t', $texto);
                $t->addAttribute('xml:space', 'preserve');
            }
        }

        // Estilos de la fila anterior (por columna) para la fila nueva
        $prevStyles = [];
        foreach ($sheetData->row as $row) {
            if ((int)$row['r'] !== $maxR) continue;
            foreach ($row->c as $c) {
                if (!isset($c['r']) || !isset($c['s'])) continue;
                $col = self::colNum(preg_replace('/[^A-Za-z]/', '', (string)$c['r']));
                $prevStyles[$col] = (string)$c['s'];
            }
            break;
        }

        $fila = $sheetData->addChild('row');
        $fila['r'] = (string)$numFila;
        foreach ($valores as $colNum => $valor) {
            if ($valor === null || $valor === '') continue;
            $celda = $fila->addChild('c');
            $celda['r'] = self::colLetra($colNum) . $numFila;
            if (isset($prevStyles[$colNum])) $celda['s'] = $prevStyles[$colNum];
            if ($colNum === 1 && preg_match('/^\d+$/', (string)$valor)) {
                $celda->addChild('v', (string)$valor);
            } else {
                $celda['t'] = 'inlineStr';
                $is = $celda->addChild('is');
                $t = $is->addChild('t', $valor);
                $t->addAttribute('xml:space', 'preserve');
            }
        }

        $this->sheetXml = $sx->asXML();
        return $numFila;
    }

    /** Reescribe el archivo con la hoja modificada (el resto del zip se conserva). */
    public function guardar($archivo)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lsx');
        if ($tmp === false) throw new RuntimeException('No se pudo crear temporal');
        @unlink($tmp);
        $tmp .= '.xlsx';
        $out = new ZipArchive();
        if ($out->open($tmp, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('No se pudo crear el xlsx de salida');
        }
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $nombre = $this->zip->getNameIndex($i);
            if ($nombre === $this->sheetPath) continue;
            $contenido = $this->zip->getFromName($nombre);
            if ($contenido !== false) $out->addFromString($nombre, $contenido);
        }
        $out->addFromString($this->sheetPath, $this->sheetXml);
        $out->close();
        $this->zip->close();
        if (!@copy($tmp, $archivo)) {
            @unlink($tmp);
            throw new RuntimeException('No se pudo escribir el xlsx');
        }
        @unlink($tmp);
    }
}
