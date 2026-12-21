<?php
namespace SolicitudesProveedores\Dominio;

use SolicitudesProveedores\Dominio\Excepcion\AccesoDenegadoException;

/**
 * Reglas de autorizacion del modulo. Un solo lugar para "quien puede que".
 * La UI no decide permisos: los recibe calculados desde aqui (ver permisos()).
 */
class PoliticaAcceso
{
    private $config;

    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public function asegurar($condicion, $mensaje = null)
    {
        if (!$condicion) {
            throw $mensaje === null ? new AccesoDenegadoException() : new AccesoDenegadoException($mensaje);
        }
    }

    public function puedeAdministrarTipos(Actor $actor)
    {
        return $actor->esAdministrador();
    }

    public function puedeCrearSolicitud(Actor $actor)
    {
        // Sin organizacion no se sabria a que equipo de mercadeo le llega
        return $actor->esProveedor() && $actor->codigoSap() > 0 && $actor->organizacion() !== '';
    }

    /**
     * Independencia entre organizaciones: cada una solo ve lo que le llega.
     * Sin organizacion asignada no se ve nada (salvo el administrador, segun config).
     */
    private function mismaOrganizacion(Actor $actor, Solicitud $s)
    {
        return $actor->organizacion() !== '' && $s->organizacion() === $actor->organizacion();
    }

    private function filtraPorOrganizacion(Actor $actor)
    {
        if ($actor->esAdministrador()) {
            return !$this->config['administrador_ve_todas_las_organizaciones'] && $actor->organizacion() !== '';
        }
        return (bool) $this->config['gestor_filtra_por_organizacion'];
    }

    public function puedeVerDashboard(Actor $actor)
    {
        return $actor->esGestor();
    }

    public function puedeVer(Actor $actor, Solicitud $s)
    {
        if ($actor->esAdministrador()) {
            return !$this->filtraPorOrganizacion($actor) || $this->mismaOrganizacion($actor, $s);
        }
        if ($actor->esProveedor()) {
            // Un mismo laboratorio (CODIGO_SAP) puede existir en las dos organizaciones: no se mezclan
            if ($s->codigoSapProveedor() !== $actor->codigoSap() || !$this->mismaOrganizacion($actor, $s)) {
                return false;
            }
            return $this->config['proveedor_ve_todo_el_laboratorio'] || $s->usuarioId() === $actor->id();
        }
        if ($actor->esGestor()) {
            if ($this->filtraPorOrganizacion($actor) && !$this->mismaOrganizacion($actor, $s)) {
                return false;
            }
            if ($this->config['gestor_filtra_por_proceso_rol'] && $actor->procesoRolId() > 0
                && $s->procesoId() !== $actor->procesoRolId()) {
                return false;
            }
            return true;
        }
        return false;
    }

    /**
     * Gerente/administrador: asigna a cualquier gestor.
     * Auxiliar: solo se asigna a si mismo y solo si nadie la tiene.
     */
    public function puedeAsignar(Actor $actor, Solicitud $s, $destinoId)
    {
        if ($s->estaFinalizada() || !$this->puedeVer($actor, $s)) {
            return false;
        }
        if ($actor->esSupervisor()) {
            return true;
        }
        if ($actor->esAuxiliar()) {
            return (int) $destinoId === $actor->id() && !$s->estaAsignada();
        }
        return false;
    }

    public function puedeCambiarEstado(Actor $actor, Solicitud $s)
    {
        // Devuelta: la pelota esta del lado del proveedor, mercadeo espera que reenvie
        if ($s->estaFinalizada() || $s->estaDevuelta() || !$this->puedeVer($actor, $s) || !$actor->esGestor()) {
            return false;
        }
        if ($actor->esSupervisor()) {
            return true;
        }
        // Auxiliar: sobre las suyas, o tomando una sin asignar
        return !$s->estaAsignada() || $s->asignadoA() === $actor->id();
    }

    public function puedeComentar(Actor $actor, Solicitud $s)
    {
        if (!$this->puedeVer($actor, $s)) {
            return false;
        }
        if ($actor->esProveedor()) {
            return !$s->estaFinalizada();
        }
        return $actor->esGestor();
    }

    /** El proveedor responde a una devolucion y la reenvia a mercadeo. */
    public function puedeReenviar(Actor $actor, Solicitud $s)
    {
        return $actor->esProveedor() && $s->estaDevuelta() && $this->puedeVer($actor, $s);
    }

    public function puedeVerComentariosInternos(Actor $actor)
    {
        return $actor->esGestor();
    }

    /** Permisos calculados para pintar la UI del detalle. */
    public function permisos(Actor $actor, Solicitud $s)
    {
        $cambiaEstado = $this->puedeCambiarEstado($actor, $s);
        return array(
            'asignar_a_otros'  => !$s->estaFinalizada() && $actor->esSupervisor() && $this->puedeVer($actor, $s),
            'tomar'            => $this->puedeAsignar($actor, $s, $actor->id()) && $s->asignadoA() !== $actor->id(),
            'cambiar_estado'   => $cambiaEstado,
            'estados_destino'  => $cambiaEstado ? EstadoSolicitud::siguientes($s->estado()) : array(),
            'reenviar'         => $this->puedeReenviar($actor, $s),
            'comentar'         => $this->puedeComentar($actor, $s),
            'comentar_interno' => $actor->esGestor(),
        );
    }
}
