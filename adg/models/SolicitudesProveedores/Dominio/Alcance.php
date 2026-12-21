<?php
namespace SolicitudesProveedores\Dominio;

/**
 * Traduce la PoliticaAcceso a restricciones de consulta (lo que el actor puede listar).
 * Debe mantenerse coherente con PoliticaAcceso::puedeVer().
 */
class Alcance
{
    public static function para(Actor $actor, array $config)
    {
        // Sin organizacion: valor que no coincide con ninguna (no ve nada)
        $org = $actor->organizacion() !== '' ? $actor->organizacion() : '-';

        if ($actor->esAdministrador()) {
            $limita = !$config['administrador_ve_todas_las_organizaciones'] && $actor->organizacion() !== '';
            return $limita ? array('organizacion' => $org) : array();
        }
        if ($actor->esProveedor()) {
            // El mismo laboratorio puede existir en las dos organizaciones: se filtra tambien por organizacion
            $alcance = array('codigo_sap_proveedor' => $actor->codigoSap(), 'organizacion' => $org);
            if (!$config['proveedor_ve_todo_el_laboratorio']) {
                $alcance['usuario_id'] = $actor->id();
            }
            return $alcance;
        }
        if ($actor->esGestor()) {
            $alcance = array();
            if ($config['gestor_filtra_por_organizacion']) {
                $alcance['organizacion'] = $org;
            }
            if ($config['gestor_filtra_por_proceso_rol'] && $actor->procesoRolId() > 0) {
                $alcance['proceso_id'] = $actor->procesoRolId();
            }
            return $alcance;
        }
        // Sin rol valido: nada visible
        return array('usuario_id' => -1);
    }
}
