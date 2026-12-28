<?php
/**
 * INVENTARIO DE LAS BASES DEL SERVIDOR, SOLO LECTURA
 *
 * Para decidir si una base esta en uso antes de pensar en borrarla. Solo hace
 * SELECT y solo muestra nombres de tablas, conteos y fechas: ningun dato de
 * contribuyentes.
 *
 *     php BD/inventario_bases.php                    bases del servidor y si este usuario entra
 *     php BD/inventario_bases.php <base>             tablas, registros y ultimas fechas de esa base
 *     php BD/inventario_bases.php <base> <otra>      ademas compara sus conteos con los de otra
 *
 * La conexion sale de DB_PROD_* de config.municipio.php, sin claves por
 * argumento. SOLO POR LINEA DE COMANDOS (en Plesk: "Ejecutar un script PHP",
 * boton "Ejecutar ahora"). La salida es corta porque Plesk la recorta.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta por linea de comandos.');
}

$raiz = dirname(__DIR__);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = dirname($raiz);
}
require_once $raiz . '/business/globals.php';
error_reporting(E_ALL);
set_time_limit(100);

function salir($mensaje)
{
    echo $mensaje . PHP_EOL;
    exit(1);
}

foreach (['DB_PROD_SERVER', 'DB_PROD_USER', 'DB_PROD_PASS', 'DB_PROD_NAME'] as $c) {
    if (!defined($c) || constant($c) === '') {
        salir("DETENIDO: config.municipio.php no define $c.");
    }
}

$link = sqlsrv_connect(DB_PROD_SERVER, [
    'Database' => DB_PROD_NAME, 'UID' => DB_PROD_USER, 'PWD' => DB_PROD_PASS,
    'CharacterSet' => 'UTF-8', 'TrustServerCertificate' => true, 'LoginTimeout' => 15,
    'ReturnDatesAsStrings' => true, 'ApplicationIntent' => 'ReadOnly',
]);
if (!$link) {
    salir('DETENIDO: no se pudo conectar.');
}

function filas($sql, $params = [])
{
    global $link;
    $st = sqlsrv_query($link, $sql, $params, ['QueryTimeout' => 40]);
    if ($st === false) {
        return null;
    }
    $r = [];
    while ($f = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) {
        $r[] = $f;
    }
    return $r;
}

function corchetes($nombre)
{
    return '[' . str_replace(']', ']]', $nombre) . ']';
}

/** Nombre real de la base si existe y este usuario puede entrar. */
function base_valida($nombre)
{
    $f = filas('SELECT name, HAS_DBACCESS(name) AS entra FROM sys.databases WHERE name = ?', [$nombre]);
    if (!$f) {
        salir("La base $nombre no existe o no es visible para este usuario.");
    }
    if (!$f[0]['entra']) {
        salir("Este usuario no puede entrar a $nombre.");
    }
    return $f[0]['name'];
}

