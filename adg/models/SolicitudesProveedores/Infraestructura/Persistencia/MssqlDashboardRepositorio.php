<?php
namespace SolicitudesProveedores\Infraestructura\Persistencia;

use SolicitudesProveedores\Dominio\Puerto\DashboardRepositorio;

/** Modelo de lectura del dashboard de mercadeo. */
class MssqlDashboardRepositorio implements DashboardRepositorio
{
    private $db;

    public function __construct(ConexionMssql $db)
    {
        $this->db = $db;
    }

    public function resumen(array $filtros, array $alcance, array $sla)
    {
        $params = array('sla_critico' => (int) $sla['critico'] * 60, 'sla_alerta' => (int) $sla['alerta'] * 60);
        $where  = SqlComun::condiciones($filtros, $alcance, 0, $params, $this->db);
        $from   = SqlComun::FROM_SOLICITUDES . ' LEFT JOIN T_USUARIOS A ON A.ID = S.ASIGNADO_A WHERE ' . $where;
        $abiertaMin = 'DATEDIFF(MINUTE, S.FECHA_CREACION, GETDATE())';
        // Tiempo de respuesta = desde que se asigna hasta que finaliza, sin contar el tiempo devuelto
        $ejecucion  = SqlComun::MIN_EJECUCION;

        $kpi = $this->db->fila(
            "SELECT COUNT(*) AS TOTAL,
                    SUM(CASE WHEN S.ESTADO = 'PENDIENTE' THEN 1 ELSE 0 END) AS PENDIENTE,
                    SUM(CASE WHEN S.ESTADO = 'EN_CURSO' THEN 1 ELSE 0 END) AS EN_CURSO,
                    SUM(CASE WHEN S.ESTADO = 'DEVUELTO' THEN 1 ELSE 0 END) AS DEVUELTO,
                    SUM(CASE WHEN S.ESTADO = 'FINALIZADO' THEN 1 ELSE 0 END) AS FINALIZADO,
                    SUM(CASE WHEN S.ESTADO <> 'FINALIZADO' AND S.ASIGNADO_A IS NULL THEN 1 ELSE 0 END) AS SIN_ASIGNAR,
                    SUM(CASE WHEN S.ESTADO <> 'FINALIZADO' AND $abiertaMin >= :sla_critico THEN 1 ELSE 0 END) AS CRITICAS,
                    SUM(CASE WHEN S.ESTADO <> 'FINALIZADO' AND $abiertaMin >= :sla_alerta AND $abiertaMin < :sla_critico THEN 1 ELSE 0 END) AS EN_ALERTA,
                    AVG(CASE WHEN S.ESTADO = 'FINALIZADO' THEN CAST(DATEDIFF(MINUTE, S.FECHA_CREACION, S.FECHA_FINALIZACION) AS FLOAT) END) AS MIN_PROM_RESOLUCION,
                    AVG(CASE WHEN S.ESTADO = 'FINALIZADO' AND S.FECHA_INICIO_EJECUCION IS NOT NULL THEN CAST($ejecucion AS FLOAT) END) AS MIN_PROM_EJECUCION,
                    AVG(CASE WHEN S.FECHA_INICIO_GESTION IS NOT NULL THEN CAST(DATEDIFF(MINUTE, S.FECHA_CREACION, S.FECHA_INICIO_GESTION) AS FLOAT) END) AS MIN_PROM_ATENCION
             $from",
            $params
        );

        $listaAbiertas = "SELECT TOP 100 S.ID, S.ASUNTO, S.ESTADO, T.NOMBRE AS TIPO, TE.NOMBRES AS PROVEEDOR,
                    S.ASIGNADO_A, A.NOMBRES + ' ' + A.APELLIDOS AS ASIGNADO,
                    " . SqlComun::fecha('S.FECHA_CREACION') . " AS FECHA_CREACION,
                    " . SqlComun::fecha('S.FECHA_INICIO') . " AS FECHA_INICIO,
                    " . SqlComun::DIAS_RESTANTES . " AS DIAS_RESTANTES,
                    $abiertaMin AS MINUTOS,
                    CASE WHEN S.FECHA_ASIGNACION IS NULL THEN NULL ELSE DATEDIFF(MINUTE, S.FECHA_ASIGNACION, GETDATE()) END AS MINUTOS_ASIGNADA
             $from AND S.ESTADO <> 'FINALIZADO'";

        $sinAsignar = $this->db->consultar($listaAbiertas . ' AND S.ASIGNADO_A IS NULL ORDER BY S.FECHA_CREACION', $params);
        $enProceso  = $this->db->consultar($listaAbiertas . ' AND S.ASIGNADO_A IS NOT NULL ORDER BY S.FECHA_CREACION', $params);

        $porGestor = $this->db->consultar(
            "SELECT S.ASIGNADO_A AS ID, MAX(A.NOMBRES + ' ' + A.APELLIDOS) AS NOMBRE,
                    SUM(CASE WHEN S.ESTADO = 'PENDIENTE' THEN 1 ELSE 0 END) AS PENDIENTE,
                    SUM(CASE WHEN S.ESTADO = 'EN_CURSO' THEN 1 ELSE 0 END) AS EN_CURSO,
                    SUM(CASE WHEN S.ESTADO = 'DEVUELTO' THEN 1 ELSE 0 END) AS DEVUELTO,
                    SUM(CASE WHEN S.ESTADO = 'FINALIZADO' THEN 1 ELSE 0 END) AS FINALIZADO,
                    AVG(CASE WHEN S.ESTADO = 'FINALIZADO' AND S.FECHA_INICIO_EJECUCION IS NOT NULL THEN CAST($ejecucion AS FLOAT) END) AS MIN_PROM_EJECUCION
             $from AND S.ASIGNADO_A IS NOT NULL
             GROUP BY S.ASIGNADO_A ORDER BY MAX(A.NOMBRES)",
            $params
        );

        $porTipo = $this->db->consultar(
            "SELECT S.TIPO_ID AS ID, MAX(T.NOMBRE) AS NOMBRE, COUNT(*) AS TOTAL,
                    SUM(CASE WHEN S.ESTADO <> 'FINALIZADO' THEN 1 ELSE 0 END) AS ABIERTAS
             $from GROUP BY S.TIPO_ID ORDER BY COUNT(*) DESC",
            $params
        );

        $porProveedor = $this->db->consultar(
            "SELECT TOP 10 S.CODIGO_SAP_PROVEEDOR AS CODIGO_SAP, MAX(TE.NOMBRES) AS NOMBRE, COUNT(*) AS TOTAL,
                    SUM(CASE WHEN S.ESTADO <> 'FINALIZADO' THEN 1 ELSE 0 END) AS ABIERTAS
             $from GROUP BY S.CODIGO_SAP_PROVEEDOR ORDER BY COUNT(*) DESC",
            $params
        );

        $porOrganizacion = $this->promedioPorOrganizacion($from, $params, $ejecucion);

        $kpi = $kpi ? $kpi : array();
        foreach ($kpi as $k => $v) {
            $kpi[$k] = $v === null ? 0 : (float) $v;
        }

        return array(
            'kpi'           => $kpi,
            'sin_asignar'   => $sinAsignar,
            'en_proceso'    => $enProceso,
            'por_gestor'    => $porGestor,
            'por_tipo'      => $porTipo,
            'por_proveedor' => $porProveedor,
            'por_organizacion' => $porOrganizacion,
        );
    }

