<?php
/**
 * Prueba de la migración 062: cada recibo de pago que se genera queda anotado en
 * ind_recibos_pago con sus intereses de mora, su total, el "pague antes de" y quién lo generó.
 *
 * Uso (dentro del contenedor web):
 *     docker exec -w /var/www/html/erpsoftsas erpsoftsas_web_completo php pruebas/probar_recibos_generados.php
 *
 * Crea una retención presentada del usuario pruebaica (con valor a pagar), genera recibos como
 * administrador y como contribuyente y borra todo lo que crea. Se NIEGA a correr en las bases
 * de los municipios.
 */

if (PHP_SAPI !== 'cli') { exit('Solo por línea de comandos.'); }

$raiz = dirname(__DIR__);
$_SERVER['DOCUMENT_ROOT'] = dirname($raiz);

if (($argv[1] ?? '') === '--peticion') {
    if (!function_exists('fsockopen'))            { function fsockopen()            { return false; } }
    if (!function_exists('pfsockopen'))           { function pfsockopen()           { return false; } }
    if (!function_exists('stream_socket_client')) { function stream_socket_client() { return false; } }

    $cfg = json_decode(stream_get_contents(STDIN), true);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SCRIPT_FILENAME'] = (string) $cfg['destino'];
    session_save_path($cfg['sesiones']);
    @session_start();
    $_SESSION = $cfg['sesion'];
    $_GET = $cfg['get'];
    $_REQUEST = $_GET;
    include_once $raiz . '/business/globals.php';
    ob_start();
    register_shutdown_function(function () { echo ob_get_clean(); });
    include $cfg['destino'];
    exit(0);
}

error_reporting(E_ALL);
include_once $_SERVER['DOCUMENT_ROOT'] . '/erpsoftsas/business/globals.php';
include_once SERVER . '/business/class.conexionSqlServer.php';
include_once SERVER . '/business/class.reciboGenerado.php';
ini_set('display_errors', '1');

use erpsoftsas\ReciboGenerado;

$ok = 0;
$fallas = [];
function prueba($nombre, $condicion, $detalle = '')
{
    global $ok, $fallas;
    if ($condicion) { $ok++; echo "  ok   $nombre\n"; return true; }
    $fallas[] = $nombre;
    $d = is_string($detalle) ? $detalle : json_encode($detalle, JSON_UNESCAPED_UNICODE);
    echo "  FALLA $nombre" . ($d !== '' ? '  -> ' . mb_substr($d, 0, 600) : '') . "\n";
    return false;
}
function seccion($t) { echo "\n== $t\n"; }

$con = \ConexionMysqlUsuariosSqlServer\ConexionSQLServer::getInstance();
function uno($sql, array $p = []) { global $con; return $con->obnerFila($con->consultar($sql, $p)); }
function ejec($sql, array $p = []) { global $con; $con->consultar($sql, $p); }

$base = uno('SELECT DB_NAME() AS b')['b'];
if (preg_match('/^erpsofts_ind_comercio_/i', (string) $base)) {
    exit("Se niega a correr: la base '$base' se llama como las de los municipios. Use una copia local.\n");
}
echo "Base: $base\n";
if (!ReciboGenerado::hayTabla($con)) { exit("Falta la migración 062 (ind_recibos_pago).\n"); }

$dirSesiones = sys_get_temp_dir() . '/sesiones_prueba_recibos_062';
@mkdir($dirSesiones, 0777, true);

