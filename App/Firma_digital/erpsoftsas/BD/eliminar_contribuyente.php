<?php
/**
 * ============================================================================
 * ELIMINA UN CONTRIBUYENTE QUE SE INSCRIBIO POR ERROR
 * ============================================================================
 *
 * PARA QUE EXISTE
 *
 * Alcaldia de Paipa, 2026-11-25: un contador se inscribio con SUS datos en vez
 * de los de la empresa y pidieron quitarlo. Un contribuyente con declaraciones
 * presentadas es historia tributaria y no se borra. Este script lo hace solo en
 * el caso seguro: alguien que se inscribio mal y no alcanzo a presentar ni a
 * pagar nada.
 *
 * La conexion sale del config.municipio.php del dominio donde se ejecuta, como
 * BD/aplicar_migraciones.php: no hace falta saber ninguna credencial, y la base
 * es siempre la de ESE municipio.
 *
 * SOLO POR LINEA DE COMANDOS. NUNCA POR URL.
 *
 * QUE HACE
 *
 *   Sin --eliminar (lo normal primero): SOLO LEE. Muestra el contribuyente, su
 *   cuenta y cuantas filas tiene en cada tabla. No escribe nada.
 *
 *   Con --eliminar: guarda una copia de cada fila en ind_eliminados_respaldo
 *   (la crea si no existe) y borra, todo en una transaccion: si algo falla no
 *   se quita nada.
 *
 * SE NIEGA A ELIMINAR SI
 *
 *   - tiene alguna declaracion PRESENTADA o PAGADA (ICA, retencion o autorretencion);
 *   - tiene pagos en linea, pagos manuales o registros de "Ya pagada";
 *   - pago la inscripcion del RIT;
 *   - hay mas de un contribuyente con ese documento (se pide --id);
 *   - con --con-cuenta, la cuenta es de la Alcaldia, o la comparte otro
 *     contribuyente con el mismo documento.
 *
 * Son las mismas reglas del boton "Eliminar" de la pantalla Contribuyentes
 * (2026-12-22): viven en business/class.eliminarContribuyente.php.
 *
 * QUE SE BORRA
 *
 *   Sus borradores con sus actividades y firmas, establecimientos (con sus
 *   actividades, anexos y novedades), actividades del RIT, firmas del RIT,
 *   cobros del RIT sin pagar y el contribuyente. Con --con-cuenta, tambien la
 *   cuenta con la que entra (mismo documento), para que la persona pueda
 *   inscribirse de nuevo con el mismo correo.
 *
 *   Los PDF de los anexos quedan en el disco del servidor: solo se borra su
 *   registro.
 *
 * USO
 *
 *   --documento=<numero>   cedula o NIT, solo numeros, sin digito de verificacion.
 *   --id=<ind_Id>          solo si hay varios contribuyentes con ese documento.
 *   --con-cuenta           borra tambien la cuenta de usuario de ese documento.
 *   --eliminar             SIN esto solo se revisa y NO se escribe nada.
 *
 *   php BD/eliminar_contribuyente.php --documento=12345678 --con-cuenta
 *   php BD/eliminar_contribuyente.php --documento=12345678 --con-cuenta --eliminar
 *
 * EN PLESK: Tareas programadas > Agregar tarea > "Ejecutar un script PHP", la
 * ruta de BD/aplicar_migraciones.php con este nombre, los argumentos de arriba
 * y "Ejecutar ahora" (nunca "Aceptar": no es una tarea para repetir).
 *
 * VUELTA ATRAS: las filas quedan en ind_eliminados_respaldo (elr_Lote es el
 * mismo para todo lo borrado en una corrida), en JSON, tabla por tabla.
 * ============================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta por linea de comandos.');
}

function ec_salir($mensaje, $codigo = 1) { echo rtrim($mensaje) . "\n"; exit($codigo); }
function ec_fila($con, $sql, array $p = []) { return $con->obnerFila($con->consultar($sql, $p)); }
function ec_filas($con, $sql, array $p = [])
{
    $st = $con->consultar($sql, $p);
    $r = [];
    while ($f = $con->obnerFila($st)) { $r[] = $f; }
    return $r;
}
function ec_hay($con, $tabla) { $f = ec_fila($con, "SELECT OBJECT_ID(?, 'U') AS o", ['dbo.' . $tabla]); return $f && $f['o'] !== null; }

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo "\nERROR FATAL: {$e['message']} ({$e['file']}:{$e['line']})\n";
    }
});

/* ---------- argumentos ---------- */
$documento = null; $idPedido = null; $eliminar = false; $conCuenta = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--eliminar') { $eliminar = true; }
    elseif ($a === '--con-cuenta') { $conCuenta = true; }
    elseif (preg_match('/^--documento=(\d{4,15})$/', $a, $m)) { $documento = $m[1]; }
    elseif (preg_match('/^--id=(\d{1,9})$/', $a, $m)) { $idPedido = (int) $m[1]; }
    else { ec_salir("Argumento no reconocido: $a\nUso: --documento=<numero> [--id=<ind_Id>] [--con-cuenta] [--eliminar]"); }
}
if ($documento === null) { ec_salir("Falta --documento=<numero> (solo numeros, sin digito de verificacion).\nSin --eliminar solo se revisa."); }