    /** Promedio de respuesta (asignacion -> finalizacion, sin tiempo devuelto) por organizacion. */
    private function promedioPorOrganizacion($from, array $params, $ejecucion)
    {
        return $this->db->consultar(
            "SELECT ISNULL(S.ORGANIZACION_VENTA, '') AS ORGANIZACION, COUNT(*) AS TOTAL,
                    SUM(CASE WHEN S.ESTADO = 'FINALIZADO' THEN 1 ELSE 0 END) AS FINALIZADAS,
                    AVG(CASE WHEN S.ESTADO = 'FINALIZADO' AND S.FECHA_INICIO_EJECUCION IS NOT NULL THEN CAST($ejecucion AS FLOAT) END) AS MIN_PROM_EJECUCION
             $from GROUP BY ISNULL(S.ORGANIZACION_VENTA, '') ORDER BY 1",
            $params
        );
    }

    /**
     * Reporte de respuestas de mercadeo (una fila por solicitud) + resumen del mismo filtro.
     * @param array $filtros estado, proveedor, tipo_id, asignado_a, organizacion, desde/hasta (creacion),
     *                       inicio_desde/inicio_hasta (fecha inicial de la solicitud), pagina, por_pagina
     */
    public function reporte(array $filtros, array $alcance)
    {
        $params    = array();
        $where     = SqlComun::condiciones($filtros, $alcance, 0, $params, $this->db);
        $ejecucion = SqlComun::MIN_EJECUCION;
        $from      = SqlComun::FROM_SOLICITUDES . ' LEFT JOIN T_USUARIOS A ON A.ID = S.ASIGNADO_A WHERE ' . $where;

        $total = (int) $this->db->valor('SELECT COUNT(*) ' . $from, $params);
        $desde = ($filtros['pagina'] - 1) * $filtros['por_pagina'] + 1;
        $hasta = $desde + $filtros['por_pagina'] - 1;

        $filas = $this->db->consultar(
            "SELECT * FROM (
                SELECT ROW_NUMBER() OVER (ORDER BY S.FECHA_CREACION DESC, S.ID DESC) AS RN,
                       S.ID, ISNULL(S.ORGANIZACION_VENTA, '') AS ORGANIZACION, S.ESTADO, T.NOMBRE AS TIPO,
                       S.CODIGO_SAP_PROVEEDOR, TE.NOMBRES AS PROVEEDOR,
                       A.NOMBRES + ' ' + A.APELLIDOS AS ATENDIO,
                       S.ASUNTO, CAST(S.OBSERVACION AS varchar(4000)) AS DESCRIPCION, S.RESPUESTA,
                       " . SqlComun::fecha('S.FECHA_CREACION') . " AS FECHA_CREACION,
                       " . SqlComun::fecha('S.FECHA_INICIO') . " AS FECHA_INICIO,
                       " . SqlComun::fecha('S.FECHA_FIN') . " AS FECHA_FIN,
                       " . SqlComun::fecha('S.FECHA_INICIO_EJECUCION') . " AS FECHA_ASIGNACION,
                       " . SqlComun::fecha('ISNULL(S.FECHA_RESPUESTA, S.FECHA_FINALIZACION)') . " AS FECHA_RESPUESTA,
                       $ejecucion AS MIN_EJECUCION,
                       S.MINUTOS_PAUSA + CASE WHEN S.FECHA_DEVOLUCION IS NULL THEN 0 ELSE DATEDIFF(MINUTE, S.FECHA_DEVOLUCION, GETDATE()) END AS MIN_DEVUELTA
                $from
             ) X WHERE X.RN BETWEEN :rn_desde AND :rn_hasta ORDER BY X.RN",
            array_merge($params, array('rn_desde' => (int) $desde, 'rn_hasta' => (int) $hasta))
        );

