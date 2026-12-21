/* =====================================================================
   MIGRACION v4: ajustes de mercadeo
     - Fechas inicial y final de la solicitud (vigencia del descuento / bonificado / solicitud)
     - Estado DEVUELTO (mercadeo devuelve al proveedor; el tiempo de ejecucion se pausa)
     - Inicio del tiempo de ejecucion al asignar y pausa acumulada por devoluciones
     - Respuesta de mercadeo (cierre) visible en el detalle
     - Tipo de comentario: CHAT (azul), DEVOLUCION (rojo), RESPUESTA
   Ejecutar UNA vez en la base de datos del ADG (despues de v1, v2 y v3).
   ===================================================================== */

/* 1. Solicitudes */
ALTER TABLE [dbo].[T_MER_SOLICITUDES_PROVEEDORES] ADD
  [FECHA_INICIO]           datetime NULL,            /* fecha desde la que se necesita (vigencia) */
  [FECHA_FIN]              datetime NULL,            /* fecha hasta la que aplica (vigencia) */
  [FECHA_INICIO_EJECUCION] datetime NULL,            /* primera asignacion: aqui empieza a contar el tiempo */
  [FECHA_DEVOLUCION]       datetime NULL,            /* mientras esta DEVUELTO: desde cuando esta en pausa */
  [MINUTOS_PAUSA]          int NOT NULL DEFAULT 0,   /* minutos acumulados en estado DEVUELTO */
  [RESPUESTA]              varchar(500) COLLATE Modern_Spanish_CI_AS NULL,  /* respuesta de cierre de mercadeo */
  [FECHA_RESPUESTA]        datetime NULL
GO

/* 2. Estado DEVUELTO en el CHECK */
ALTER TABLE [dbo].[T_MER_SOLICITUDES_PROVEEDORES] DROP CONSTRAINT [T_MER_SOLICITUDES_PROVEEDORES_ck_estado]
GO
ALTER TABLE [dbo].[T_MER_SOLICITUDES_PROVEEDORES] ADD CONSTRAINT [T_MER_SOLICITUDES_PROVEEDORES_ck_estado]
  CHECK ([ESTADO] IN ('PENDIENTE', 'EN_CURSO', 'DEVUELTO', 'FINALIZADO'))
GO

/* 3. Tipo de comentario */
ALTER TABLE [dbo].[T_MER_SOLICITUDES_PROV_COMENTARIOS] ADD [TIPO] varchar(12) COLLATE Modern_Spanish_CI_AS NOT NULL DEFAULT 'CHAT'
GO
ALTER TABLE [dbo].[T_MER_SOLICITUDES_PROV_COMENTARIOS] ADD CONSTRAINT [T_MER_SOL_PROV_COMENT_ck_tipo]
  CHECK ([TIPO] IN ('CHAT', 'DEVOLUCION', 'RESPUESTA'))
GO

/* 4. Datos existentes
   - El tiempo de ejecucion de las ya asignadas cuenta desde su asignacion.
   - La respuesta de las ya finalizadas es el ultimo comentario visible de mercadeo (cortado a 500). */
UPDATE [dbo].[T_MER_SOLICITUDES_PROVEEDORES]
   SET [FECHA_INICIO_EJECUCION] = [FECHA_ASIGNACION]
 WHERE [FECHA_ASIGNACION] IS NOT NULL
GO
UPDATE S
   SET S.[RESPUESTA] = LEFT(CAST(C.[COMENTARIO] AS varchar(max)), 500), S.[FECHA_RESPUESTA] = S.[FECHA_FINALIZACION]
  FROM [dbo].[T_MER_SOLICITUDES_PROVEEDORES] S
 CROSS APPLY (SELECT TOP 1 X.[COMENTARIO]
                FROM [dbo].[T_MER_SOLICITUDES_PROV_COMENTARIOS] X
               INNER JOIN [dbo].[T_USUARIOS] U ON U.[ID] = X.[USUARIO_ID]
               WHERE X.[SOLICITUD_ID] = S.[ID] AND X.[INTERNO] = 0 AND U.[ROLES_ID] <> 9
               ORDER BY X.[FECHA_CREACION] DESC, X.[ID] DESC) C
 WHERE S.[ESTADO] = 'FINALIZADO' AND S.[RESPUESTA] IS NULL
GO

/* 5. Indices para el reporte */
CREATE NONCLUSTERED INDEX [IX_MER_SOL_PROV_ORG] ON [dbo].[T_MER_SOLICITUDES_PROVEEDORES] ([ORGANIZACION_VENTA], [FECHA_CREACION]) INCLUDE ([ESTADO], [ASIGNADO_A])
GO
