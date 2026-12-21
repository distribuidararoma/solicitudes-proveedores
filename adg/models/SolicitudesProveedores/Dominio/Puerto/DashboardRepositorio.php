<?php
namespace SolicitudesProveedores\Dominio\Puerto;

interface DashboardRepositorio
{
    /**
     * @param array $filtros desde, hasta, proveedor, tipo_id, asignado_a
     * @param array $alcance
     * @param array $sla     alerta, critico (horas)
     */
    public function resumen(array $filtros, array $alcance, array $sla);

    /**
     * Reporte de respuestas de mercadeo, paginado, con resumen del mismo filtro.
     * @param array $filtros estado, proveedor, tipo_id, asignado_a, organizacion, desde, hasta,
     *                       inicio_desde, inicio_hasta, pagina, por_pagina
     * @return array filas, total, resumen, por_responsable, por_organizacion
     */
    public function reporte(array $filtros, array $alcance);
}
