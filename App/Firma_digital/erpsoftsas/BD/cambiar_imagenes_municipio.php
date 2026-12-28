<?php
/**
 * CAMBIA LAS IMAGENES DE UN MUNICIPIO EN SU config.municipio.php
 *
 * config.municipio.php vive en cada servidor y guarda la clave de la base. Este
 * script cambia ahi los cuatro nombres de imagen (escudo, escudo de los PDF,
 * escudo ancho y fondo del ingreso) sin que nadie tenga que abrir el archivo:
 * nunca muestra su contenido ni deja copias de el.
 *
 *     php BD/cambiar_imagenes_municipio.php aquitania             muestra el cambio, NO escribe
 *     php BD/cambiar_imagenes_municipio.php aquitania --aplicar   lo escribe
 *
 * Usa vendors/images/escudo-<nombre>.png, escudo-<nombre>-pdf.png y
 * fondo-<nombre>.jpg, que deben existir. Se detiene sin tocar nada si falta una
 * imagen, si el sitio es de otro municipio o si cada constante no aparece
 * exactamente una vez. Para volver atras se corre con el nombre anterior.
 *
 * SOLO POR LINEA DE COMANDOS (en Plesk: tarea "Ejecutar un script PHP", boton
 * "Ejecutar ahora").
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo se ejecuta por linea de comandos.');
}

function salir($mensaje)
{
    echo $mensaje . PHP_EOL;
    exit(1);
}

$nombre = $argv[1] ?? '';
$aplicar = in_array('--aplicar', $argv, true);
if (!preg_match('/^[a-z]+$/', $nombre)) {
    salir('Falta el nombre, en minusculas y sin espacios. Ejemplo: aquitania');
}

$raiz = dirname(__DIR__);
$archivo = dirname($raiz) . '/config.municipio.php';
if (!is_file($archivo)) {
    salir('No existe config.municipio.php una carpeta arriba de la aplicacion.');
}

$valores = [
    'MUNICIPIO_LOGO'        => "/erpsoftsas/vendors/images/escudo-$nombre.png",
    'MUNICIPIO_LOGO_PDF'    => "/erpsoftsas/vendors/images/escudo-$nombre-pdf.png",
    'MUNICIPIO_LOGO_FULL'   => "/erpsoftsas/vendors/images/escudo-$nombre.png",
    'MUNICIPIO_FONDO_LOGIN' => "vendors/images/fondo-$nombre.jpg",
];
foreach ($valores as $valor) {
    if (!is_file($raiz . '/vendors/images/' . basename($valor))) {
        salir('Falta la imagen ' . basename($valor));
    }
}

$original = file_get_contents($archivo);
if ($original === false || $original === '') {
    salir('No se pudo leer config.municipio.php');
}

/* El nombre debe ser el del municipio de este sitio ("municipio" son las
   imagenes neutras y sirven en cualquiera). */
$ciudad = preg_match("/define\(\s*'MUNICIPIO_CIUDAD'\s*,\s*'([^']*)'/", $original, $m) ? $m[1] : '';
$ciudadSimple = preg_replace('/[^a-z]/', '', strtolower($ciudad));
if ($nombre !== 'municipio' && strpos($ciudadSimple, $nombre) !== 0) {
    salir("Este sitio es de '$ciudad', no de '$nombre'. No se cambio nada.");
}
echo "Municipio: $ciudad" . PHP_EOL;

$nuevo = $original;
foreach ($valores as $constante => $valor) {
    $patron = "/(define\(\s*'$constante'\s*,\s*')([^']*)(')/";
    if (preg_match_all($patron, $nuevo, $m) !== 1) {
        salir("$constante no aparece exactamente una vez. No se cambio nada.");
    }
    echo $constante . ': ' . basename($m[2][0]) . ' -> ' . basename($valor) . PHP_EOL;
    $nuevo = preg_replace_callback($patron, function ($p) use ($valor) {
        return $p[1] . $valor . $p[3];
    }, $nuevo);
}

try {
    token_get_all($nuevo, TOKEN_PARSE);
} catch (ParseError $e) {
    salir('El archivo quedaria con un error de sintaxis. No se cambio nada.');
}

if ($nuevo === $original) {
    salir('Ya estaba asi. No hay nada que cambiar.');
}
if (!$aplicar) {
    echo 'Revision: no se escribio nada. Para escribirlo, agregue --aplicar' . PHP_EOL;
    exit(0);
}

if (@file_put_contents($archivo, $nuevo, LOCK_EX) !== strlen($nuevo)
    || file_get_contents($archivo) !== $nuevo) {
    $vuelto = @file_put_contents($archivo, $original, LOCK_EX) === strlen($original);
    salir('No se pudo escribir. ' . ($vuelto ? 'El archivo quedo como estaba.' : 'REVISAR config.municipio.php YA.'));
}
echo 'LISTO: cuatro imagenes cambiadas; el resto del archivo quedo igual.' . PHP_EOL;
