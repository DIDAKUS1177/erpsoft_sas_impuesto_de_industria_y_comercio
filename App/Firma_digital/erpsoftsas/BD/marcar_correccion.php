<?php
/**
 * ============================================================================
 * MARCA UNA DECLARACION YA PRESENTADA COMO CORRECCION DE OTRA
 * ============================================================================
 *
 * PARA QUE EXISTE
 *
 * Alcaldia de Paipa, 2026-12-17: un contribuyente presento dos veces la misma
 * declaracion del mismo periodo como "Inicial" (no uso el boton Corregir). La
 * Alcaldia pidio que la segunda quede como CORRECCION de la primera. En el
 * sistema una correccion es la declaracion que anota el numero de la que
 * corrige (columna Corrige / DeclaracionCorrige): con eso el listado muestra
 * "Correccion de la N° X" en una y "Corregida por la N° Y" en la otra, y el PDF
 * marca CORRECCION con el numero. Es lo mismo que deja el boton Corregir.
 *
 * La conexion sale del config.municipio.php del dominio donde se ejecuta, como
 * BD/unificar_contribuyente.php: no hace falta saber ninguna credencial.
 *
 * SOLO POR LINEA DE COMANDOS. NUNCA POR URL.
 *
 * QUE HACE
 *
 *   Sin --aplicar (lo normal primero): SOLO LEE. Muestra las dos declaraciones
 *   y si algo impide marcarla. No escribe nada.
 *
 *   Con --aplicar, en UNA transaccion: guarda la fila como estaba en
 *   ind_eliminados_respaldo (elr_Tabla "antes:<tabla>") y anota en la
 *   declaracion --numero el numero de --corrige. No cambia valores, firmas,
 *   fechas, pagos ni el numero de ninguna de las dos.
 *
 *   Con --deshacer: quita la marca (solo si hoy dice exactamente --corrige).
 *
 * SE NIEGA SI
 *
 *   - alguno de los dos numeros no existe en ese impuesto, o esta repetido;
 *   - no son del mismo contribuyente, del mismo año y del mismo periodo;
 *   - alguna de las dos no esta presentada o ya esta pagada;
 *   - la que se corrige se presento despues que la otra;
 *   - --numero ya corrige a otra declaracion, o --corrige ya tiene otra
 *     correccion presentada o en curso (quedarian dos correcciones hermanas).
 *
 * USO
 *
 *   --modulo=ica|reteica|autorreteica
 *   --numero=<N°>    la que queda como CORRECCION (la presentada despues).
 *   --corrige=<N°>   la que corrige (la presentada antes).
 *   --aplicar        SIN esto solo se revisa y NO se escribe nada.
 *   --deshacer       quita la marca puesta antes.
 *
 *   php BD/marcar_correccion.php --modulo=reteica --numero=2026200002 --corrige=2026200001
 *   php BD/marcar_correccion.php --modulo=reteica --numero=2026200002 --corrige=2026200001 --aplicar
 *
 * EN PLESK: Tareas programadas > Agregar tarea > "Ejecutar un script PHP", la
 * ruta de BD/aplicar_migraciones.php con este nombre, los argumentos de arriba
 * y "Ejecutar ahora" (nunca "Aceptar": no es una tarea para repetir). Plesk
 * recorta las salidas largas: este script imprime pocas lineas.
 * ============================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta por linea de comandos.');
}

function mc_salir($mensaje, $codigo = 1) { echo rtrim($mensaje) . "\n"; exit($codigo); }
function mc_fila($con, $sql, array $p = []) { return $con->obnerFila($con->consultar($sql, $p)); }
function mc_filas($con, $sql, array $p = [])
{
    $st = $con->consultar($sql, $p);
    $r = [];
    while ($f = $con->obnerFila($st)) { $r[] = $f; }
    return $r;
}
function mc_hay($con, $tabla) { $f = mc_fila($con, "SELECT OBJECT_ID(?, 'U') AS o", ['dbo.' . $tabla]); return $f && $f['o'] !== null; }
function mc_fecha($v)
{
    if ($v instanceof \DateTimeInterface) { return $v->format('Y-m-d H:i'); }
    return $v === null ? '(sin fecha)' : substr((string) $v, 0, 16);
}

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo "\nERROR FATAL: {$e['message']} ({$e['file']}:{$e['line']})\n";
    }
});

/* ---------- argumentos ---------- */
$MODULOS = [
    // clave => [tabla, prefijo, columna del año, columna del periodo (null = anual), columna que corrige]
    'ica'          => ['ind_declaraciones_ica', 'dec', 'dec_AnioDeclaracion', null,          'dec_DeclaracionCorrige'],
    'reteica'      => ['ind_reteica',           'ret', 'ret_Anio',            'ret_Periodo', 'ret_Corrige'],
    'autorreteica' => ['ind_autorreteica',      'aut', 'aut_Anio',            'aut_Periodo', 'aut_Corrige'],
];
$modulo = null; $numN = null; $numM = null; $aplicar = false; $deshacer = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--aplicar') { $aplicar = true; }
    elseif ($a === '--deshacer') { $deshacer = true; }
    elseif (preg_match('/^--modulo=(ica|reteica|autorreteica)$/', $a, $m)) { $modulo = $m[1]; }
    elseif (preg_match('/^--numero=(\d{1,15})$/', $a, $m)) { $numN = $m[1]; }
    elseif (preg_match('/^--corrige=(\d{1,15})$/', $a, $m)) { $numM = $m[1]; }
    else { mc_salir("Argumento no reconocido: $a\nUso: --modulo=ica|reteica|autorreteica --numero=<N°> --corrige=<N°> [--aplicar | --deshacer]"); }
}
if ($modulo === null || $numN === null || $numM === null) {
    mc_salir("Faltan --modulo, --numero (la que queda como correccion) y --corrige (la que corrige).\nSin --aplicar solo se revisa.");
}
if ($aplicar && $deshacer) { mc_salir('Use --aplicar o --deshacer, no los dos.'); }
if ($numN === $numM) { mc_salir('--numero y --corrige son la misma declaracion. No se hizo nada.'); }
[$T, $p, $cAnio, $cPer, $cCor] = $MODULOS[$modulo];
$escribe = $aplicar || $deshacer;
$codNo = $escribe ? 1 : 0;   // en revision un rechazo no es error: Plesk no muestra la salida de una tarea con error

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
if ($faltan) { mc_salir('No se hizo nada: config.municipio.php no define ' . implode(', ', $faltan) . '.'); }