        $resumen = $this->db->fila(
            "SELECT COUNT(*) AS TOTAL,
                    SUM(CASE WHEN S.ESTADO = 'PENDIENTE' THEN 1 ELSE 0 END) AS PENDIENTE,
                    SUM(CASE WHEN S.ESTADO = 'EN_CURSO' THEN 1 ELSE 0 END) AS EN_CURSO,
                    SUM(CASE WHEN S.ESTADO = 'DEVUELTO' THEN 1 ELSE 0 END) AS DEVUELTO,
                    SUM(CASE WHEN S.ESTADO = 'FINALIZADO' THEN 1 ELSE 0 END) AS FINALIZADO,
                    AVG(CASE WHEN S.ESTADO = 'FINALIZADO' AND S.FECHA_INICIO_EJECUCION IS NOT NULL THEN CAST($ejecucion AS FLOAT) END) AS MIN_PROM_EJECUCION
             $from",
            $params
        );
        $resumen = $resumen ? $resumen : array();
        foreach ($resumen as $k => $v) {
            $resumen[$k] = $v === null ? 0 : (float) $v;
        }

        $porResponsable = $this->db->consultar(
            "SELECT S.ASIGNADO_A AS ID, MAX(A.NOMBRES + ' ' + A.APELLIDOS) AS NOMBRE, COUNT(*) AS TOTAL,
                    SUM(CASE WHEN S.ESTADO = 'FINALIZADO' THEN 1 ELSE 0 END) AS FINALIZADAS,
                    AVG(CASE WHEN S.ESTADO = 'FINALIZADO' AND S.FECHA_INICIO_EJECUCION IS NOT NULL THEN CAST($ejecucion AS FLOAT) END) AS MIN_PROM_EJECUCION
             $from AND S.ASIGNADO_A IS NOT NULL GROUP BY S.ASIGNADO_A ORDER BY MAX(A.NOMBRES)",
            $params
        );

        return array(
            'filas'            => $filas,
            'total'            => $total,
            'resumen'          => $resumen,
            'por_responsable'  => $porResponsable,
            'por_organizacion' => $this->promedioPorOrganizacion($from, $params, $ejecucion),
        );
    }
}
