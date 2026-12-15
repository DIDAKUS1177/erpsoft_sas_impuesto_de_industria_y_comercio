<?php
/**
 * ============================================================================
 * UNIFICA DOS CONTRIBUYENTES: EL CREADO CON EL DOCUMENTO MAL ESCRITO PASA AL BUENO
 * ============================================================================
 *
 * PARA QUE EXISTE
 *
 * Alcaldia de Paipa, 2026-12-15: se creo un contribuyente con la cedula mal
 * escrita (un digito cambiado) y con el presentaron declaraciones. El
 * bueno ya existia, con su cuenta y sus propias declaraciones. La pantalla no
 * puede unirlos. Este script pasa al bueno todo lo que tiene el equivocado y
 * luego borra el equivocado, que queda vacio.
 *
 * La conexion sale del config.municipio.php del dominio donde se ejecuta, como
 * BD/eliminar_contribuyente.php: no hace falta saber ninguna credencial.
 *
 * SOLO POR LINEA DE COMANDOS. NUNCA POR URL.
 *
 * QUE HACE
 *
 *   Sin --unificar (lo normal primero): SOLO LEE. Muestra los dos
 *   contribuyentes y que se moveria y que se borraria. No escribe nada.
 *
 *   Con --unificar, en UNA transaccion (si algo falla no queda nada hecho):
 *     - pasa al bueno las declaraciones de ICA, retencion y autorretencion del
 *       equivocado (sus actividades, firmas, pagos y soportes cuelgan del id o
 *       del numero de la declaracion, asi que van con ella sin tocarlos);
 *     - pasa al bueno sus establecimientos (con sus actividades, anexos y
 *       novedades, que cuelgan del establecimiento);
 *     - borra lo que es del RIT del equivocado (actividades del RIT, firmas del
 *       RIT, cobros del RIT sin pagar, documentos del RIT) y el contribuyente:
 *       el RIT que vale es el del bueno;
 *     - guarda antes una copia en JSON de cada fila que cambia o se borra en
 *       ind_eliminados_respaldo (mismo elr_Lote para toda la corrida).
 *
 * SE NIEGA SI
 *
 *   - el documento de origen o el de destino no existe, o hay mas de un
 *     contribuyente con uno de ellos (se pide --origen-id / --destino-id);
 *   - son el mismo contribuyente;
 *   - hay una cuenta de usuario con el documento de origen (quedaria sin
 *     contribuyente: hay que revisarla antes);
 *   - el de origen pago la inscripcion del RIT.
 *
 * USO
 *
 *   --origen=<numero>      documento del contribuyente EQUIVOCADO (el que se borra).
 *   --destino=<numero>     documento del contribuyente BUENO (el que queda).
 *   --origen-id=<ind_Id>   solo si hay varios contribuyentes con el documento de origen.
 *   --destino-id=<ind_Id>  solo si hay varios con el documento de destino.
 *   --unificar             SIN esto solo se revisa y NO se escribe nada.
 *   --corto                solo un resumen de pocas lineas (Plesk recorta las
 *                          salidas largas de "Ejecutar ahora").
 *
 *   php BD/unificar_contribuyente.php --origen=12345670 --destino=12345678
 *   php BD/unificar_contribuyente.php --origen=12345670 --destino=12345678 --unificar
 *
 * EN PLESK: Tareas programadas > Agregar tarea > "Ejecutar un script PHP", la
 * ruta de BD/aplicar_migraciones.php con este nombre, los argumentos de arriba
 * y "Ejecutar ahora" (nunca "Aceptar": no es una tarea para repetir).
 *
 * VUELTA ATRAS: en ind_eliminados_respaldo (elr_Lote de la corrida) quedan las
 * filas borradas y, con elr_Tabla "antes:<tabla>", las filas movidas tal como
 * estaban (con el id de contribuyente de origen).
 * ============================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta por linea de comandos.');
}

$UC_CORTO = false;
$UC_RESUMEN = [];
function uc_r($linea) { $GLOBALS['UC_RESUMEN'][] = $linea; }
function uc_salir($mensaje, $codigo = 1)
{
    if ($GLOBALS['UC_CORTO']) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        echo implode("\n", $GLOBALS['UC_RESUMEN']) . "\n";
    }
    echo rtrim($mensaje) . "\n";
    exit($codigo);
}
function uc_fila($con, $sql, array $p = []) { return $con->obnerFila($con->consultar($sql, $p)); }
function uc_filas($con, $sql, array $p = [])
{
    $st = $con->consultar($sql, $p);
    $r = [];
    while ($f = $con->obnerFila($st)) { $r[] = $f; }
    return $r;
}
function uc_hay($con, $tabla) { $f = uc_fila($con, "SELECT OBJECT_ID(?, 'U') AS o", ['dbo.' . $tabla]); return $f && $f['o'] !== null; }
function uc_col($con, $tabla, $col) { $f = uc_fila($con, 'SELECT COL_LENGTH(?, ?) AS c', ['dbo.' . $tabla, $col]); return $f && $f['c'] !== null; }

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo "\nERROR FATAL: {$e['message']} ({$e['file']}:{$e['line']})\n";
    }
});

/* ---------- argumentos ---------- */
$docO = null; $docD = null; $idO = null; $idD = null; $unificar = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--unificar') { $unificar = true; }
    elseif ($a === '--corto') { $UC_CORTO = true; }
    elseif (preg_match('/^--origen=(\d{4,15})$/', $a, $m)) { $docO = $m[1]; }
    elseif (preg_match('/^--destino=(\d{4,15})$/', $a, $m)) { $docD = $m[1]; }
    elseif (preg_match('/^--origen-id=(\d{1,9})$/', $a, $m)) { $idO = (int) $m[1]; }
    elseif (preg_match('/^--destino-id=(\d{1,9})$/', $a, $m)) { $idD = (int) $m[1]; }
    else { uc_salir("Argumento no reconocido: $a\nUso: --origen=<numero> --destino=<numero> [--origen-id=] [--destino-id=] [--unificar]"); }
}
if ($UC_CORTO) { ob_start(); }
if ($docO === null || $docD === null) {
    uc_salir("Faltan --origen=<documento equivocado> y --destino=<documento bueno> (solo numeros, sin DV).\nSin --unificar solo se revisa.");
}

