<?php
namespace erpsoftsas;

/*
 * ============================================================================
 * ELIMINAR UN CONTRIBUYENTE CREADO POR ERROR (2026-12-22)
 * ============================================================================
 *
 * Las reglas viven aqui UNA sola vez y las usan los dos caminos:
 *   - la pantalla Contribuyentes (class.contribuyentes.php, funciones 9 y 10),
 *     con el permiso "Eliminar contribuyentes creados por error";
 *   - la herramienta de consola BD/eliminar_contribuyente.php.
 *
 * Solo se elimina a quien se inscribio mal (documento mal escrito, un contador
 * con sus propios datos) y no alcanzo a presentar ni a pagar nada. Quien tiene
 * algo presentado o pagado es historia tributaria: se unifica con el registro
 * bueno (BD/unificar_contribuyente.php), no se borra.
 *
 *   revisar()   SOLO LEE: quien es, su cuenta, que lo impide y que se borraria.
 *   eliminar()  vuelve a revisar CON las filas bloqueadas, guarda una copia de
 *               cada una en ind_eliminados_respaldo y borra; todo o nada.
 *
 * Los PDF de los anexos quedan en el disco: solo se borra su registro.
 * ============================================================================
 */

/** Un motivo que la persona puede leer tal cual (no un error de la base). */
class EliminarContribuyenteException extends \Exception {}

class EliminarContribuyente
{
    /** clave, modulo de firmas, tabla, prefijo, tabla de actividades, su llave, nombre para leer */
    const MODULOS = [
        ['ica',          'ICA',          'ind_declaraciones_ica', 'dec', 'ind_declaraciones_ica_actividades', 'dia_IdDeclaracion',  'ICA'],
        ['reteica',      'RETEICA',      'ind_reteica',           'ret', 'ind_reteica_actividades',           'rea_IdReteica',      'retención de ICA'],
        ['autorreteica', 'AUTORRETEICA', 'ind_autorreteica',      'aut', 'ind_autorreteica_actividades',      'aua_IdAutorreteica', 'autorretención de ICA'],
    ];

    private $_con;
    private $_hay = [];   // tabla o tabla.columna => existe

    public function __construct($con) { $this->_con = $con; }

    /* ---------- lectura ---------- */

    private function _fila($sql, array $p = []) { return $this->_con->obnerFila($this->_con->consultar($sql, $p)); }

    private function _filas($sql, array $p = [])
    {
        $st = $this->_con->consultar($sql, $p);
        $r = [];
        while ($f = $this->_con->obnerFila($st)) { $r[] = $f; }
        return $r;
    }

    private function _tabla($t)
    {
        if (!isset($this->_hay[$t])) {
            $f = $this->_fila("SELECT OBJECT_ID(?, 'U') AS o", ['dbo.' . $t]);
            $this->_hay[$t] = $f && $f['o'] !== null;
        }
        return $this->_hay[$t];
    }

    private function _columna($t, $c)
    {
        if (!isset($this->_hay["$t.$c"])) {
            $f = $this->_fila('SELECT COL_LENGTH(?, ?) AS c', ['dbo.' . $t, $c]);
            $this->_hay["$t.$c"] = $f && $f['c'] !== null;
        }
        return $this->_hay["$t.$c"];
    }

    private function _cuenta($tabla, $donde) { return (int) $this->_fila("SELECT COUNT(*) AS n FROM $tabla WHERE $donde")['n']; }

    private static function _segun($n, $una, $varias) { return (int) $n === 1 ? $una : $varias; }

