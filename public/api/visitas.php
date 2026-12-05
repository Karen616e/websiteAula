<?php
/**
 * Contador de visitas del sitio del Aula Híbrida CISCO.
 *
 *  POST  api/visitas.php   -> registra un hit (lo llama src/components/VisitTracker.tsx)
 *                             cuerpo JSON opcional: {"nueva": true} si es la primera
 *                             página de la sesión del navegador (cuenta como "visita").
 *  GET   api/visitas.php   -> devuelve el resumen en JSON, incluido el promedio mensual de hits.
 *
 * Los datos se guardan en api/data/visitas.json (se crea solo; el acceso web a esa
 * carpeta queda bloqueado con un .htaccess que este script también crea).
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

const ZONA_HORARIA = 'America/Mexico_City';

$dirDatos = __DIR__ . '/data';
$archivo  = $dirDatos . '/visitas.json';
$tz       = new DateTimeZone(ZONA_HORARIA);
$ahora    = new DateTimeImmutable('now', $tz);

function responder(int $codigo, array $datos): void
{
    http_response_code($codigo);
    if ($codigo === 204) {
        exit;
    }
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function asegurarDirectorio(string $dir): void
{
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        responder(500, ['error' => 'No se pudo crear la carpeta de datos']);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents(
            $ht,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
        );
    }
}

function leerDatos(string $archivo): array
{
    if (!is_file($archivo)) {
        return ['meses' => []];
    }
    $fp = fopen($archivo, 'r');
    if ($fp === false) {
        return ['meses' => []];
    }
    flock($fp, LOCK_SH);
    $contenido = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $datos = json_decode((string) $contenido, true);
    return is_array($datos) && isset($datos['meses']) ? $datos : ['meses' => []];
}

function esBot(string $ua): bool
{
    return $ua === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|monitor|curl|wget|python|headless/i', $ua);
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---------- Registrar un hit ---------- */
if ($metodo === 'POST') {
    if (esBot($_SERVER['HTTP_USER_AGENT'] ?? '')) {
        responder(204, []);
    }

    $cuerpo = file_get_contents('php://input', false, null, 0, 1024);
    $json   = json_decode((string) $cuerpo, true);
    $nueva  = is_array($json) && ($json['nueva'] ?? false) === true;

    asegurarDirectorio($dirDatos);

    $fp = fopen($archivo, 'c+');
    if ($fp === false) {
        responder(500, ['error' => 'No se pudo abrir el archivo de datos']);
    }
    flock($fp, LOCK_EX);

    $datos = json_decode((string) stream_get_contents($fp), true);
    if (!is_array($datos) || !isset($datos['meses']) || !is_array($datos['meses'])) {
        $datos = ['meses' => []];
    }

    $mes = $ahora->format('Y-m');
    if (!isset($datos['meses'][$mes])) {
        $datos['meses'][$mes] = ['hits' => 0, 'visitas' => 0];
    }
    $datos['meses'][$mes]['hits']++;
    if ($nueva) {
        $datos['meses'][$mes]['visitas']++;
    }
    if (!isset($datos['desde'])) {
        $datos['desde'] = $ahora->format('Y-m-d');
    }
    ksort($datos['meses']);

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($datos, JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    responder(204, []);
}

/* ---------- Consultar el resumen ---------- */
if ($metodo === 'GET') {
    $datos     = leerDatos($archivo);
    $mesActual = $ahora->format('Y-m');
    $meses     = [];
    $cerrados  = [];

    foreach ($datos['meses'] as $mes => $v) {
        $fila = ['mes' => $mes, 'hits' => (int) $v['hits'], 'visitas' => (int) $v['visitas']];
        $meses[] = $fila;
        if ($mes < $mesActual) {
            $cerrados[] = $fila;
        }
    }

    // Mes en curso: conteo y proyección a fin de mes
    $actual        = $datos['meses'][$mesActual] ?? ['hits' => 0, 'visitas' => 0];
    $diasMes       = (int) $ahora->format('t');
    $diaHoy        = (int) $ahora->format('j');
    $diaInicio     = 1;
    if (isset($datos['desde']) && substr($datos['desde'], 0, 7) === $mesActual) {
        $diaInicio = (int) substr($datos['desde'], 8, 2); // el conteo empezó a mitad de mes
    }
    $diasMedidos   = max(1, $diaHoy - $diaInicio + 1);
    $proyHits      = (int) round($actual['hits'] / $diasMedidos * $diasMes);
    $proyVisitas   = (int) round($actual['visitas'] / $diasMedidos * $diasMes);

    // Promedio: meses completos si los hay; si no, la proyección del mes en curso
    if (count($cerrados) > 0) {
        $promHits    = (int) round(array_sum(array_column($cerrados, 'hits')) / count($cerrados));
        $promVisitas = (int) round(array_sum(array_column($cerrados, 'visitas')) / count($cerrados));
        $base        = 'promedio de ' . count($cerrados) . ' mes(es) completo(s)';
    } else {
        $promHits    = $proyHits;
        $promVisitas = $proyVisitas;
        $base        = 'proyección del mes en curso (' . $diasMedidos . ' día(s) medidos)';
    }

    responder(200, [
        'promedio_mensual_hits'    => $promHits,
        'promedio_mensual_visitas' => $promVisitas,
        'calculado_con'            => $base,
        'contando_desde'           => $datos['desde'] ?? null,
        'mes_en_curso'             => [
            'mes'                 => $mesActual,
            'hits'                => (int) $actual['hits'],
            'visitas'             => (int) $actual['visitas'],
            'proyeccion_hits'     => $proyHits,
            'proyeccion_visitas'  => $proyVisitas,
        ],
        'meses'                    => $meses,
    ]);
}

header('Allow: GET, POST');
responder(405, ['error' => 'Método no permitido']);