/* ---------- conexion: la de la aplicacion ---------- */
$raiz = dirname(__DIR__);
if (empty($_SERVER['DOCUMENT_ROOT'])) { $_SERVER['DOCUMENT_ROOT'] = dirname($raiz); }
require_once $raiz . '/business/globals.php';
require_once $raiz . '/business/class.conexionSqlServer.php';
ini_set('display_errors', '1');
error_reporting(E_ALL);
if (function_exists('sqlsrv_configure')) { sqlsrv_configure('WarningsReturnAsErrors', 0); }

$faltan = [];
foreach (['DB_PROD_SERVER', 'DB_PROD_USER', 'DB_PROD_PASS', 'DB_PROD_NAME'] as $c) {
    if (!defined($c) || trim((string) constant($c)) === '') { $faltan[] = $c; }
}
if ($faltan) { uc_salir('No se hizo nada: config.municipio.php no define ' . implode(', ', $faltan) . '.'); }

try {
    $con = \ConexionMysqlUsuariosSqlServer\ConexionSQLServer::getInstance();
    $con->consultar('SET LOCK_TIMEOUT 15000');
    $donde = uc_fila($con, 'SELECT DB_NAME() AS base');
} catch (\Throwable $e) {
    uc_salir("No se pudo conectar a la base de datos del municipio:\n  " . $e->getMessage());
}

// En revision, un rechazo no es un error: Plesk no muestra la salida de una tarea que termina con error.
$codNo = $unificar ? 1 : 0;

echo 'UNIFICAR CONTRIBUYENTE   modo: ' . ($unificar ? 'UNIFICAR' : 'REVISION, no escribe nada') . "\n";
echo 'Base de datos: ' . $donde['base'] . "\n\n";

