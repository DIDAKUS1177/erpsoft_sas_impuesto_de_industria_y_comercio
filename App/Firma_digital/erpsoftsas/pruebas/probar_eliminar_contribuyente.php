<?php
/**
 * Prueba del botón "Eliminar" de Contribuyentes (funciones 9 y 10, migración 063)
 * y de sus reglas (business/class.eliminarContribuyente.php).
 *
 *     docker exec -w /var/www/html/erpsoftsas erpsoftsas_web_completo php pruebas/probar_eliminar_contribuyente.php
 *
 * Cada petición corre en un proceso PHP aparte con la sesión y el POST indicados.
 * Crea sus contribuyentes (documentos 990101 a 990199), sus cuentas
 * (prueba_elim_*) y un rol, y los borra al terminar. Se NIEGA a correr si la base
 * se llama como las de los municipios (erpsofts_ind_comercio_*).
 */

if (PHP_SAPI !== 'cli') { exit('Solo por línea de comandos.'); }

$raiz = dirname(__DIR__);
$_SERVER['DOCUMENT_ROOT'] = dirname($raiz);

if (($argv[1] ?? '') === '--peticion') {
    $cfg = json_decode(stream_get_contents(STDIN), true);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SCRIPT_FILENAME'] = $cfg['destino'];
    if (!empty($cfg['ajax'])) { $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest'; }
    session_save_path(sys_get_temp_dir());
    @session_start();
    $_SESSION = $cfg['sesion'];
    $_POST = $_REQUEST = $cfg['post'];
    ob_start();
    register_shutdown_function(function () { echo ob_get_clean(); session_destroy(); });
    include $cfg['destino'];
    exit(0);
}

error_reporting(E_ALL);
include_once $_SERVER['DOCUMENT_ROOT'] . '/erpsoftsas/business/globals.php';
include_once SERVER . '/business/class.conexionSqlServer.php';
include_once SERVER . '/business/class.permisosRol.php';
include_once SERVER . '/business/class.eliminarContribuyente.php';
ini_set('display_errors', '1');

use erpsoftsas\EliminarContribuyente;
use erpsoftsas\PermisosRol;

$ok = 0;
$fallas = [];
function prueba($nombre, $condicion, $detalle = '')
{
    global $ok, $fallas;
    if ($condicion) { $ok++; echo "  ok   $nombre\n"; return; }
    $fallas[] = $nombre;
    echo "  FALLA $nombre  -> " . mb_substr(is_string($detalle) ? $detalle : json_encode($detalle, JSON_UNESCAPED_UNICODE), 0, 500) . "\n";
}

$con = \ConexionMysqlUsuariosSqlServer\ConexionSQLServer::getInstance();
if (function_exists('sqlsrv_configure')) { sqlsrv_configure('WarningsReturnAsErrors', 0); }
function ejec($sql, array $p = []) { global $con; return $con->consultar($sql, $p); }
function valor($sql, array $p = []) { global $con; $f = $con->obnerFila(ejec($sql, $p)); return $f ? reset($f) : null; }
function todas($sql, array $p = []) { global $con; $st = ejec($sql, $p); $r = []; while ($f = $con->obnerFila($st)) { $r[] = $f; } return $r; }

$base = (string) valor('SELECT DB_NAME()');
if (preg_match('/^erpsofts_ind_comercio_/i', $base)) { exit("Se niega a correr en la base '$base'.\n"); }
if (!valor("SELECT 1 FROM conf_submodulo WHERE subMod_Clave = 'alcaldia.contribuyentes.eliminar'")) { exit("Falta la migración 063.\n"); }
echo "Base: $base\n";

function abrir($ses, array $post, $ajax = true)
{
    global $raiz;
    $proc = proc_open([PHP_BINARY, __FILE__, '--peticion'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $raiz);
    fwrite($pipes[0], json_encode(['destino' => $raiz . '/business/controller/class.contribuyentes.php', 'sesion' => $ses, 'post' => $post, 'ajax' => $ajax]));
    fclose($pipes[0]);
    return [$proc, $pipes];
}
function cerrar($h)
{
    [$proc, $pipes] = $h;
    $s = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($proc);
    return json_decode($s, true) ?? ['ok' => -1, 'mensaje' => 'RESPUESTA CRUDA: ' . $s, 'datos' => []];
}
function pedir($ses, array $post, $ajax = true) { return cerrar(abrir($ses, $post, $ajax)); }
function ver($ses, $id) { return pedir($ses, ['funcion' => 9, 'ind_Id' => $id]); }
function borrar($ses, $id, array $d, $cuenta = '0', $ajax = true)
{
    return pedir($ses, ['funcion' => 10, 'ind_Id' => $id, 'documento' => (string) ($d['documento'] ?? ''), 'suyas' => (string) ($d['suyas'] ?? ''), 'cuenta' => $cuenta], $ajax);
}
function existe($id) { return (int) valor('SELECT COUNT(*) AS n FROM ind_contribuyentes WHERE ind_Id = ?', [$id]) === 1; }
function hayCuenta($uid) { return (int) valor('SELECT COUNT(*) AS n FROM conf_usuarios WHERE usu_Id = ?', [$uid]) === 1; }

const ROL_PRUEBA = 'PRUEBA ELIMINAR ROL';
function limpiar()
{
    $de = 'SELECT ind_Id FROM ind_contribuyentes WHERE ind_NumeroIdentificacion BETWEEN 990101 AND 990199';
    foreach (['ind_autorreteica' => 'aut', 'ind_reteica' => 'ret', 'ind_declaraciones_ica' => 'dec'] as $t => $p) { ejec("DELETE FROM $t WHERE {$p}_IdContribuyente IN ($de)"); }
    ejec("DELETE FROM firmas_declaraciones WHERE fd_NombreUsuario = 'PRUEBA ELIMINAR'");
    ejec("DELETE FROM ind_actividad_contribuyente WHERE atc_IdContribuyente IN ($de)");
    ejec("DELETE FROM ind_establecimiento_anexos WHERE anx_IdContribuyente IN ($de)");
    ejec("DELETE FROM ind_establecimientos WHERE est_IdContribuyente IN ($de)");
    ejec("DELETE FROM ind_rit_cobros WHERE rit_IdContribuyente IN ($de)");
    ejec("DELETE FROM ind_contribuyentes WHERE ind_NumeroIdentificacion BETWEEN 990101 AND 990199");
    ejec("DELETE FROM codigos_verificacion WHERE codigo_IdUsuario IN (SELECT usu_Id FROM conf_usuarios WHERE usu_Usuario LIKE 'prueba[_]elim[_]%')");
    ejec("DELETE FROM conf_usuarios WHERE usu_Usuario LIKE 'prueba[_]elim[_]%'");
    ejec('DELETE FROM conf_permisos WHERE per_IdRol IN (SELECT rol_Id FROM conf_rol WHERE rol_Nombre = ?)', [ROL_PRUEBA]);
    ejec('DELETE FROM conf_rol WHERE rol_Nombre = ?', [ROL_PRUEBA]);
    if (valor("SELECT OBJECT_ID('dbo.ind_eliminados_respaldo', 'U') AS o") !== null) { ejec("DELETE FROM ind_eliminados_respaldo WHERE elr_Documento LIKE '9901__'"); }
}
function contribuyente($n)
{
    ejec("INSERT INTO ind_contribuyentes (ind_NumeroIdentificacion, ind_DV, ind_IdTipoDocumento, ind_PrimerNombre, ind_PrimerApellido, ind_Direccion, ind_IdCiudad, ind_Persona, ind_Estado)
          VALUES (?, 0, 1, ?, 'ELIMINAR', 'Calle 1', 66, 1, 1)", [990100 + $n, "PRUEBA $n"]);
    return (int) valor('SELECT MAX(ind_Id) AS i FROM ind_contribuyentes WHERE ind_NumeroIdentificacion = ?', [990100 + $n]);
}
function cuenta($n, $rol, $doc = null)
{
    ejec("INSERT INTO conf_usuarios (usu_Nombres, usu_Apellidos, usu_Usuario, usu_IdTipoDocumento, usu_NumeroDocumento, usu_Correo, usu_Password, usu_Rol, usu_Estado)
          VALUES ('PRUEBA', 'ELIMINAR', ?, 1, ?, ?, 'x', ?, 1)", ["prueba_elim_$n", (string) ($doc ?? 990100 + $n), "elim.$n@pruebalocal.invalid", $rol]);
    return (int) valor('SELECT usu_Id FROM conf_usuarios WHERE usu_Usuario = ?', ["prueba_elim_$n"]);
}
function autorretencion($cid, $estado, $pagado = 0)
{
    static $i = 0;
    $i++;
    ejec('INSERT INTO ind_autorreteica (aut_IdContribuyente, aut_NumeroDeclaracion, aut_Anio, aut_Periodo, aut_Estado, aut_Pagado) VALUES (?, ?, 2026, ?, ?, ?)', [$cid, -990100 - $i, ($i % 6) + 1, $estado, $pagado]);
    return -990100 - $i;
}
function permiso($rol, array $claves)
{
    ejec('DELETE FROM conf_permisos WHERE per_IdRol = ?', [$rol]);
    foreach ($claves as $c) {
        ejec('INSERT INTO conf_permisos (per_IdRol, per_IdModulo, per_IdSubmodulo, per_IdBoton, per_Estado) SELECT ?, subMod_IdModulo, subMod_Id, 0, 1 FROM conf_submodulo WHERE subMod_Clave = ?', [$rol, $c]);
    }
}

limpiar();
register_shutdown_function('limpiar');
$ADMIN = ['id_usuario' => 1, 'id_Rol' => 1];
$antes = todas('SELECT ind_Id FROM ind_contribuyentes ORDER BY ind_Id');

echo "\n== 1. Quién puede\n";
$A = contribuyente(1);
$uA = cuenta(1, 4);
ejec("INSERT INTO conf_rol (rol_Nombre, rol_Descripcion, rol_Estado, rol_Tipo) VALUES (?, 'prueba', 1, 'ALCALDIA')", [ROL_PRUEBA]);
$rol = (int) valor('SELECT rol_Id FROM conf_rol WHERE rol_Nombre = ?', [ROL_PRUEBA]);
$F = ['id_usuario' => cuenta('func', $rol, '990199'), 'id_Rol' => $rol];
$CONTRIB = ['id_usuario' => $uA, 'id_Rol' => 4];
$d = ver($ADMIN, $A);
prueba('el administrador revisa', $d['ok'] == 1 && $d['datos']['documento'] === '990101' && $d['datos']['impide'] === [], $d);
$datos = $d['datos'];
foreach (['sin sesión' => [], 'un contribuyente' => $CONTRIB] as $quien => $ses) {
    prueba("$quien no revisa ni borra, ni a sí mismo", ver($ses, $A)['ok'] == 0 && borrar($ses, $A, $datos, '1')['ok'] == 0 && existe($A));
}
permiso($rol, ['alcaldia.contribuyentes.ver', 'alcaldia.contribuyentes.editar', 'alcaldia.contribuyentes.gestionar']);
$r = borrar($F, $A, $datos);
prueba('un funcionario sin el permiso no borra, y se le dice cuál le falta', $r['ok'] == 0 && strpos($r['mensaje'], 'Eliminar contribuyentes') !== false && existe($A), $r);
prueba('tampoco revisa', ver($F, $A)['ok'] == 0);
permiso($rol, ['alcaldia.contribuyentes.ver', 'alcaldia.contribuyentes.eliminar']);
prueba('con el permiso revisa', ver($F, $A)['ok'] == 1, ver($F, $A));
prueba('sin la cabecera de la pantalla (otro sitio) no borra', borrar($F, $A, $datos, '0', false)['ok'] == 0 && existe($A));
prueba('el permiso arrastra "Buscar y ver"', in_array('alcaldia.contribuyentes.ver', PermisosRol::completarRequisitos(['alcaldia.contribuyentes.eliminar']), true));

echo "\n== 2. Se borra completo, con copia y con quién\n";
ejec("INSERT INTO ind_establecimiento_anexos (anx_IdEstablecimiento, anx_Tipo, anx_NombreOriginal, anx_Ruta, anx_Extension, anx_Tamano, anx_FechaCarga, anx_IdUsuario, anx_Activo, anx_IdContribuyente)
      VALUES (NULL, 'rut', 'p.pdf', 'p/p.pdf', 'pdf', 10, GETDATE(), 1, 1, ?)", [$A]);
$num = autorretencion($A, 0);
ejec("INSERT INTO firmas_declaraciones (fd_NumeroDeclaracion, fd_IdUsuario, fd_NombreUsuario, fd_Rol, fd_Modulo, fd_FechaHora) VALUES (?, ?, 'PRUEBA ELIMINAR', 'declarante', 'AUTORRETEICA', GETDATE())", [$num, $uA]);
ejec("INSERT INTO firmas_declaraciones (fd_NumeroDeclaracion, fd_IdUsuario, fd_NombreUsuario, fd_Rol, fd_Modulo, fd_FechaHora) VALUES (?, ?, 'PRUEBA ELIMINAR', 'declarante', 'ICA', GETDATE())", [$num, 1]);
$r = borrar($F, $A, $datos);
prueba('si algo cambió desde que lo revisó, no borra', $r['ok'] == 0 && strpos($r['mensaje'], 'cambiaron') !== false && existe($A), $r);
$datos = ver($F, $A)['datos'];
prueba('la revisión cuenta lo que hay', $datos['borra'] === ['1 borrador de autorretención de ICA', '1 documento cargado'] && count($datos['cuentas']) === 1, $datos);
prueba('con otro documento en la confirmación no borra', borrar($F, $A, ['documento' => '990102'] + $datos)['ok'] == 0 && existe($A));
$r = borrar($F, $A, $datos, '1');
prueba('borra', $r['ok'] == 1 && !existe($A), $r);
prueba('y la cuenta marcada', !hayCuenta($uA) && strpos($r['mensaje'], 'su cuenta') !== false, $r);
prueba('su borrador, su documento y su firma', (int) valor('SELECT COUNT(*) AS n FROM ind_autorreteica WHERE aut_IdContribuyente = ?', [$A]) === 0
    && (int) valor('SELECT COUNT(*) AS n FROM ind_establecimiento_anexos WHERE anx_IdContribuyente = ?', [$A]) === 0
    && (int) valor("SELECT COUNT(*) AS n FROM firmas_declaraciones WHERE fd_NumeroDeclaracion = ? AND fd_Modulo = 'AUTORRETEICA'", [$num]) === 0);
prueba('la firma de OTRO módulo con el mismo número se queda', (int) valor("SELECT COUNT(*) AS n FROM firmas_declaraciones WHERE fd_NumeroDeclaracion = ? AND fd_Modulo = 'ICA'", [$num]) === 1);
$copia = todas("SELECT elr_Tabla, elr_Filas, elr_IdUsuario, elr_Usuario, elr_Datos FROM ind_eliminados_respaldo WHERE elr_Documento = '990101'");
prueba('la copia tiene cada tabla, los datos y quién lo hizo', count($copia) === 5
    && !array_filter($copia, function ($c) use ($F) { return (int) $c['elr_IdUsuario'] !== $F['id_usuario'] || $c['elr_Usuario'] !== 'prueba_elim_func' || !is_array(json_decode((string) $c['elr_Datos'], true)); }), $copia);
prueba('repetir el clic no hace nada', borrar($F, $A, $datos, '1')['ok'] == 0);

// El borrador de ICA se firma con su id, no con su número. Con otro contribuyente que tenga ese mismo número, su firma no se toca.
$ica = function ($cid, $num = null) {
    ejec('INSERT INTO ind_declaraciones_ica (dec_IdContribuyente, dec_AnioDeclaracion, dec_MesDeclaracion, dec_Estado, dec_NumeroDeclaracion) VALUES (?, 2026, 1, 0, ?)', [$cid, $num]);
    return (int) valor('SELECT MAX(dec_Id) AS i FROM ind_declaraciones_ica WHERE dec_IdContribuyente = ?', [$cid]);
};
$firmar = function ($num) { ejec("INSERT INTO firmas_declaraciones (fd_NumeroDeclaracion, fd_IdUsuario, fd_NombreUsuario, fd_Rol, fd_Modulo, fd_FechaHora) VALUES (?, 1, 'PRUEBA ELIMINAR', 'declarante', 'ICA', GETDATE())", [$num]); };
$firmas = function ($num) { return (int) valor("SELECT COUNT(*) AS n FROM firmas_declaraciones WHERE fd_NumeroDeclaracion = ? AND fd_NombreUsuario = 'PRUEBA ELIMINAR'", [(string) $num]); };
$M = contribuyente(10); $N = contribuyente(11);
$i1 = $ica($M); ejec('UPDATE ind_declaraciones_ica SET dec_NumeroDeclaracion = ? WHERE dec_Id = ?', [-$i1, $i1]); $firmar($i1);
$i2 = $ica($M); $firmar($i2); $ica($N, $i2);
$d = ver($F, $M)['datos'];
$r = borrar($F, $M, $d);
prueba('ICA: se borra la firma puesta con el id del borrador', $r['ok'] == 1 && !existe($M) && $firmas($i1) === 0, [$r, $d]);
prueba('ICA: no la que también es de la declaración de otro', $firmas($i2) === 1 && existe($N));

echo "\n== 3. Lo que no se puede borrar\n";
$B = contribuyente(2);
autorretencion($B, 2);
$d = ver($F, $B)['datos'];
prueba('con una declaración presentada, dice por qué', $d['impide'] === ['Tiene 1 declaración de autorretención de ICA presentada.'], $d);
$r = borrar($F, $B, $d);
prueba('y el servidor no la borra aunque se le pida directo', $r['ok'] == 0 && existe($B) && strpos($r['mensaje'], 'presentada') !== false, $r);
$C = contribuyente(3);
autorretencion($C, 2, 1);
prueba('pagada, tampoco', count(ver($F, $C)['datos']['impide']) === 2 && borrar($F, $C, ver($F, $C)['datos'])['ok'] == 0 && existe($C));
$P = contribuyente(4);
ejec("INSERT INTO ind_rit_cobros (rit_IdContribuyente, rit_Concepto, rit_Valor, rit_Estado, rit_Pagado, rit_FechaPago, rit_ValorPago, rit_IdUsuario, rit_FechaCreacion) VALUES (?, 'INSCRIPCION', 1000, 2, 1, GETDATE(), 1000, 1, GETDATE())", [$P]);
prueba('si pagó la inscripción del RIT, tampoco', borrar($F, $P, ver($F, $P)['datos'])['ok'] == 0 && existe($P), ver($F, $P));

echo "\n== 4. La cuenta\n";
$E = contribuyente(5);
$uE = cuenta(5, 4);
$r = borrar($F, $E, ver($F, $E)['datos'], '0');
prueba('sin marcarla, se queda', $r['ok'] == 1 && !existe($E) && hayCuenta($uE) && strpos($r['mensaje'], 'cuenta') === false, $r);
$G = contribuyente(6);
$uG = cuenta(6, $rol);
$d = ver($F, $G)['datos'];
prueba('la de la Alcaldía no se ofrece ni se borra', count($d['impideCuenta']) === 1 && borrar($F, $G, $d, '1')['ok'] == 0 && existe($G) && hayCuenta($uG), $d);
prueba('pero el contribuyente sí se puede quitar', borrar($F, $G, $d, '0')['ok'] == 1 && !existe($G) && hayCuenta($uG));
$H1 = contribuyente(7);
$H2 = contribuyente(7);
$uH = cuenta(7, 4);
$d = ver($F, $H2)['datos'];
prueba('repetido: la cuenta es también del otro y no se borra', count($d['impideCuenta']) === 1 && borrar($F, $H2, $d, '1')['ok'] == 0 && existe($H2), $d);
prueba('se quita solo el repetido', borrar($F, $H2, $d, '0')['ok'] == 1 && !existe($H2) && existe($H1) && hayCuenta($uH));

$Q = contribuyente(12);
$uQ = cuenta(12, 4);
$num = autorretencion($B, 2);
ejec('UPDATE ind_autorreteica SET aut_IdUsuarioPresenta = ? WHERE aut_NumeroDeclaracion = ?', [$uQ, $num]);
$d = ver($F, $Q)['datos'];
prueba('la cuenta que presentó lo de otro no se borra', count($d['impideCuenta']) === 1 && borrar($F, $Q, $d, '1')['ok'] == 0 && existe($Q) && hayCuenta($uQ), $d);

echo "\n== 5. A la vez\n";
$K = contribuyente(8);
$d = ver($F, $K)['datos'];
$hs = [];
for ($i = 0; $i < 4; $i++) { $hs[] = abrir($F, ['funcion' => 10, 'ind_Id' => $K, 'documento' => $d['documento'], 'suyas' => (string) $d['suyas'], 'cuenta' => '0']); }
$rs = array_map('cerrar', $hs);
prueba('cuatro clics a la vez: uno borra, los demás avisan', count(array_filter($rs, function ($r) { return $r['ok'] == 1; })) === 1
    && count(array_filter($rs, function ($r) { return $r['mensaje'] === 'Ese contribuyente ya no existe.'; })) === 3, $rs);
prueba('una sola copia', (int) valor("SELECT COUNT(*) AS n FROM ind_eliminados_respaldo WHERE elr_Documento = '990108'") === 1);
// Presenta mientras otro lo elimina: la transacción abierta aquí es la de quien presenta.
$L = contribuyente(9);
autorretencion($L, 0);
$d = ver($F, $L)['datos'];
$con->begin();
ejec('UPDATE ind_autorreteica SET aut_Estado = 2 WHERE aut_IdContribuyente = ?', [$L]);
$h = abrir($F, ['funcion' => 10, 'ind_Id' => $L, 'documento' => $d['documento'], 'suyas' => (string) $d['suyas'], 'cuenta' => '0']);
usleep(1500000);
$con->commit();
$r = cerrar($h);
prueba('si justo entonces presenta, no se borra', $r['ok'] == 0 && existe($L) && strpos($r['mensaje'], 'presentada') !== false, $r);

$creados = "SELECT ind_Id FROM ind_contribuyentes WHERE ind_NumeroIdentificacion NOT BETWEEN 990101 AND 990199 ORDER BY ind_Id";
prueba('los demás contribuyentes siguen iguales', todas($creados) === $antes);

echo "\n" . ($fallas ? 'FALLARON ' . count($fallas) . ":\n  - " . implode("\n  - ", $fallas) . "\n" : '') . "$ok bien, " . count($fallas) . " mal\n";
exit($fallas ? 1 : 0);
