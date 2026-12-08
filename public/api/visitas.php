<?php
/**
 * Contador de visitas del sitio del Aula Híbrida CISCO (almacenamiento en Redis).
 *
 *  POST  api/visitas.php   -> registra un hit (lo llama src/components/VisitTracker.tsx)
 *                             cuerpo JSON opcional: {"nueva": true} si es la primera
 *                             página de la sesión del navegador (cuenta como "visita").
 *  GET   api/visitas.php   -> devuelve el resumen en JSON, incluido el promedio mensual de hits.
 *
 * Conexión: SOLO por la variable de entorno REDIS_URL, definida en el servidor
 * (rediss://usuario:contraseña@host:puerto/db). Las credenciales nunca van en el
 * código ni en el repositorio. Opcional: REDIS_PREFIX (debe empezar con "cisco:").
 * No requiere la extensión phpredis: habla el protocolo de Redis directamente.
 *
 * Claves usadas (con el prefijo, por defecto "cisco:visitas:"):
 *   hits     hash  mes (YYYY-MM) -> número de hits
 *   visitas  hash  mes (YYYY-MM) -> número de visitas (sesiones)
 *   desde    string fecha (YYYY-MM-DD) en que empezó el conteo
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

const ZONA_HORARIA = 'America/Mexico_City';

function responder(int $codigo, array $datos = []): void
{
    http_response_code($codigo);
    if ($codigo !== 204) {
        echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
    exit;
}

/* ---------- Configuración ---------- */

function configuracion(): array
{
    // Las credenciales NUNCA van en el código: solo se leen del entorno del servidor.
    $env = static function (string $nombre, $defecto = null) {
        $v = getenv($nombre);
        return ($v === false || $v === '') ? $defecto : $v;
    };

    $cfg = [
        'tls'      => false,
        'host'     => '127.0.0.1',
        'port'     => 6379,
        'user'     => '',
        'password' => '',
        'db'       => 0,
        'prefix'   => (string) $env('REDIS_PREFIX', 'cisco:visitas:'),
        'timeout'  => (float) $env('REDIS_TIMEOUT', 1.5),
    ];

    $url = $env('REDIS_URL');
    if ($url === null) {
        throw new RuntimeException('Falta la variable de entorno REDIS_URL');
    }
    $u = parse_url((string) $url);
    if ($u === false || !isset($u['scheme'], $u['host']) || !in_array($u['scheme'], ['redis', 'rediss'], true)) {
        throw new RuntimeException('REDIS_URL no es una URI redis:// o rediss:// válida');
    }
    $cfg['tls']      = $u['scheme'] === 'rediss';
    $cfg['host']     = $u['host'];
    $cfg['port']     = (int) ($u['port'] ?? 6379);
    $cfg['user']     = isset($u['user']) ? rawurldecode($u['user']) : '';
    $cfg['password'] = isset($u['pass']) ? rawurldecode($u['pass']) : '';
    $ruta            = trim($u['path'] ?? '', '/');
    $cfg['db']       = ctype_digit($ruta) ? (int) $ruta : 0;

    return $cfg;
}

/* ---------- Cliente mínimo de Redis (protocolo RESP) ---------- */

final class RedisMini
{
    /** @var resource */
    private $socket;

    public function __construct(array $cfg)
    {
        // rediss:// = conexión cifrada con TLS (se verifica el certificado del servidor)
        $destino  = ($cfg['tls'] ? 'tls://' : 'tcp://') . $cfg['host'] . ':' . $cfg['port'];
        $contexto = stream_context_create(['ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'peer_name'        => $cfg['host'],
        ]]);
        $s = @stream_socket_client($destino, $errno, $errstr, $cfg['timeout'], STREAM_CLIENT_CONNECT, $contexto);
        if ($s === false) {
            throw new RuntimeException('No se pudo conectar a Redis (' . $destino . '): ' . ($errstr !== '' ? $errstr : 'falló el saludo TLS; revisa el certificado o que la URI use rediss://'));
        }
        stream_set_timeout($s, (int) ceil($cfg['timeout']));
        $this->socket = $s;

        if ($cfg['password'] !== '') {
            $cfg['user'] !== ''
                ? $this->comando('AUTH', $cfg['user'], $cfg['password'])
                : $this->comando('AUTH', $cfg['password']);
        }
        if ($cfg['db'] !== 0) {
            $this->comando('SELECT', (string) $cfg['db']);
        }
    }

    /** Envía varios comandos en un solo viaje y devuelve sus respuestas. */
    public function pipeline(array $comandos): array
    {
        $buffer = '';
        foreach ($comandos as $args) {
            $buffer .= '*' . count($args) . "\r\n";
            foreach ($args as $a) {
                $a = (string) $a;
                $buffer .= '$' . strlen($a) . "\r\n" . $a . "\r\n";
            }
        }
        if (fwrite($this->socket, $buffer) === false) {
            throw new RuntimeException('Error al escribir en Redis');
        }
        $respuestas = [];
        foreach ($comandos as $_) {
            $respuestas[] = $this->leer();
        }
        return $respuestas;
    }

    public function comando(string ...$args)
    {
        return $this->pipeline([$args])[0];
    }

    private function linea(): string
    {
        $l = fgets($this->socket);
        if ($l === false) {
            throw new RuntimeException('Redis cerró la conexión o no respondió');
        }
        return substr($l, 0, -2);
    }

    private function leer()
    {
        $l = $this->linea();
        $tipo = $l[0];
        $resto = substr($l, 1);
        switch ($tipo) {
            case '+': return $resto;
            case '-': throw new RuntimeException('Redis: ' . $resto);
            case ':': return (int) $resto;
            case '$':
                $n = (int) $resto;
                if ($n < 0) {
                    return null;
                }
                $datos = '';
                while (strlen($datos) < $n + 2) {
                    $trozo = fread($this->socket, $n + 2 - strlen($datos));
                    if ($trozo === false || $trozo === '') {
                        throw new RuntimeException('Respuesta incompleta de Redis');
                    }
                    $datos .= $trozo;
                }
                return substr($datos, 0, $n);
            case '*':
                $n = (int) $resto;
                if ($n < 0) {
                    return null;
                }
                $arr = [];
                for ($i = 0; $i < $n; $i++) {
                    $arr[] = $this->leer();
                }
                return $arr;
        }
        throw new RuntimeException('Respuesta de Redis no reconocida');
    }

    public function __destruct()
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }
}