try {
    $con = \ConexionMysqlUsuariosSqlServer\ConexionSQLServer::getInstance();
    $con->consultar('SET LOCK_TIMEOUT 15000');
    $donde = mc_fila($con, 'SELECT DB_NAME() AS base');
} catch (\Throwable $e) {
    mc_salir("No se pudo conectar a la base de datos del municipio:\n  " . $e->getMessage());
}
if (!mc_hay($con, $T)) { mc_salir("La base {$donde['base']} no tiene la tabla $T. No se hizo nada."); }

echo 'MARCAR CORRECCION ' . $modulo . '   modo: ' . ($aplicar ? 'APLICAR' : ($deshacer ? 'DESHACER' : 'REVISION, no escribe nada')) . "   base: {$donde['base']}\n";

/* ---------- las dos declaraciones ---------- */
$sel = "SELECT {$p}_Id AS id, {$p}_NumeroDeclaracion AS num, {$p}_IdContribuyente AS contrib, $cAnio AS anio, "
     . ($cPer ? "$cPer AS per" : 'NULL AS per') . ", ISNULL({$p}_Estado, 0) AS est, ISNULL({$p}_Pagado, 0) AS pag,
          {$p}_FechaPresentacion AS fpres, $cCor AS corrige
     FROM dbo.$T WHERE {$p}_NumeroDeclaracion = ?";