/* ---------- conexion: la de la aplicacion ---------- */
$raiz = dirname(__DIR__);
if (empty($_SERVER['DOCUMENT_ROOT'])) { $_SERVER['DOCUMENT_ROOT'] = dirname($raiz); }
require_once $raiz . '/business/globals.php';
require_once $raiz . '/business/class.conexionSqlServer.php';
require_once $raiz . '/business/class.eliminarContribuyente.php';
ini_set('display_errors', '1');
error_reporting(E_ALL);
if (function_exists('sqlsrv_configure')) { sqlsrv_configure('WarningsReturnAsErrors', 0); }

$faltan = [];
foreach (['DB_PROD_SERVER', 'DB_PROD_USER', 'DB_PROD_PASS', 'DB_PROD_NAME'] as $c) {
    if (!defined($c) || trim((string) constant($c)) === '') { $faltan[] = $c; }
}
if ($faltan) { ec_salir('No se hizo nada: config.municipio.php no define ' . implode(', ', $faltan) . '.'); }

try {
    $con = \ConexionMysqlUsuariosSqlServer\ConexionSQLServer::getInstance();
    $con->consultar('SET LOCK_TIMEOUT 15000');
    $donde = ec_fila($con, 'SELECT DB_NAME() AS base');
} catch (\Throwable $e) {
    ec_salir("No se pudo conectar a la base de datos del municipio:\n  " . $e->getMessage());
}

echo 'ELIMINAR CONTRIBUYENTE   modo: ' . ($eliminar ? 'ELIMINAR' : 'REVISION, no escribe nada') . "\n";
echo 'Base de datos: ' . $donde['base'] . "\n\n";