/** Convierte la respuesta plana de HGETALL en un arreglo asociativo. */
function hashAArreglo(?array $plano): array
{
    $r = [];
    for ($i = 0; $plano !== null && $i + 1 < count($plano); $i += 2) {
        $r[(string) $plano[$i]] = (int) $plano[$i + 1];
    }
    return $r;
}

function esBot(string $ua): bool
{
    return $ua === '' || (bool) preg_match('/bot|crawl|spider|slurp|preview|monitor|curl|wget|python|headless/i', $ua);
}

/* ---------- Programa principal ---------- */

$ahora  = new DateTimeImmutable('now', new DateTimeZone(ZONA_HORARIA));
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($metodo !== 'GET' && $metodo !== 'POST') {
    header('Allow: GET, POST');
    responder(405, ['error' => 'Método no permitido']);
}

try {
    $cfg   = configuracion();
    $p     = $cfg['prefix'];
    if (strpos($p, 'cisco:') !== 0) {
        throw new RuntimeException('REDIS_PREFIX debe empezar con "cisco:"');
    }
    $redis = new RedisMini($cfg);

    /* ---------- Registrar un hit ---------- */
    if ($metodo === 'POST') {
        if (esBot($_SERVER['HTTP_USER_AGENT'] ?? '')) {
            responder(204);
        }
        $cuerpo = file_get_contents('php://input', false, null, 0, 1024);
        $json   = json_decode((string) $cuerpo, true);
        $nueva  = is_array($json) && ($json['nueva'] ?? false) === true;
        $mes    = $ahora->format('Y-m');

        // HINCRBY es atómico: no hacen falta candados aunque lleguen hits simultáneos
        $comandos = [
            ['HINCRBY', $p . 'hits', $mes, '1'],
            ['SETNX', $p . 'desde', $ahora->format('Y-m-d')],
        ];
        if ($nueva) {
            $comandos[] = ['HINCRBY', $p . 'visitas', $mes, '1'];
        }
        $redis->pipeline($comandos);
        responder(204);
    }

    /* ---------- Consultar el resumen ---------- */
    [$hitsPlano, $visitasPlano, $desde] = $redis->pipeline([
        ['HGETALL', $p . 'hits'],
        ['HGETALL', $p . 'visitas'],
        ['GET', $p . 'desde'],
    ]);
} catch (Throwable $e) {
    error_log('[visitas.php] ' . $e->getMessage());
    if ($metodo === 'POST') {
        responder(204); // el contador nunca debe afectar al visitante
    }
    responder(503, ['error' => 'No se pudo consultar Redis']);
}

$hits    = hashAArreglo($hitsPlano);
$visitas = hashAArreglo($visitasPlano);
$todos   = array_unique(array_merge(array_keys($hits), array_keys($visitas)));
sort($todos);

$mesActual = $ahora->format('Y-m');
$meses     = [];
$cerrados  = [];
foreach ($todos as $mes) {
    $fila = ['mes' => $mes, 'hits' => $hits[$mes] ?? 0, 'visitas' => $visitas[$mes] ?? 0];
    $meses[] = $fila;
    if ($mes < $mesActual) {
        $cerrados[] = $fila;
    }
}

// Mes en curso: conteo y proyección a fin de mes
$hitsMes     = $hits[$mesActual] ?? 0;
$visitasMes  = $visitas[$mesActual] ?? 0;
$diasMes     = (int) $ahora->format('t');
$diaHoy      = (int) $ahora->format('j');
$diaInicio   = (is_string($desde) && substr($desde, 0, 7) === $mesActual) ? (int) substr($desde, 8, 2) : 1;
$diasMedidos = max(1, $diaHoy - $diaInicio + 1);
$proyHits    = (int) round($hitsMes / $diasMedidos * $diasMes);
$proyVisitas = (int) round($visitasMes / $diasMedidos * $diasMes);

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
    'contando_desde'           => is_string($desde) ? $desde : null,
    'mes_en_curso'             => [
        'mes'                => $mesActual,
        'hits'               => $hitsMes,
        'visitas'            => $visitasMes,
        'proyeccion_hits'    => $proyHits,
        'proyeccion_visitas' => $proyVisitas,
    ],
    'meses'                    => $meses,
]);