/* ---------- los dos contribuyentes ---------- */
$elegir = function ($doc, $idPedido, $rotulo) use ($con, $codNo) {
    $lista = uc_filas($con,
        "SELECT ind_Id, ind_NumeroIdentificacion AS doc,
                LTRIM(RTRIM(ISNULL(ind_PrimerNombre,'') + ' ' + ISNULL(ind_SegundoNombre,'') + ' ' + ISNULL(ind_PrimerApellido,'') + ' ' + ISNULL(ind_SegundoApellido,''))) AS nombre,
                CONVERT(VARCHAR(10), ind_FechaCreacion, 120) AS creado
           FROM ind_contribuyentes WHERE ind_NumeroIdentificacion = ? ORDER BY ind_Id", [$doc]);
    if ($idPedido !== null) {
        $lista = array_values(array_filter($lista, function ($f) use ($idPedido) { return (int) $f['ind_Id'] === $idPedido; }));
    }
    if (!$lista) { uc_salir("No hay contribuyente $rotulo con el documento $doc" . ($idPedido !== null ? " e id $idPedido" : '') . '. No se hizo nada.', $codNo); }
    if (count($lista) > 1) {
        echo "Hay " . count($lista) . " contribuyentes con el documento $doc. Repita con --$rotulo-id=<ind_Id>:\n";
        foreach ($lista as $f) { echo "  ind_Id {$f['ind_Id']}  {$f['nombre']}  (inscrito {$f['creado']})\n"; }
        uc_salir('No se hizo nada.', $codNo);
    }
    return $lista[0];
};
$fO = $elegir($docO, $idO, 'origen');
$fD = $elegir($docD, $idD, 'destino');
$O = (int) $fO['ind_Id'];
$D = (int) $fD['ind_Id'];
if ($O === $D) { uc_salir('Origen y destino son el mismo contribuyente. No se hizo nada.', $codNo); }

echo "ORIGEN  (se borra): ind_Id $O · {$fO['nombre']} · documento {$fO['doc']} · inscrito {$fO['creado']}\n";
echo "DESTINO (queda):    ind_Id $D · {$fD['nombre']} · documento {$fD['doc']} · inscrito {$fD['creado']}\n";
uc_r(($unificar ? 'UNIFICAR' : 'REVISION') . " {$donde['base']}");
uc_r("origen $O ({$fO['doc']}, {$fO['creado']}) -> destino $D ({$fD['doc']}, {$fD['creado']})");

$impide = [];

/* ---------- cuentas ---------- */
foreach ([[$docO, 'origen'], [$docD, 'destino']] as [$doc, $rot]) {
    $cuentas = uc_filas($con, 'SELECT usu_Id, usu_Usuario, usu_Rol FROM conf_usuarios WHERE usu_NumeroDocumento = ? ORDER BY usu_Id', [$doc]);
    if (!$cuentas) { echo "Cuentas con el documento de $rot: ninguna\n"; }
    foreach ($cuentas as $u) { echo "Cuenta con el documento de $rot: usu_Id {$u['usu_Id']} · {$u['usu_Usuario']} · rol {$u['usu_Rol']}\n"; }
    uc_r("cuentas $rot: " . ($cuentas ? implode(',', array_column($cuentas, 'usu_Id')) : 'ninguna'));
    if ($rot === 'origen' && $cuentas) {
        $impide[] = 'hay ' . count($cuentas) . ' cuenta(s) con el documento de origen: quedarian sin contribuyente (revisarlas antes)';
    }
}

/* ---------- declaraciones: se mueven ---------- */
$modulos = [
    ['ica',          'ind_declaraciones_ica', 'dec'],
    ['reteica',      'ind_reteica',           'ret'],
    ['autorreteica', 'ind_autorreteica',      'aut'],
];
$mover = [];   // [tabla, columna, where]
echo "\nDeclaraciones (origen -> pasan al destino | las que ya tiene el destino):\n";
foreach ($modulos as [$clave, $t, $p]) {
    if (!uc_hay($con, $t)) { continue; }
    $pagado = uc_col($con, $t, "{$p}_Pagado") ? "SUM(CASE WHEN ISNULL({$p}_Pagado, 0) = 1 THEN 1 ELSE 0 END)" : '0';
    $q = "SELECT COUNT(*) AS n, ISNULL(SUM(CASE WHEN ISNULL({$p}_Estado, 0) = 2 THEN 1 ELSE 0 END), 0) AS pres, ISNULL($pagado, 0) AS pag
            FROM $t WHERE {$p}_IdContribuyente = ?";
    $ro = uc_fila($con, $q, [$O]);
    $rd = uc_fila($con, $q, [$D]);
    printf("  %-13s origen %d (%d presentadas, %d pagadas) | destino %d (%d presentadas, %d pagadas)\n",
        $clave, $ro['n'], $ro['pres'], $ro['pag'], $rd['n'], $rd['pres'], $rd['pag']);
    $corto = [];
    $anio = uc_col($con, $t, "{$p}_Anio") ? "{$p}_Anio" : (uc_col($con, $t, "{$p}_AnioDeclaracion") ? "{$p}_AnioDeclaracion" : 'NULL');
    $per  = uc_col($con, $t, "{$p}_Periodo") ? "{$p}_Periodo" : 'NULL';
    foreach (uc_filas($con, "SELECT {$p}_Id AS id, {$p}_NumeroDeclaracion AS num, $anio AS anio, $per AS per, ISNULL({$p}_Estado, 0) AS est
                               FROM $t WHERE {$p}_IdContribuyente = ? ORDER BY {$p}_Id", [$O]) as $d) {
        $num = ((int) $d['num'] < 0 || $d['num'] === null) ? 'sin numero (borrador)' : 'N° ' . $d['num'];
        echo "      id {$d['id']} · $num · año {$d['anio']}" . ($d['per'] !== null ? " periodo {$d['per']}" : '') . ' · ' . ((int) $d['est'] === 2 ? 'presentada' : 'borrador') . "\n";
        $corto[] = ((int) $d['num'] > 0 ? $d['num'] : 'borr') . '/' . $d['anio'] . ($d['per'] !== null ? '-' . $d['per'] : '') . '/' . ((int) $d['est'] === 2 ? 'pres' : 'borr');
    }
    uc_r("$clave: origen " . ($corto ? implode(' ', $corto) : '0') . " | destino {$rd['n']} ({$rd['pres']} pres, {$rd['pag']} pag)");
    $mover[] = [$t, "{$p}_IdContribuyente", "{$p}_IdContribuyente = $O"];
}

/* ---------- establecimientos: se mueven con lo que cuelga de ellos ---------- */
$estO = "(SELECT est_Id FROM ind_establecimientos WHERE est_IdContribuyente = $O)";
$nEstO = (int) uc_fila($con, 'SELECT COUNT(*) AS n FROM ind_establecimientos WHERE est_IdContribuyente = ?', [$O])['n'];
$nEstD = (int) uc_fila($con, 'SELECT COUNT(*) AS n FROM ind_establecimientos WHERE est_IdContribuyente = ?', [$D])['n'];
echo "\nEstablecimientos: origen $nEstO (pasan al destino) | destino $nEstD\n";
uc_r("establecimientos: origen $nEstO | destino $nEstD");
$hayAnxContrib = uc_hay($con, 'ind_establecimiento_anexos') && uc_col($con, 'ind_establecimiento_anexos', 'anx_IdContribuyente');
if ($hayAnxContrib) {
    // Primero los anexos (la condicion usa los establecimientos todavia en el origen).
    $mover[] = ['ind_establecimiento_anexos', 'anx_IdContribuyente', "anx_IdContribuyente = $O AND anx_IdEstablecimiento IN $estO"];
}
$mover[] = ['ind_establecimientos', 'est_IdContribuyente', "est_IdContribuyente = $O"];

/* ---------- RIT del origen: se borra (vale el del destino) ---------- */
if (uc_hay($con, 'ind_rit_cobros')) {
    $n = (int) uc_fila($con, 'SELECT COUNT(*) AS n FROM ind_rit_cobros WHERE rit_IdContribuyente = ? AND ISNULL(rit_Pagado, 0) = 1', [$O])['n'];
    if ($n > 0) { $impide[] = 'el origen pago la inscripcion del RIT'; }
}
$borrar = [];
if ($hayAnxContrib) {
    $borrar[] = ['ind_establecimiento_anexos', "anx_IdContribuyente = $O AND (anx_IdEstablecimiento IS NULL OR anx_IdEstablecimiento NOT IN $estO)"];
}
$borrar[] = ['ind_actividad_contribuyente', "atc_IdContribuyente = $O"];
$borrar[] = ['ind_rit_firmas', "rif_IdContribuyente = $O"];
$borrar[] = ['ind_rit_cobros', "rit_IdContribuyente = $O"];
$borrar[] = ['ind_contribuyentes', "ind_Id = $O"];

$mover = array_values(array_filter($mover, function ($p) use ($con) { return uc_hay($con, $p[0]); }));
$borrar = array_values(array_filter($borrar, function ($p) use ($con) { return uc_hay($con, $p[0]); }));

echo "\nSe moverian al destino:\n";
$totM = 0;
foreach ($mover as $i => [$t, $c, $w]) {
    $n = (int) uc_fila($con, "SELECT COUNT(*) AS n FROM $t WHERE $w")['n'];
    $mover[$i][3] = $n;
    $totM += $n;
    if ($n > 0) { printf("  %-32s %d\n", $t, $n); }
}
echo "  TOTAL: $totM filas\n";

echo "\nSe borrarian (RIT del origen y el contribuyente):\n";
$totB = 0;
foreach ($borrar as $i => [$t, $w]) {
    $n = (int) uc_fila($con, "SELECT COUNT(*) AS n FROM $t WHERE $w")['n'];
    $borrar[$i][2] = $n;
    $totB += $n;
    if ($n > 0) { printf("  %-32s %d\n", $t, $n); }
}
echo "  TOTAL: $totB filas\n";
$ritD = (int) uc_fila($con, 'SELECT COUNT(*) AS n FROM ind_actividad_contribuyente WHERE atc_IdContribuyente = ?', [$D])['n'];
echo "  (el destino tiene $ritD actividad(es) en su RIT)\n";
$detB = [];
foreach ($borrar as $b) { if ($b[2] > 0) { $detB[] = $b[0] . '=' . $b[2]; } }
uc_r("mover $totM filas, borrar $totB (" . implode(' ', $detB) . "); RIT del destino: $ritD actividades");

if ($impide) {
    echo "\nNO SE PUEDE UNIFICAR:\n  - " . implode("\n  - ", $impide) . "\n";
    uc_r('NO SE PUEDE: ' . implode('; ', $impide));
    uc_salir('No se hizo nada.', $codNo);
}
if (!$unificar) {
    uc_salir("\nRevision terminada: no se escribio nada. Nada lo impide; para unificar repita con --unificar.", 0);
}

/* ---------- unificar ---------- */
try {
    $con->consultar('SET QUOTED_IDENTIFIER ON');
    $con->consultar('SET ANSI_NULLS ON');
    $con->consultar('SET XACT_ABORT ON');
    if (!uc_hay($con, 'ind_eliminados_respaldo')) {
        $con->consultar("CREATE TABLE dbo.ind_eliminados_respaldo (
            elr_Id        INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_ind_eliminados_respaldo PRIMARY KEY,
            elr_Lote      VARCHAR(40)   NOT NULL,
            elr_Fecha     DATETIME2(0)  NOT NULL CONSTRAINT DF_elr_Fecha DEFAULT (GETDATE()),
            elr_Documento VARCHAR(20)   NOT NULL,
            elr_Tabla     VARCHAR(80)   NOT NULL,
            elr_Filas     INT           NOT NULL,
            elr_Datos     NVARCHAR(MAX) NULL)");
    }
    $lote = 'unificar-' . $docO . '-' . date('Ymd-His');   // <= 40 caracteres
    $respaldar = function ($t, $w, $n, $rotulo) use ($con, $lote, $docO) {
        $con->consultar(
            "INSERT INTO dbo.ind_eliminados_respaldo (elr_Lote, elr_Documento, elr_Tabla, elr_Filas, elr_Datos)
             SELECT ?, ?, ?, ?, (SELECT * FROM $t WHERE $w FOR JSON PATH, INCLUDE_NULL_VALUES)",
            [$lote, $docO, $rotulo, $n]);
    };

    $con->begin();
    echo "\n";
    foreach ($mover as [$t, $c, $w, $n]) {
        if ($n === 0) { continue; }
        $respaldar($t, $w, $n, "antes:$t");
        $r = uc_fila($con, "SET NOCOUNT ON; UPDATE $t SET $c = $D WHERE $w; SELECT @@ROWCOUNT AS n;");
        if ((int) $r['n'] !== $n) { throw new \RuntimeException("$t: se esperaban $n filas y se movieron {$r['n']} (alguien la modifico mientras tanto)"); }
        printf("  movido  %-32s %d\n", $t, $n);
        uc_r("movido $t $n");
    }
    foreach ($borrar as [$t, $w, $n]) {
        if ($n === 0) { continue; }
        $respaldar($t, $w, $n, $t);
        $r = uc_fila($con, "SET NOCOUNT ON; DELETE FROM $t WHERE $w; SELECT @@ROWCOUNT AS n;");
        if ((int) $r['n'] !== $n) { throw new \RuntimeException("$t: se esperaban $n filas y se borraron {$r['n']} (alguien la modifico mientras tanto)"); }
        printf("  borrado %-32s %d\n", $t, $n);
        uc_r("borrado $t $n");
    }
    // Comprobacion: el origen ya no existe y nada quedo apuntandole.
    $queda = (int) uc_fila($con, 'SELECT COUNT(*) AS n FROM ind_contribuyentes WHERE ind_Id = ?', [$O])['n'];
    foreach ($mover as [$t, $c]) {
        $queda += (int) uc_fila($con, "SELECT COUNT(*) AS n FROM $t WHERE $c = ?", [$O])['n'];
    }
    if ($queda !== 0) { throw new \RuntimeException("la comprobacion final no cuadra (quedan $queda filas del origen)"); }
    $con->commit();
} catch (\Throwable $e) {
    try { $con->rollback(); } catch (\Throwable $e2) { /* ya no habia transaccion */ }
    uc_salir("\nERROR: " . $e->getMessage() . "\nNo se hizo nada (la transaccion se deshizo).");
}

uc_salir("\nUNIFICADO: $totM filas pasaron al contribuyente $D y $totB se borraron. Respaldo en ind_eliminados_respaldo, lote $lote.\n"
       . "Los PDF de los anexos, si habia, siguen en el disco del servidor.", 0);