function conteos($base)
{
    $b = corchetes($base);
    $r = [];
    foreach (filas("SELECT s.name + '.' + t.name AS tabla, SUM(p.rows) AS n
                      FROM $b.sys.tables t
                      JOIN $b.sys.schemas s ON s.schema_id = t.schema_id
                      JOIN $b.sys.partitions p ON p.object_id = t.object_id AND p.index_id IN (0, 1)
                     GROUP BY s.name, t.name") ?? [] as $f) {
        $r[strtolower($f['tabla'])] = (int) $f['n'];
    }
    arsort($r);
    return $r;
}

if (empty($argv[1])) {
    foreach (filas("SELECT name, HAS_DBACCESS(name) AS entra, CONVERT(char(10), create_date, 23) AS creada
                      FROM sys.databases WHERE database_id > 4 ORDER BY name") ?? [] as $f) {
        echo ($f['entra'] ? '+ ' : '- ') . $f['name'] . ' ' . $f['creada'] . PHP_EOL;
    }
    exit(0);
}

$base = base_valida($argv[1]);
$b = corchetes($base);
$tablas = conteos($base);
$f = filas("SELECT CONVERT(char(10), create_date, 23) AS creada FROM sys.databases WHERE name = ?", [$base]);
$m = filas("SELECT CONVERT(char(10), MAX(modify_date), 23) AS f FROM $b.sys.objects WHERE is_ms_shipped = 0");
echo "$base: " . count($tablas) . ' tablas, ' . array_sum($tablas) . ' registros, creada ' . $f[0]['creada']
    . ', estructura ' . ($m[0]['f'] ?? '-') . PHP_EOL;

/* Desde el ultimo arranque de SQL Server. Puede no haber permiso. */
$u = filas("SELECT CONVERT(char(16), MAX(last_user_update), 120) AS escribio,
                   CONVERT(char(16), MAX(x.leido), 120) AS leyo
              FROM sys.dm_db_index_usage_stats
             CROSS APPLY (SELECT MAX(v) AS leido FROM (VALUES (last_user_seek), (last_user_scan), (last_user_lookup)) AS q(v)) x
             WHERE database_id = DB_ID(?)", [$base]);
echo 'Uso desde el arranque: ' . ($u === null ? 'sin permiso para verlo'
    : 'escritura ' . ($u[0]['escribio'] ?? 'ninguna') . ', lectura ' . ($u[0]['leyo'] ?? 'ninguna')) . PHP_EOL;

if (!empty($argv[2])) {
    $otra = conteos(base_valida($argv[2]));
    $faltan = array_diff_key(array_filter($tablas), $otra);
    $mas = [];
    foreach ($tablas as $t => $n) {
        if (isset($otra[$t]) && $n > $otra[$t]) {
            $mas[] = str_replace('dbo.', '', $t) . " $n/" . $otra[$t];
        }
    }
    echo 'Con datos y que no existen en ' . $argv[2] . ': ' . count($faltan) . ' ' . implode(', ', array_slice(array_keys($faltan), 0, 8)) . PHP_EOL;
    echo 'Con mas registros que alla: ' . count($mas) . ' ' . implode(', ', array_slice($mas, 0, 10)) . PHP_EOL;
    exit(0);
}

$grandes = [];
foreach (array_slice($tablas, 0, 7, true) as $t => $n) {
    $grandes[] = str_replace('dbo.', '', $t) . " $n";
}
echo 'Mayores: ' . implode(', ', $grandes) . PHP_EOL;

/* La fecha mas reciente de cada tabla (sin contar fechas futuras, como vencimientos). */
$fechas = [];
foreach (filas("SELECT s.name AS esquema, t.name AS tabla, c.name AS columna
                  FROM $b.sys.tables t
                  JOIN $b.sys.schemas s ON s.schema_id = t.schema_id
                  JOIN $b.sys.columns c ON c.object_id = t.object_id
                 WHERE c.system_type_id IN (40, 42, 58, 61)") ?? [] as $c) {
    if (empty($tablas[strtolower($c['esquema'] . '.' . $c['tabla'])])) {
        continue;
    }
    $col = corchetes($c['columna']);
    $x = filas("SELECT CONVERT(char(10), MAX($col), 23) AS f FROM $b." . corchetes($c['esquema']) . '.' . corchetes($c['tabla'])
        . " WITH (NOLOCK) WHERE $col <= DATEADD(day, 1, GETDATE())");
    if (!empty($x[0]['f'])) {
        $fechas[$c['tabla'] . '.' . $c['columna']] = $x[0]['f'];
    }
}
arsort($fechas);
$ultimas = [];
foreach (array_slice($fechas, 0, 5, true) as $t => $x) {
    $ultimas[] = "$x $t";
}
echo 'Ultimas fechas: ' . ($ultimas ? implode(', ', $ultimas) : 'no hay') . PHP_EOL;