$leer = function ($num, $rotulo) use ($con, $sel, $codNo) {
    $l = mc_filas($con, $sel, [$num]);
    if (!$l) { mc_salir("No hay declaracion N° $num ($rotulo) en este impuesto. No se hizo nada.", $codNo); }
    if (count($l) > 1) { mc_salir('El N° ' . $num . ' esta ' . count($l) . ' veces en este impuesto. No se hizo nada.', $codNo); }
    return $l[0];
};
$N = $leer($numN, '--numero');
$M = $leer($numM, '--corrige');
$ver = function ($f, $rot) {
    $estado = (int) $f['est'] === 2 ? ((int) $f['pag'] === 1 ? 'pagada' : 'presentada sin pagar') : 'NO presentada';
    echo "$rot N° {$f['num']}: contribuyente {$f['contrib']}, año {$f['anio']}" . ($f['per'] !== null ? ", periodo {$f['per']}" : '')
       . ", $estado, presentada " . mc_fecha($f['fpres']) . ', corrige a: ' . ($f['corrige'] ? $f['corrige'] : 'ninguna') . "\n";
};
$ver($M, 'Original  ');
$ver($N, 'Correccion');

/* ---------- deshacer ---------- */
if ($deshacer) {
    if ((string) $N['corrige'] !== (string) $M['num']) {
        mc_salir("La N° {$N['num']} no esta marcada como correccion de la N° {$M['num']}. No se hizo nada.");
    }
    try {
        $con->begin();
        $r = mc_fila($con, "SET NOCOUNT ON; UPDATE dbo.$T SET $cCor = NULL WHERE {$p}_Id = ? AND $cCor = ?; SELECT @@ROWCOUNT AS n;", [(int) $N['id'], $M['num']]);
        if ((int) $r['n'] !== 1) { throw new \RuntimeException('se esperaba 1 fila y cambiaron ' . $r['n']); }
        $con->commit();
    } catch (\Throwable $e) {
        try { $con->rollback(); } catch (\Throwable $e2) { }
        mc_salir("ERROR: " . $e->getMessage() . "\nNo se hizo nada (la transaccion se deshizo).");
    }
    mc_salir("DESHECHO: la N° {$N['num']} vuelve a ser Inicial.", 0);
}

