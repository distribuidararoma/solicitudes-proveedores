/* =====================================================================
   MIGRACION v5: oficina de ventas en los formatos de descuentos y bonificados.
   Cada fila del Excel indica su OFICINA_VENTAS (T_OFICINAS_VENTAS de la organizacion).
   Las filas anteriores quedan con la oficina vacia. Ejecutar UNA vez (despues de v4).
   ===================================================================== */
ALTER TABLE [dbo].[T_MER_SOLICITUDES_PROV_DESCUENTOS]   ADD [OFICINA_VENTAS] char(4) COLLATE Modern_Spanish_CI_AS NULL
GO
ALTER TABLE [dbo].[T_MER_SOLICITUDES_PROV_BONIFICADOS] ADD [OFICINA_VENTAS] char(4) COLLATE Modern_Spanish_CI_AS NULL
GO
