/* ============================================================================
   063 — Permiso para eliminar contribuyentes creados por error
   ----------------------------------------------------------------------------
   Pedido de la Alcaldía de Paipa (2026-12-22): cuando alguien se inscribe con el
   documento mal escrito, que la Alcaldía lo resuelva desde la pantalla
   Contribuyentes, sin pedírselo a nadie.

   QUÉ HACE
   Un permiso en el grupo "Alcaldía" del panel de Roles (necesita la 040):
     alcaldia.contribuyentes.eliminar   Eliminar contribuyentes creados por error
   El Administrador lo tiene siempre; los demás roles, si se prende. No se reparte
   solo a ningún rol.

   Lo que se puede borrar y lo que no lo decide el servidor
   (business/class.eliminarContribuyente.php), que guarda la copia en
   ind_eliminados_respaldo y crea esa tabla la primera vez.

   RIESGO: bajo. Un permiso nuevo; no toca nada existente. Re-ejecutable.
   ============================================================================ */

SET NOCOUNT ON;
GO

IF COL_LENGTH('dbo.conf_submodulo', 'subMod_Clave') IS NOT NULL
   AND EXISTS (SELECT 1 FROM dbo.conf_modulo WHERE mod_Clave = 'alcaldia')
BEGIN
    DECLARE @modulo INT, @orden INT;
    SELECT @modulo = mod_Id FROM dbo.conf_modulo WHERE mod_Clave = 'alcaldia';
    SELECT @orden = ISNULL(MAX(subMod_Orden), 0) + 1 FROM dbo.conf_submodulo WHERE subMod_IdModulo = @modulo;

    IF NOT EXISTS (SELECT 1 FROM dbo.conf_submodulo WHERE subMod_Clave = 'alcaldia.contribuyentes.eliminar')
    BEGIN
        INSERT INTO dbo.conf_submodulo (subMod_Nombre, subMod_Descripcion, subMod_IdModulo, subMod_Clave, subMod_Orden)
        VALUES (N'Eliminar contribuyentes creados por error',
                N'Borra un contribuyente inscrito con datos equivocados, con sus borradores y establecimientos y, si se marca, la cuenta con la que entra. No deja borrar a quien ya presentó o pagó algo. Queda una copia y quién lo hizo.',
                @modulo, 'alcaldia.contribuyentes.eliminar', @orden);
        PRINT '  + permiso alcaldia.contribuyentes.eliminar';
    END
END
ELSE
BEGIN
    -- Error visible y sin registro: al aplicar la 040, esta se vuelve a aplicar.
    RAISERROR('063: falta la migracion 040 (catalogo de permisos de los roles). Aplique la 040 y despues vuelva a aplicar la 063.', 16, 1);
    SET NOEXEC ON;
END
GO

IF NOT EXISTS (SELECT 1 FROM dbo.conf_migraciones WHERE mig_Nombre = '063_eliminar_contribuyentes')
    INSERT INTO dbo.conf_migraciones (mig_Nombre, mig_Nota)
    VALUES ('063_eliminar_contribuyentes',
            N'Permiso alcaldia.contribuyentes.eliminar: boton Eliminar en Contribuyentes para inscripciones con datos equivocados (sin nada presentado ni pagado).');
GO

SET NOEXEC OFF;
GO

/* ----------------------------------------------------------------------------
   VUELTA ATRÁS

       DELETE p FROM dbo.conf_permisos p
         JOIN dbo.conf_submodulo s ON s.subMod_Id = p.per_IdSubmodulo
        WHERE s.subMod_Clave = 'alcaldia.contribuyentes.eliminar';
       DELETE FROM dbo.conf_submodulo WHERE subMod_Clave = 'alcaldia.contribuyentes.eliminar';
       DELETE FROM dbo.conf_migraciones WHERE mig_Nombre = '063_eliminar_contribuyentes';
   ---------------------------------------------------------------------------- */
