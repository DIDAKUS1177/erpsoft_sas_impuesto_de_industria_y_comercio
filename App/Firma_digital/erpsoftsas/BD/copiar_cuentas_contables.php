<?php
/**
 * ============================================================================
 * COPIA LAS CUENTAS CONTABLES DE UN AÑO AL SIGUIENTE
 * ============================================================================
 *
 * PARA QUE EXISTE
 *
 * El pago manual pide la cuenta contable del banco segun el año de registro
 * (migracion 051). Sin cuentas del año nuevo, desde el 1 de enero la casilla no
 * sale y el pago queda sin ese dato. Alcaldia de Paipa, 2026-12-22: las de 2027
 * son las mismas de 2026.
 *
 * La conexion sale del config.municipio.php del dominio donde se ejecuta, como
 * BD/aplicar_migraciones.php. SOLO POR LINEA DE COMANDOS, NUNCA POR URL.
 *
 * QUE HACE
 *
 *   Sin --aplicar: solo lee y muestra que se copiaria.
 *   Con --aplicar: agrega en el año destino cada cuenta (banco, numero y
 *   descripcion) que todavia no este. No cambia ni borra ninguna: las que la
 *   Alcaldia ya agrego quedan igual, y correrlo otra vez no repite.
 *
 * Los bancos desactivados no se copian (el pago manual no los ofrece).
 *
 * USO
 *   php BD/copiar_cuentas_contables.php --de=2026 --a=2027
 *   php BD/copiar_cuentas_contables.php --de=2026 --a=2027 --aplicar
 *
 * EN PLESK: Tareas programadas > "Ejecutar un script PHP" > "Ejecutar ahora".
 *
 * VUELTA ATRAS: Municipio y bancos > Cuentas contables, boton Quitar.
 * ============================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta por linea de comandos.');
}

function cc_salir($mensaje, $codigo = 1) { echo rtrim($mensaje) . "\n"; exit($codigo); }

$de = $a = null; $aplicar = false;
foreach (array_slice($argv, 1) as $x) {
    if ($x === '--aplicar') { $aplicar = true; }
    elseif (preg_match('/^--de=(20\d{2})$/', $x, $m)) { $de = (int) $m[1]; }
    elseif (preg_match('/^--a=(20\d{2})$/', $x, $m)) { $a = (int) $m[1]; }
    else { cc_salir("Argumento no reconocido: $x\nUso: --de=<año> --a=<año siguiente> [--aplicar]"); }
}
if ($de === null || $a !== $de + 1) { cc_salir('Diga el año y el siguiente, por ejemplo --de=2026 --a=2027. No se hizo nada.'); }

$raiz = dirname(__DIR__);
if (empty($_SERVER['DOCUMENT_ROOT'])) { $_SERVER['DOCUMENT_ROOT'] = dirname($raiz); }
require_once $raiz . '/business/globals.php';
require_once $raiz . '/business/class.conexionSqlServer.php';
require_once $raiz . '/business/class.bancosPago.php';
ini_set('display_errors', '1');
error_reporting(E_ALL);
if (function_exists('sqlsrv_configure')) { sqlsrv_configure('WarningsReturnAsErrors', 0); }

$faltan = array_filter(['DB_PROD_SERVER', 'DB_PROD_USER', 'DB_PROD_PASS', 'DB_PROD_NAME'], function ($c) {
    return !defined($c) || trim((string) constant($c)) === '';
});
if ($faltan) { cc_salir('No se hizo nada: config.municipio.php no define ' . implode(', ', $faltan) . '.'); }

try {
    $con = \ConexionMysqlUsuariosSqlServer\ConexionSQLServer::getInstance();
    $con->consultar('SET LOCK_TIMEOUT 15000');
    $base = $con->obnerFila($con->consultar('SELECT DB_NAME() AS b'))['b'];
} catch (\Throwable $e) {
    cc_salir("No se pudo conectar a la base de datos del municipio:\n  " . $e->getMessage());
}
echo "CUENTAS CONTABLES DE $de A $a   modo: " . ($aplicar ? 'APLICAR' : 'REVISION, no escribe nada') . "\nBase de datos: $base\n\n";

if (!\erpsoftsas\BancosPago::hayCuentasContables($con)) { cc_salir('Este municipio no tiene la migracion 051. No se hizo nada.', 0); }
if ($a > \erpsoftsas\BancosPago::anioCuentas() + 1) { cc_salir("Todavia no se pueden cargar cuentas de $a. No se hizo nada."); }

/** Cuentas de los dos años, con su banco. */
$leer = function () use ($con, $de, $a) {
    $r = [];
    $st = $con->consultar(
        "SELECT c.Id_banco, c.ano, LTRIM(RTRIM(c.cuenta)) AS cuenta, NULLIF(LTRIM(RTRIM(ISNULL(c.descripcion, ''))), '') AS descripcion,
                b.ban_Nombre AS banco, ISNULL(b.ban_Activo, 0) AS activo
           FROM ind_bancos_cuenta c JOIN ind_bancos b ON b.ban_Id = c.Id_banco
          WHERE c.ano IN (?, ?) ORDER BY b.ban_Nombre, cuenta, c.Id", [$de, $a]);
    while ($f = $con->obnerFila($st)) { $r[(int) $f['ano']][$f['Id_banco'] . '|' . $f['cuenta']] = $f; }
    return $r + [$de => [], $a => []];
};

$copiadas = 0;
try {
    $con->begin();
    // Nadie agrega cuentas desde la pantalla mientras se copian.
    $con->consultar('SELECT COUNT(*) AS n FROM ind_bancos_cuenta WITH (TABLOCKX, HOLDLOCK)');
    $hay = $leer();
    if (!$hay[$de]) { throw new \RuntimeException("no hay cuentas de $de para copiar"); }
    foreach ($hay[$de] as $clave => $f) {
        $texto = $f['banco'] . '  ' . $f['cuenta'] . ($f['descripcion'] ? '  (' . $f['descripcion'] . ')' : '');
        if (isset($hay[$a][$clave])) { echo "  ya esta    $texto\n"; continue; }
        if ((int) $f['activo'] !== 1) { echo "  no se copia, banco desactivado    $texto\n"; continue; }
        echo '  ' . ($aplicar ? 'copiada  ' : 'se copia ') . "  $texto\n";
        $copiadas++;
        if ($aplicar) {
            $con->consultar(
                'INSERT INTO ind_bancos_cuenta (Id_banco, ano, cuenta, creador, fecha_creador, descripcion) VALUES (?, ?, ?, ?, GETDATE(), ?)',
                [(int) $f['Id_banco'], $a, $f['cuenta'], "copia de $de", $f['descripcion']]);
        }
    }
    if ($aplicar && count($leer()[$a]) !== count($hay[$a]) + $copiadas) { throw new \RuntimeException('la comprobacion final no cuadra'); }
    $con->commit();
} catch (\Throwable $e) {
    try { $con->rollback(); } catch (\Throwable $e2) { /* ya no habia transaccion */ }
    cc_salir('ERROR: ' . $e->getMessage() . "\nNo se hizo nada (la transaccion se deshizo).");
}
cc_salir("\n" . ($aplicar ? "LISTO: $copiadas cuenta(s) de $a agregadas." : "Revision terminada: no se escribio nada. Se copiarian $copiadas; para hacerlo repita con --aplicar."), 0);