/** Pide el recibo como lo pide el navegador. Devuelve lo que contesta (el PDF o un aviso). */
function recibo(array $get, array $ses)
{
    global $dirSesiones, $raiz;
    $cfg = ['destino' => $raiz . '/extensiones/reciboPago.php', 'sesion' => $ses, 'get' => $get, 'sesiones' => $dirSesiones];
    $cmd = [PHP_BINARY, '-d', 'disable_functions=stream_socket_client,fsockopen,pfsockopen', __FILE__, '--peticion'];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $raiz);
    fwrite($pipes[0], json_encode($cfg));
    fclose($pipes[0]);
    $salida = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($proc);
    return (string) $salida;
}
function esPdf($s) { return strncmp($s, '%PDF', 4) === 0; }
function filas($id)
{
    global $con;
    $st = $con->consultar("SELECT rcp_Id, rcp_Numero, rcp_Subtotal, rcp_Intereses, rcp_Total, rcp_IdUsuario,
                                  CONVERT(varchar(10), rcp_PagueAntesDe, 23) AS vence,
                                  CONVERT(varchar(19), rcp_Fecha, 120) AS fecha
                             FROM ind_recibos_pago WHERE rcp_Modulo = 'reteica' AND rcp_IdDeclaracion = ? ORDER BY rcp_Id", [$id]);
    $r = [];
    while ($f = $con->obnerFila($st)) { $r[] = $f; }
    return $r;
}

/* ---------- datos de la prueba ---------- */
$u = uno("SELECT usu_Id, usu_NumeroDocumento FROM conf_usuarios WHERE usu_Usuario = 'pruebaica'");
if (!$u) { exit("No existe el usuario de prueba pruebaica.\n"); }
$idContrib = (int) $u['usu_Id'];
$admin = uno("SELECT usu_Id FROM conf_usuarios WHERE usu_Usuario = 'administrador'");
if (!$admin) { exit("No existe el usuario administrador.\n"); }
$idAdmin = (int) $admin['usu_Id'];
$c = uno('SELECT TOP 1 ind_Id FROM ind_contribuyentes WHERE ind_NumeroIdentificacion = ? ORDER BY ind_Id', [$u['usu_NumeroDocumento']]);
if (!$c) { exit("pruebaica no tiene contribuyente.\n"); }
$idC = (int) $c['ind_Id'];

// Una retención presentada, sin pagar y con $250.000 a pagar, en un período libre.
$anio = (int) date('Y') - 3;
$periodo = 0;
for ($p = 12; $p >= 1; $p--) {
    if (!uno('SELECT 1 AS x FROM ind_reteica WHERE ret_IdContribuyente = ? AND ret_Anio = ? AND ret_Periodo = ?', [$idC, $anio, $p])) {
        $periodo = $p; break;
    }
}
if (!$periodo) { exit("El contribuyente tiene los doce meses de $anio ocupados: la prueba no los toca.\n"); }

$numero = '9' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
$con->consultar(
    "INSERT INTO ind_reteica (ret_IdContribuyente, ret_Anio, ret_Periodo, ret_NumeroDeclaracion, ret_Estado,
                              ret_FechaPresentacion, ret_ValorConcepto14, ret_ValorConcepto17)
     VALUES (?, ?, ?, ?, 2, GETDATE(), 250000, 250000)",
    [$idC, $anio, $periodo, $numero]
);
$idDecl = (int) (uno('SELECT MAX(ret_Id) AS id FROM ind_reteica WHERE ret_IdContribuyente = ? AND ret_NumeroDeclaracion = ?', [$idC, $numero])['id'] ?? 0);
if (!$idDecl) { exit("No se pudo crear la retención de prueba.\n"); }

function limpiar_todo()
{
    global $idDecl;
    ejec("DELETE FROM ind_recibos_pago WHERE rcp_Modulo = 'reteica' AND rcp_IdDeclaracion = ?", [$idDecl]);
    ejec('DELETE FROM ind_reteica WHERE ret_Id = ?', [$idDecl]);
}
register_shutdown_function('limpiar_todo');

$sesAdmin   = ['id_usuario' => $idAdmin];
$sesContrib = ['id_usuario' => $idContrib];
$hoy = (new DateTime('now', new DateTimeZone('America/Bogota')))->format('Y-m-d');

/* ====================================================================== */
seccion('A. La casilla de los intereses todavía no es un recibo');
$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl], $sesAdmin);
prueba('a la Alcaldía le pide los intereses antes de generar', !esPdf($r) && strpos($r, 'Intereses de mora') !== false, $r);
prueba('pedir la casilla no anota nada', count(filas($idDecl)) === 0, filas($idDecl));

