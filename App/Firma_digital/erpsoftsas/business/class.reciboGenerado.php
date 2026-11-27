<?php
/*
 * RECIBOS DE PAGO GENERADOS (migración 062, 2026-11-27)
 *
 * Cada recibo de pago que se genera (extensiones/reciboPago.php) queda anotado
 * en ind_recibos_pago: la declaración, el valor, los intereses de mora que se
 * escribieron, el total del código de barras, el "pague antes de", quién lo
 * generó y cuándo. Antes los intereses viajaban en la dirección del recibo y
 * solo salían en el PDF.
 *
 * Una declaración puede tener varios recibos (se guardan todos); el vigente es
 * el último.
 *
 * Anotar NUNCA impide generar el recibo: sin la 062 no hace nada y un fallo de
 * la base va al registro de PHP.
 */

namespace erpsoftsas;

class ReciboGenerado
{
    const MODULOS = ['ICA' => 'ica', 'RETEICA' => 'reteica', 'AUTORRETEICA' => 'autorreteica'];

    private static $_hayTabla = null;

    /** ¿La base tiene la tabla (migración 062)? */
    public static function hayTabla($con)
    {
        if (self::$_hayTabla === null) {
            $f = $con->obnerFila($con->consultar("SELECT OBJECT_ID('dbo.ind_recibos_pago', 'U') AS id"));
            self::$_hayTabla = isset($f['id']) && $f['id'] !== null;
        }
        return self::$_hayTabla;
    }

    /**
     * Anota un recibo. $modulo es el del recibo (ICA, RETEICA, AUTORRETEICA) o
     * su clave en minúsculas. Devuelve true si quedó anotado.
     */
    public static function anotar($con, $modulo, $idDeclaracion, $numero, $subtotal, $intereses, $total, $venceIso, $idUsuario)
    {
        try {
            $clave = self::MODULOS[strtoupper((string) $modulo)] ?? null;
            if ($clave === null || (int) $idDeclaracion <= 0 || !self::hayTabla($con)) { return false; }

            // El visor de PDF del navegador vuelve a pedir el recibo al
            // descargarlo o recargarlo: el mismo recibo, del mismo usuario y
            // el mismo día, no se anota dos veces seguidas.
            $ahora = self::_ahora();
            $u = self::ultimo($con, $clave, $idDeclaracion);
            if ($u
                && abs((float) $u['rcp_Total'] - (float) $total) < 0.005
                && abs((float) $u['rcp_Intereses'] - (float) $intereses) < 0.005
                && self::_fecha($u['rcp_PagueAntesDe']) === substr((string) $venceIso, 0, 10)
                && (int) ($u['rcp_IdUsuario'] ?? 0) === max(0, (int) $idUsuario)
                && self::_fecha($u['rcp_Fecha']) === substr($ahora, 0, 10)) {
                return true;
            }
            $con->consultar(
                "INSERT INTO ind_recibos_pago
                        (rcp_Modulo, rcp_IdDeclaracion, rcp_Numero, rcp_Subtotal, rcp_Intereses, rcp_Total,
                         rcp_PagueAntesDe, rcp_IdUsuario, rcp_Fecha)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $clave, (int) $idDeclaracion, substr((string) $numero, 0, 30),
                    number_format((float) $subtotal, 2, '.', ''),
                    number_format((float) $intereses, 2, '.', ''),
                    number_format((float) $total, 2, '.', ''),
                    (string) $venceIso,
                    (int) $idUsuario > 0 ? (int) $idUsuario : null,
                    $ahora,
                ]
            );
            return true;
        } catch (\Throwable $e) {
            error_log('ReciboGenerado::anotar: ' . $e->getMessage());
            return false;
        }
    }

    /** El último recibo generado de una declaración, o null. */
    public static function ultimo($con, $modulo, $idDeclaracion)
    {
        $clave = self::MODULOS[strtoupper((string) $modulo)] ?? null;
        if ($clave === null || !self::hayTabla($con)) { return null; }
        $f = $con->obnerFila($con->consultar(
            "SELECT TOP 1 * FROM ind_recibos_pago
              WHERE rcp_Modulo = ? AND rcp_IdDeclaracion = ?
              ORDER BY rcp_Id DESC",
            [$clave, (int) $idDeclaracion]
        ));
        return $f ?: null;
    }

    /** AAAA-MM-DD de una fecha que el driver devuelve como texto o como DateTime. */
    private static function _fecha($v)
    {
        if ($v instanceof \DateTimeInterface) { return $v->format('Y-m-d'); }
        return substr((string) $v, 0, 10);
    }

    /** Hora de Colombia, venga como venga configurado el servidor. */
    private static function _ahora()
    {
        return (new \DateTime('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d H:i:s');
    }
}
