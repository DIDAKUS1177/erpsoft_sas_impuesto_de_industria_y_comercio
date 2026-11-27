/* ============================================================================
   062 — Recibos de pago generados
   ----------------------------------------------------------------------------
   Pedido de Diego (2026-11-27): los intereses de mora que se escriben al
   generar el recibo de pago no quedaban en ninguna parte. El valor viajaba en
   la dirección del recibo y solo salía impreso en el PDF: si después se pagaba
   en el banco, no había rastro de cuánto se liquidó ni de quién lo generó.

   QUÉ CAMBIA

     Una tabla, ind_recibos_pago, con una fila por cada recibo que se genera
     (extensiones/reciboPago.php): la declaración y su módulo, el número, el
     valor de la declaración, los intereses escritos, el total del recibo (el
     que lleva el código de barras), la fecha de "Pague antes de", quién lo
     generó y cuándo (hora de Colombia).

     Para una misma declaración puede haber varios recibos, con intereses
     distintos: se guardan todos y el vigente es el último (rcp_Id mayor).

   NO CAMBIA: ningún cálculo, nada de lo ya pagado ni de las declaraciones.
   Los recibos generados antes de esta migración no se pueden reconstruir.

   RIESGO: bajo. Una tabla nueva que solo recibe INSERT. Re-ejecutable. El
   recibo funciona igual sin esta migración (pregunta si existe la tabla, y un
   fallo al anotar no impide generar el PDF); aplicarla al desplegar.
   ============================================================================ */

SET NOCOUNT ON;
GO
SET QUOTED_IDENTIFIER ON;
SET ANSI_NULLS ON;
GO

IF OBJECT_ID('dbo.ind_recibos_pago', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.ind_recibos_pago (
        rcp_Id             INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_ind_recibos_pago PRIMARY KEY,
        rcp_Modulo         VARCHAR(20)   NOT NULL,   -- ica | reteica | autorreteica
        rcp_IdDeclaracion  INT           NOT NULL,
        rcp_Numero         VARCHAR(30)   NOT NULL,   -- el número impreso en el recibo
        rcp_Subtotal       DECIMAL(18,2) NOT NULL,   -- valor de la declaración
        rcp_Intereses      DECIMAL(18,2) NOT NULL CONSTRAINT DF_rcp_Intereses DEFAULT 0,
        rcp_Total          DECIMAL(18,2) NOT NULL,   -- el del código de barras
        rcp_PagueAntesDe   DATE          NOT NULL,
        rcp_IdUsuario      INT           NULL,       -- conf_usuarios; quien lo generó
        rcp_Fecha          DATETIME      NOT NULL,   -- hora de Colombia
        CONSTRAINT CK_rcp_Modulo CHECK (rcp_Modulo IN ('ica', 'reteica', 'autorreteica'))
    );
    CREATE INDEX IX_ind_recibos_pago_declaracion
        ON dbo.ind_recibos_pago (rcp_Modulo, rcp_IdDeclaracion, rcp_Id DESC);
    PRINT '  + ind_recibos_pago';
END
GO

IF NOT EXISTS (SELECT 1 FROM dbo.conf_migraciones WHERE mig_Nombre = '062_recibos_de_pago_generados')
    INSERT INTO dbo.conf_migraciones (mig_Nombre, mig_Nota)
    VALUES ('062_recibos_de_pago_generados',
            N'Recibos de pago generados (ind_recibos_pago): una fila por recibo con el valor de la declaracion, los intereses de mora escritos, el total, la fecha de Pague antes de, quien lo genero y cuando. El vigente de una declaracion es el ultimo.');
GO

/* ----------------------------------------------------------------------------
   VUELTA ATRÁS

       DROP TABLE dbo.ind_recibos_pago;
       DELETE FROM dbo.conf_migraciones WHERE mig_Nombre = '062_recibos_de_pago_generados';

   Sin la tabla el recibo se genera igual y no anota nada. Se pierde lo
   anotado desde que se aplicó.
   ---------------------------------------------------------------------------- */