/* ====================================================================== */
seccion('B. La Alcaldía genera el recibo con intereses');
$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl, 'intereses' => '12.000'], $sesAdmin);
prueba('sale el PDF', esPdf($r), $r);
$f = filas($idDecl);
prueba('queda una fila', count($f) === 1, $f);
$a = $f[0] ?? [];
prueba('con los intereses escritos', isset($a['rcp_Intereses']) && (float) $a['rcp_Intereses'] === 12000.0, $a);
prueba('con el valor de la declaración', isset($a['rcp_Subtotal']) && (float) $a['rcp_Subtotal'] === 250000.0, $a);
prueba('con el total del recibo', isset($a['rcp_Total']) && (float) $a['rcp_Total'] === 262000.0, $a);
prueba('con el número impreso', ($a['rcp_Numero'] ?? '') === $numero, $a);
prueba('con quien lo generó', (int) ($a['rcp_IdUsuario'] ?? 0) === $idAdmin, $a);
prueba('con un "pague antes de" de hoy en adelante', ($a['vence'] ?? '') >= $hoy, $a);
prueba('con la fecha de hoy en Colombia', substr((string) ($a['fecha'] ?? ''), 0, 10) === $hoy, $a);

/* ====================================================================== */
seccion('C. Varios recibos de la misma declaración');
$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl, 'intereses' => '12.000'], $sesAdmin);
prueba('el mismo recibo pedido otra vez sale igual', esPdf($r), $r);
prueba('y no se anota dos veces seguidas', count(filas($idDecl)) === 1, filas($idDecl));

$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl, 'intereses' => '15000'], $sesAdmin);
$f = filas($idDecl);
prueba('con otros intereses queda otra fila', esPdf($r) && count($f) === 2, $f);
$ult = ReciboGenerado::ultimo($con, 'RETEICA', $idDecl);
prueba('el vigente es el último', $ult && (float) $ult['rcp_Intereses'] === 15000.0 && (float) $ult['rcp_Total'] === 265000.0, $ult);

$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl, 'intereses' => '0'], $sesAdmin);
$ult = ReciboGenerado::ultimo($con, 'RETEICA', $idDecl);
prueba('un recibo sin intereses también se anota, en 0', esPdf($r) && $ult && (float) $ult['rcp_Intereses'] === 0.0
    && (float) $ult['rcp_Total'] === 250000.0 && count(filas($idDecl)) === 3, $ult);

/* ====================================================================== */
seccion('D. El contribuyente');
$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl], $sesContrib);
$ult = ReciboGenerado::ultimo($con, 'RETEICA', $idDecl);
prueba('su recibo queda con su cuenta', esPdf($r) && $ult && (int) $ult['rcp_IdUsuario'] === $idContrib
    && (float) $ult['rcp_Intereses'] === 0.0 && count(filas($idDecl)) === 4, [$ult, mb_substr($r, 0, 200)]);
$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl, 'intereses' => '5000'], $sesContrib);
prueba('no puede poner intereses en una retención, y el rechazo no anota nada', !esPdf($r) && count(filas($idDecl)) === 4, mb_substr($r, 0, 200));

/* ====================================================================== */
seccion('E. Lo que no genera recibo no anota');
$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl, 'intereses' => 'abc'], $sesAdmin);
prueba('intereses no válidos', !esPdf($r) && count(filas($idDecl)) === 4, mb_substr($r, 0, 200));
$r = recibo(['modulo' => 'RETEICA', 'id' => $idDecl, 'intereses' => '1000'], []);
prueba('sin sesión', !esPdf($r) && count(filas($idDecl)) === 4, mb_substr($r, 0, 200));
prueba('un módulo que no existe no se anota', ReciboGenerado::anotar($con, 'PREDIAL', $idDecl, '1', 1, 0, 1, $hoy, $idAdmin) === false
    && count(filas($idDecl)) === 4);

echo "\n$ok de " . ($ok + count($fallas)) . "\n";
if ($fallas) { echo "FALLARON:\n  - " . implode("\n  - ", $fallas) . "\n"; exit(1); }