    /**
     * Quien es, que lo impide y que se borraria. No escribe nada.
     *
     * @return array|null null si no existe. 'impide' frena todo; 'impideCuenta'
     *                    frena solo borrar la cuenta. 'pasos' = [tabla, donde, filas].
     */
    public function revisar($idContribuyente, $conCuenta = false)
    {
        $C = (int) $idContribuyente;
        $c = $C > 0 ? $this->_fila(
            "SELECT ind_Id, ind_NumeroIdentificacion AS doc,
                    LTRIM(RTRIM(ISNULL(ind_PrimerNombre,'') + ' ' + ISNULL(ind_SegundoNombre,'') + ' ' + ISNULL(ind_PrimerApellido,'') + ' ' + ISNULL(ind_SegundoApellido,''))) AS nombre,
                    CONVERT(VARCHAR(10), ind_FechaCreacion, 120) AS creado
               FROM ind_contribuyentes WHERE ind_Id = ?", [$C]) : null;
        if (!$c) { return null; }
        $doc = (string) $c['doc'];

        /* La cuenta se une al contribuyente solo por el numero de documento. */
        $tipoRol = $this->_columna('conf_rol', 'rol_Tipo') ? 'r.rol_Tipo' : "CAST(NULL AS VARCHAR(20)) AS rol_Tipo";
        $cuentas = $this->_filas(
            "SELECT u.usu_Id, u.usu_Usuario, u.usu_Correo, u.usu_Rol, r.rol_Nombre, $tipoRol
               FROM conf_usuarios u LEFT JOIN conf_rol r ON r.rol_Id = u.usu_Rol
              WHERE u.usu_NumeroDocumento = ? ORDER BY u.usu_Id", [$doc]);
        $U = [];
        $impideCuenta = [];
        foreach ($cuentas as $i => $u) {
            $cuentas[$i]['alcaldia'] = (int) $u['usu_Rol'] === 1 || (int) $u['usu_Rol'] === 2
                || in_array(strtoupper((string) $u['rol_Tipo']), ['ADMINISTRADOR', 'ALCALDIA'], true);
            if ($cuentas[$i]['alcaldia']) { $impideCuenta['alcaldia'] = 'La cuenta con ese documento es de la Alcaldía.'; }
            $U[] = (int) $u['usu_Id'];
        }
        $inU = $U ? implode(',', $U) : '0';
        if ($U) {
            if ($this->_fila('SELECT TOP 1 ind_Id FROM ind_contribuyentes WHERE ind_NumeroIdentificacion = ? AND ind_Id <> ?', [(int) $doc, $C])) {
                $impideCuenta['compartida'] = 'Hay otro contribuyente con el mismo documento y la cuenta también es la suya.';
            }
            // Quien registro algo como funcionario no puede quedar sin nombre en esos registros.
            foreach ([['ind_pagos_manuales', 'pma_IdUsuario'], ['ind_declaraciones_historicas', 'his_IdUsuario'], ['ind_recaudo_aplicaciones', 'rap_IdUsuario'],
                      ['ind_archivos_asobancaria', 'arc_IdUsuario'], ['ind_registros_manuales_anulados', 'anu_IdUsuario']] as [$t, $col]) {
                if (!$this->_tabla($t) || !$this->_columna($t, $col)) { continue; }
                $n = $this->_cuenta($t, "$col IN ($inU)");
                if ($n > 0) { $impideCuenta[] = "La cuenta registró $n fila(s) en $t como funcionario."; }
            }
            // Ni quien presentó declaraciones de otro (de este no puede haber: lo presentado impide eliminar).
            foreach (self::MODULOS as [, , $t, $p, , , $nombre]) {
                if (!$this->_tabla($t) || !$this->_columna($t, "{$p}_IdUsuarioPresenta")) { continue; }
                $n = $this->_cuenta($t, "{$p}_IdUsuarioPresenta IN ($inU)");
                if ($n > 0) { $impideCuenta[] = "La cuenta presentó $n " . self::_segun($n, 'declaración', 'declaraciones') . " de $nombre."; }
            }
        }

        /* Lo que impide eliminar. */
        $impide = [];
        $declaraciones = [];
        foreach (self::MODULOS as [$clave, , $t, $p, , , $nombre]) {
            if (!$this->_tabla($t)) { continue; }
            $pagado = $this->_columna($t, "{$p}_Pagado") ? "SUM(CASE WHEN ISNULL({$p}_Pagado, 0) = 1 THEN 1 ELSE 0 END)" : '0';
            $r = $this->_fila("SELECT COUNT(*) AS n, ISNULL(SUM(CASE WHEN ISNULL({$p}_Estado, 0) = 2 THEN 1 ELSE 0 END), 0) AS pres, ISNULL($pagado, 0) AS pag
                                 FROM $t WHERE {$p}_IdContribuyente = ?", [$C]);
            $declaraciones[] = ['clave' => $clave, 'nombre' => $nombre, 'total' => (int) $r['n'], 'presentadas' => (int) $r['pres'], 'pagadas' => (int) $r['pag']];
            if ((int) $r['pres'] > 0) { $impide[] = "Tiene {$r['pres']} " . self::_segun($r['pres'], "declaración de $nombre presentada", "declaraciones de $nombre presentadas") . '.'; }
            if ((int) $r['pag'] > 0)  { $impide[] = "Tiene {$r['pag']} " . self::_segun($r['pag'], "declaración de $nombre pagada", "declaraciones de $nombre pagadas") . '.'; }
            foreach ([['ind_pagos_en_linea', 'pel_Modulo', 'pel_IdDeclaracion', 'pago en línea', 'pagos en línea'],
                      ['ind_pagos_manuales', 'pma_Modulo', 'pma_IdDeclaracion', 'pago manual', 'pagos manuales'],
                      ['ind_declaraciones_historicas', 'his_Modulo', 'his_IdDeclaracion', 'registro de "Ya pagada"', 'registros de "Ya pagada"'],
                      ['ind_registros_manuales_anulados', 'anu_Modulo', 'anu_IdDeclaracion', 'registro manual anulado', 'registros manuales anulados'],
                      ['ind_recaudo_aplicaciones', 'rap_Modulo', 'rap_IdDeclaracion', 'pago del archivo del banco', 'pagos del archivo del banco']] as [$tp, $cm, $ci, $uno, $varios]) {
                if (!$this->_tabla($tp) || !$this->_columna($tp, $cm)) { continue; }
                $n = (int) $this->_fila("SELECT COUNT(*) AS n FROM $tp WHERE $cm = ? AND $ci IN (SELECT {$p}_Id FROM $t WHERE {$p}_IdContribuyente = ?)", [$clave, $C])['n'];
                if ($n > 0) { $impide[] = "Tiene $n " . self::_segun($n, $uno, $varios) . " de $nombre."; }
            }
        }
        if ($this->_tabla('ind_rit_cobros') && $this->_cuenta('ind_rit_cobros', "rit_IdContribuyente = $C AND ISNULL(rit_Pagado, 0) = 1") > 0) {
            $impide[] = 'Pagó la inscripción del RIT.';
        }

        /* Lo que se borra, en orden (primero lo que depende de otra fila). */
        $pasos = [];
        foreach (self::MODULOS as [$clave, $fd, $t, $p, $tAct, $fkAct]) {
            if (!$this->_tabla($t)) { continue; }
            $suyas = "(SELECT {$p}_Id FROM $t WHERE {$p}_IdContribuyente = $C)";
            $pasos[] = [$tAct, "$fkAct IN $suyas"];
            // La retención y la autorretención se firman con su número; el ICA, con el id (y antes, con el número).
            // Una firma que también le sirve a la declaración de otra persona no se toca.
            $firmada = function ($de) use ($clave, $t, $p) {
                $n = "SELECT CAST({$p}_NumeroDeclaracion AS VARCHAR(30)) FROM $t WHERE {$p}_IdContribuyente $de AND {$p}_NumeroDeclaracion IS NOT NULL";
                return $clave === 'ica' ? "$n UNION SELECT CAST({$p}_Id AS VARCHAR(30)) FROM $t WHERE {$p}_IdContribuyente $de" : $n;
            };
            $pasos[] = ['firmas_declaraciones',
                        "CAST(fd_NumeroDeclaracion AS VARCHAR(30)) IN (" . $firmada("= $C") . ')'
                        . ($clave === 'ica' ? " AND CAST(fd_NumeroDeclaracion AS VARCHAR(30)) NOT IN (" . $firmada("<> $C") . ')' : '')
                        . ($this->_columna('firmas_declaraciones', 'fd_Modulo') ? " AND ISNULL(fd_Modulo, 'ICA') = '$fd'" : ($clave === 'ica' ? '' : ' AND 1 = 0'))];
            $pasos[] = ['ind_declaracion_soportes', "sop_Modulo = '$clave' AND sop_IdDeclaracion IN $suyas"];
            $pasos[] = [$t, "{$p}_IdContribuyente = $C"];
        }
        $est = "(SELECT est_Id FROM ind_establecimientos WHERE est_IdContribuyente = $C)";
        $pasos[] = ['ind_actividad_establecimiento', "ace_IdEstablecimiento IN $est"];
        $pasos[] = ['ind_establecimiento_anexos', $this->_columna('ind_establecimiento_anexos', 'anx_IdContribuyente')
                        ? "(anx_IdContribuyente = $C OR anx_IdEstablecimiento IN $est)" : "anx_IdEstablecimiento IN $est"];
        $pasos[] = ['ind_establecimiento_novedades', "nov_IdEstablecimiento IN $est"];
        $pasos[] = ['ind_establecimientos', "est_IdContribuyente = $C"];
        $pasos[] = ['ind_actividad_contribuyente', "atc_IdContribuyente = $C"];
        $pasos[] = ['ind_rit_firmas', "rif_IdContribuyente = $C"];
        $pasos[] = ['ind_rit_cobros', "rit_IdContribuyente = $C"];
        if ($conCuenta && $U) {
            $pasos[] = ['codigos_verificacion', "codigo_IdUsuario IN ($inU)"];
            $pasos[] = ['firmas_usuario', "fu_IdUsuario IN ($inU)"];
            $pasos[] = ['firmas', "firma_IdUsuario IN ($inU)"];
            $pasos[] = ['conf_usuarios', "usu_Id IN ($inU)"];
        }
        $pasos[] = ['ind_contribuyentes', "ind_Id = $C"];

        $filas = [];
        $total = 0;
        $deLaCuenta = 0;
        foreach ($pasos as [$t, $donde]) {
            if (!$this->_tabla($t)) { continue; }
            $n = $this->_cuenta($t, $donde);
            $filas[] = [$t, $donde, $n];
            $total += $n;
            if (in_array($t, ['codigos_verificacion', 'firmas_usuario', 'firmas', 'conf_usuarios'], true)) { $deLaCuenta += $n; }
        }

        return [
            'contribuyente' => ['id' => $C, 'documento' => $doc, 'nombre' => (string) $c['nombre'], 'creado' => (string) $c['creado']],
            'cuentas'       => $cuentas,
            'declaraciones' => $declaraciones,
            'impide'        => $impide,
            'impideCuenta'  => array_values($impideCuenta),
            'pasos'         => $filas,
            'total'         => $total,
            // Sin contar la cuenta: un codigo de firma nuevo no cambia lo revisado.
            'suyas'         => $total - $deLaCuenta,
        ];
    }

    /**
     * Elimina, si nada lo impide. Todo en una transaccion: o se va completo, con
     * su copia, o no se toca nada.
     *
     * @param array $esperado lo que la persona vio antes de confirmar: 'documento'
     *                        y/o 'suyas' de revisar(). Si ya no es lo mismo, no se borra.
     * @param array $quien    'id' y 'usuario' de quien elimina (queda en el respaldo)
     * @return array ['lote', 'total', 'pasos' => [[tabla, filas], ...]]
     */
    public function eliminar($idContribuyente, $conCuenta = false, array $esperado = [], array $quien = [])
    {
        $C = (int) $idContribuyente;
        foreach (['QUOTED_IDENTIFIER', 'ANSI_NULLS', 'XACT_ABORT'] as $opcion) { $this->_con->consultar("SET $opcion ON"); }
        $this->_asegurarRespaldo();

        $this->_con->begin();
        try {
            // El candado de crear y corregir documentos: nadie registra ese
            // numero ni le abre una cuenta mientras se borra.
            $r = $this->_fila(
                "SET NOCOUNT ON; DECLARE @r INT;
                 EXEC @r = sp_getapplock @Resource = 'erp_contribuyente_documento', @LockMode = 'Exclusive',
                                         @LockOwner = 'Transaction', @LockTimeout = 15000;
                 SELECT @r AS r;");
            if (!$r || (int) $r['r'] < 0) {
                throw new EliminarContribuyenteException('El sistema está registrando otro contribuyente en este momento. Intente de nuevo en unos segundos.');
            }
            // Las filas quedan bloqueadas ANTES de revisar: si justo ahora presenta
            // o paga, o termina primero (y la revision lo ve) o ya no encuentra nada.
            $this->_fila('SELECT COUNT(*) AS n FROM ind_contribuyentes WITH (UPDLOCK, HOLDLOCK) WHERE ind_Id = ?', [$C]);
            foreach (self::MODULOS as [, , $t, $p]) {
                if ($this->_tabla($t)) { $this->_fila("SELECT COUNT(*) AS n FROM $t WITH (UPDLOCK, HOLDLOCK) WHERE {$p}_IdContribuyente = ?", [$C]); }
            }

            $v = $this->revisar($C, $conCuenta);
            if (!$v) { throw new EliminarContribuyenteException('Ese contribuyente ya no existe.'); }
            $motivos = array_merge($v['impide'], $conCuenta ? $v['impideCuenta'] : []);
            if ($motivos) { throw new EliminarContribuyenteException('No se puede eliminar. ' . implode(' ', $motivos)); }
            if ((isset($esperado['documento']) && (string) $esperado['documento'] !== $v['contribuyente']['documento'])
                || (isset($esperado['suyas']) && (int) $esperado['suyas'] !== $v['suyas'])) {
                throw new EliminarContribuyenteException('Los datos de este contribuyente cambiaron mientras usted los revisaba. Ábralo de nuevo y vuelva a revisar antes de eliminarlo.');
            }

            $lote = 'contribuyente-' . $v['contribuyente']['documento'] . '-' . date('Ymd-His');
            $borradas = 0;
            $hechos = [];
            foreach ($v['pasos'] as [$t, $donde, $n]) {
                if ($n === 0) { continue; }
                $this->_con->consultar(
                    "INSERT INTO dbo.ind_eliminados_respaldo (elr_Lote, elr_Documento, elr_Tabla, elr_Filas, elr_IdUsuario, elr_Usuario, elr_Datos)
                     SELECT ?, ?, ?, ?, ?, ?, (SELECT * FROM $t WHERE $donde FOR JSON PATH, INCLUDE_NULL_VALUES)",
                    [$lote, $v['contribuyente']['documento'], $t, $n, isset($quien['id']) ? (int) $quien['id'] : null, $quien['usuario'] ?? null]);
                $d = $this->_fila("SET NOCOUNT ON; DELETE FROM $t WHERE $donde; SELECT @@ROWCOUNT AS n;");
                if ((int) $d['n'] !== $n) { throw new \RuntimeException("$t: se esperaban $n filas y se borraron {$d['n']} (alguien la modifico mientras tanto)"); }
                $borradas += $n;
                $hechos[] = [$t, $n];
            }
            $queda = $this->_cuenta('ind_contribuyentes', "ind_Id = $C");
            $copia = (int) $this->_fila('SELECT ISNULL(SUM(elr_Filas), 0) AS n FROM dbo.ind_eliminados_respaldo WHERE elr_Lote = ?', [$lote])['n'];
            if ($queda !== 0 || $copia !== $borradas) { throw new \RuntimeException("la comprobacion final no cuadra (queda $queda, respaldo $copia de $borradas)"); }
            $this->_con->commit();
        } catch (\Throwable $e) {
            try { $this->_con->rollback(); } catch (\Throwable $e2) { /* ya no habia transaccion */ }
            throw $e;
        }

        return ['lote' => $lote, 'total' => $borradas, 'pasos' => $hechos];
    }

    /**
     * La tabla de copias, la misma que usan unificar_contribuyente.php y
     * marcar_correccion.php. Quien elimino se agrego el 2026-12-22: las filas de
     * antes quedan con NULL.
     */
    private function _asegurarRespaldo()
    {
        if (!$this->_tabla('ind_eliminados_respaldo')) {
            $this->_con->consultar("CREATE TABLE dbo.ind_eliminados_respaldo (
                elr_Id        INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_ind_eliminados_respaldo PRIMARY KEY,
                elr_Lote      VARCHAR(40)   NOT NULL,
                elr_Fecha     DATETIME2(0)  NOT NULL CONSTRAINT DF_elr_Fecha DEFAULT (GETDATE()),
                elr_Documento VARCHAR(20)   NOT NULL,
                elr_Tabla     VARCHAR(80)   NOT NULL,
                elr_Filas     INT           NOT NULL,
                elr_Datos     NVARCHAR(MAX) NULL)");
        }
        if (!$this->_columna('ind_eliminados_respaldo', 'elr_IdUsuario')) {
            $this->_con->consultar('ALTER TABLE dbo.ind_eliminados_respaldo ADD elr_IdUsuario INT NULL, elr_Usuario NVARCHAR(100) NULL');
        }
        $this->_hay = [];
    }
}
