<?php
namespace SolicitudesProveedores\Aplicacion\Dashboard;

use SolicitudesProveedores\Aplicacion\Entrada;
use SolicitudesProveedores\Dominio\Actor;
use SolicitudesProveedores\Dominio\Alcance;
use SolicitudesProveedores\Dominio\EstadoSolicitud;
use SolicitudesProveedores\Dominio\Excepcion\ValidacionException;
use SolicitudesProveedores\Dominio\PoliticaAcceso;
use SolicitudesProveedores\Dominio\Puerto\DashboardRepositorio;

/**
 * Reporte de respuestas de mercadeo: fecha de solicitud, fechas inicial/final, fecha de respuesta,
 * proveedor, quien atendio, tiempo de ejecucion (asignacion -> finalizacion sin el tiempo devuelto),
 * tipo, descripcion de la solicitud y de la respuesta.
 * Respeta la independencia entre organizaciones (Alcance); solo el administrador elige organizacion.
 */
class ObtenerReporte
{
    private $dashboard;
    private $politica;
    private $config;

    public function __construct(DashboardRepositorio $dashboard, PoliticaAcceso $politica, array $config)
    {
        $this->dashboard = $dashboard;
        $this->politica  = $politica;
        $this->config    = $config;
    }

    public function ejecutar(Actor $actor, array $entrada)
    {
        $this->politica->asegurar($this->politica->puedeVerDashboard($actor));

        $estado = Entrada::texto($entrada, 'estado');
        $org    = Entrada::texto($entrada, 'organizacion');
        $porPag = Entrada::entero($entrada, 'por_pagina', $this->config['paginacion']['por_pagina']);

        $filtros = array(
            'estado'       => EstadoSolicitud::existe($estado) ? $estado : '',
            'proveedor'    => Entrada::entero($entrada, 'proveedor'),
            'tipo_id'      => Entrada::entero($entrada, 'tipo_id'),
            'asignado_a'   => Entrada::entero($entrada, 'asignado_a'),
            // Solo el administrador puede escoger organizacion; los demas quedan limitados por el alcance
            'organizacion' => $actor->esAdministrador() && isset($this->config['organizaciones'][$org]) ? $org : '',
            'desde'        => Entrada::fecha($entrada, 'desde'),
            'hasta'        => Entrada::fecha($entrada, 'hasta'),
            'inicio_desde' => Entrada::fecha($entrada, 'inicio_desde'),
            'inicio_hasta' => Entrada::fecha($entrada, 'inicio_hasta'),
            'pagina'       => max(1, Entrada::entero($entrada, 'pagina', 1)),
            'por_pagina'   => max(1, min($this->config['paginacion']['maximo'], $porPag)),
        );
        foreach (array(array('desde', 'hasta'), array('inicio_desde', 'inicio_hasta')) as $par) {
            if ($filtros[$par[0]] !== '' && $filtros[$par[1]] !== '' && $filtros[$par[0]] > $filtros[$par[1]]) {
                throw new ValidacionException('La fecha inicial no puede ser mayor que la final', array($par[0] => 'Rango invalido'));
            }
        }

        $datos = $this->dashboard->reporte($filtros, Alcance::para($actor, $this->config));
        $datos['pagina']     = $filtros['pagina'];
        $datos['por_pagina'] = $filtros['por_pagina'];
        return $datos;
    }
}