/* ---------- el contribuyente ---------- */
$lista = ec_filas($con,
    "SELECT ind_Id, ind_NumeroIdentificacion AS doc,
            LTRIM(RTRIM(ISNULL(ind_PrimerNombre,'') + ' ' + ISNULL(ind_SegundoNombre,'') + ' ' + ISNULL(ind_PrimerApellido,'') + ' ' + ISNULL(ind_SegundoApellido,''))) AS nombre,
            CONVERT(VARCHAR(10), ind_FechaCreacion, 120) AS creado
       FROM ind_contribuyentes WHERE ind_NumeroIdentificacion = ? ORDER BY ind_Id", [$documento]);
if (!$lista) {
    $n = (int) ec_fila($con, 'SELECT COUNT(*) AS n FROM conf_usuarios WHERE usu_NumeroDocumento = ?', [$documento])['n'];
    $resp = ec_hay($con, 'ind_eliminados_respaldo')
        ? ec_fila($con, 'SELECT COUNT(DISTINCT elr_Lote) AS lotes, ISNULL(SUM(elr_Filas), 0) AS filas, CONVERT(VARCHAR(16), MAX(elr_Fecha), 120) AS fecha FROM dbo.ind_eliminados_respaldo WHERE elr_Documento = ?', [$documento])
        : ['lotes' => 0, 'filas' => 0, 'fecha' => null];
    // En revision no es un error: Plesk no muestra la salida de una tarea que termina con error.
    ec_salir("No hay ningun contribuyente con el documento $documento ($n cuenta(s) de usuario con ese documento).
"
           . ((int) $resp['lotes'] > 0 ? "Ya se elimino antes: {$resp['filas']} filas en el respaldo, ultima vez {$resp['fecha']}.
" : '')
           . 'No se hizo nada.', $eliminar ? 1 : 0);
}
if ($idPedido !== null) {
    $lista = array_values(array_filter($lista, function ($f) use ($idPedido) { return (int) $f['ind_Id'] === $idPedido; }));
    if (!$lista) { ec_salir("El --id=$idPedido no corresponde a un contribuyente con el documento $documento. No se hizo nada."); }
}
if (count($lista) > 1) {
    echo "Hay " . count($lista) . " contribuyentes con ese documento. Repita con --id=<ind_Id>:\n";
    foreach ($lista as $f) { echo "  ind_Id {$f['ind_Id']}  {$f['nombre']}  (inscrito {$f['creado']})\n"; }
    ec_salir('No se hizo nada.');
}
$C = (int) $lista[0]['ind_Id'];
echo "Contribuyente: ind_Id $C · {$lista[0]['nombre']} · documento {$lista[0]['doc']} · inscrito {$lista[0]['creado']}\n";

/* ---------- la revision (las reglas: business/class.eliminarContribuyente.php) ---------- */
$herramienta = new \erpsoftsas\EliminarContribuyente($con);
$v = $herramienta->revisar($C, $conCuenta);

if (!$v['cuentas']) { echo "Cuenta de usuario: ninguna con ese documento.\n"; }
foreach ($v['cuentas'] as $u) {
    echo "Cuenta de usuario: usu_Id {$u['usu_Id']} · {$u['usu_Usuario']} · {$u['usu_Correo']} · rol {$u['usu_Rol']} ({$u['rol_Nombre']})"
       . ($u['alcaldia'] ? '  << ES DE LA ALCALDIA' : '') . ($conCuenta ? '  -> se borra' : '  -> se conserva (sin --con-cuenta)') . "\n";
}

echo "\nDeclaraciones:\n";
foreach ($v['declaraciones'] as $d) {
    printf("  %-13s %d en total · %d presentadas · %d pagadas\n", $d['clave'], $d['total'], $d['presentadas'], $d['pagadas']);
}

echo "\nFilas que se borrarian:\n";
foreach ($v['pasos'] as [$t, , $n]) {
    if ($n > 0) { printf("  %-36s %d\n", $t, $n); }
}
echo "  TOTAL: {$v['total']} filas\n";

$impide = array_merge($v['impide'], $conCuenta ? $v['impideCuenta'] : []);
if ($impide) {
    echo "\nNO SE PUEDE ELIMINAR:\n  - " . implode("\n  - ", $impide) . "\n";
    ec_salir('No se hizo nada.', $eliminar ? 1 : 0);
}
if (!$eliminar) {
    ec_salir("\nRevision terminada: no se escribio nada. Nada lo impide; para borrarlo repita con --eliminar.", 0);
}

/* ---------- eliminar ---------- */
try {
    $hecho = $herramienta->eliminar($C, $conCuenta, ['documento' => $documento, 'suyas' => $v['suyas']], ['usuario' => 'consola']);
} catch (\Throwable $e) {
    ec_salir("\nERROR: " . $e->getMessage() . "\nNo se elimino nada (la transaccion se deshizo).");
}
foreach ($hecho['pasos'] as [$t, $n]) { printf("  borrado %-36s %d\n", $t, $n); }

echo "\nELIMINADO: {$hecho['total']} filas. Respaldo en ind_eliminados_respaldo, lote {$hecho['lote']}.\n";
echo "Los PDF de los anexos, si habia, siguen en el disco del servidor.\n";
exit(0);