/* ---------- que lo impide ---------- */
$impide = [];
if ((string) $N['corrige'] === (string) $M['num']) {
    mc_salir("Ya esta hecho: la N° {$N['num']} ya es correccion de la N° {$M['num']}. No se escribio nada.", 0);
}
if ($N['corrige']) { $impide[] = "la N° {$N['num']} ya es correccion de la N° {$N['corrige']}"; }
if ((string) $M['corrige'] === (string) $N['num']) { $impide[] = "la N° {$M['num']} es correccion de la N° {$N['num']} (seria al reves)"; }
if ((int) $N['contrib'] !== (int) $M['contrib']) { $impide[] = 'no son del mismo contribuyente'; }
if ((int) $N['anio'] !== (int) $M['anio']) { $impide[] = 'no son del mismo año'; }
if ((string) $N['per'] !== (string) $M['per']) { $impide[] = 'no son del mismo periodo'; }
foreach ([$N, $M] as $f) {
    if ((int) $f['est'] !== 2) { $impide[] = "la N° {$f['num']} no esta presentada"; }
    if ((int) $f['pag'] === 1) { $impide[] = "la N° {$f['num']} ya esta pagada (decidalo a mano)"; }
}
$tN = $N['fpres'] instanceof \DateTimeInterface ? $N['fpres']->getTimestamp() : strtotime((string) $N['fpres']);
$tM = $M['fpres'] instanceof \DateTimeInterface ? $M['fpres']->getTimestamp() : strtotime((string) $M['fpres']);
if ($tN !== false && $tM !== false && ($tM > $tN || ($tM === $tN && (int) $M['id'] > (int) $N['id']))) {
    $impide[] = "la N° {$M['num']} se presento despues que la N° {$N['num']} (la correccion es la mas reciente)";
}
$hermanas = mc_filas($con, "SELECT {$p}_Id AS id, ISNULL(CAST({$p}_NumeroDeclaracion AS VARCHAR(20)), '(borrador)') AS num
                              FROM dbo.$T WHERE $cCor = ? AND {$p}_Id <> ?", [$M['num'], (int) $N['id']]);
foreach ($hermanas as $h) { $impide[] = "la N° {$M['num']} ya tiene otra correccion: {$h['num']} (id {$h['id']})"; }

if ($impide) { mc_salir("NO se puede marcar:\n  - " . implode("\n  - ", $impide) . "\nNo se escribio nada.", $codNo); }
if (!$aplicar) {
    mc_salir("Revision terminada: no se escribio nada. Nada lo impide; para marcarla repita con --aplicar.", 0);
}

/* ---------- aplicar ---------- */
try {
    $con->consultar('SET QUOTED_IDENTIFIER ON');
    $con->consultar('SET ANSI_NULLS ON');
    $con->consultar('SET XACT_ABORT ON');
    if (!mc_hay($con, 'ind_eliminados_respaldo')) {
        $con->consultar("CREATE TABLE dbo.ind_eliminados_respaldo (
            elr_Id        INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_ind_eliminados_respaldo PRIMARY KEY,
            elr_Lote      VARCHAR(40)   NOT NULL,
            elr_Fecha     DATETIME2(0)  NOT NULL CONSTRAINT DF_elr_Fecha DEFAULT (GETDATE()),
            elr_Documento VARCHAR(20)   NOT NULL,
            elr_Tabla     VARCHAR(80)   NOT NULL,
            elr_Filas     INT           NOT NULL,
            elr_Datos     NVARCHAR(MAX) NULL)");
    }
    $lote = 'correccion-' . $N['num'] . '-' . date('Ymd-His');   // <= 40 caracteres
    $con->begin();
    $con->consultar(
        "INSERT INTO dbo.ind_eliminados_respaldo (elr_Lote, elr_Documento, elr_Tabla, elr_Filas, elr_Datos)
         SELECT ?, ?, ?, 1, (SELECT * FROM dbo.$T WHERE {$p}_Id = ? FOR JSON PATH, INCLUDE_NULL_VALUES)",
        [$lote, (string) $N['num'], "antes:$T", (int) $N['id']]);
    $r = mc_fila($con, "SET NOCOUNT ON; UPDATE dbo.$T SET $cCor = ? WHERE {$p}_Id = ? AND $cCor IS NULL
                          AND ISNULL({$p}_Estado, 0) = 2 AND ISNULL({$p}_Pagado, 0) = 0; SELECT @@ROWCOUNT AS n;",
        [$M['num'], (int) $N['id']]);
    if ((int) $r['n'] !== 1) { throw new \RuntimeException('se esperaba 1 fila y cambiaron ' . $r['n'] . ' (alguien la modifico mientras tanto)'); }
    $chk = mc_fila($con, "SELECT $cCor AS c FROM dbo.$T WHERE {$p}_Id = ?", [(int) $N['id']]);
    if ((string) $chk['c'] !== (string) $M['num']) { throw new \RuntimeException('la comprobacion final no cuadra'); }
    $con->commit();
} catch (\Throwable $e) {
    try { $con->rollback(); } catch (\Throwable $e2) { /* ya no habia transaccion */ }
    mc_salir("ERROR: " . $e->getMessage() . "\nNo se hizo nada (la transaccion se deshizo).");
}

mc_salir("MARCADA: la N° {$N['num']} es ahora correccion de la N° {$M['num']}. Respaldo en ind_eliminados_respaldo, lote $lote.", 0);
