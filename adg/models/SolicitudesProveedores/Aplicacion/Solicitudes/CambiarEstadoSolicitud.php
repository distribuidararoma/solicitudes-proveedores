<?php
namespace SolicitudesProveedores\Aplicacion\Solicitudes;

use SolicitudesProveedores\Aplicacion\Entrada;
use SolicitudesProveedores\Dominio\Actor;
use SolicitudesProveedores\Dominio\EstadoSolicitud;
use SolicitudesProveedores\Dominio\Excepcion\NoEncontradoException;
use SolicitudesProveedores\Dominio\PoliticaAcceso;
use SolicitudesProveedores\Dominio\Puerto\Notificador;
use SolicitudesProveedores\Dominio\Puerto\SeguimientoRepositorio;
use SolicitudesProveedores\Dominio\Puerto\SolicitudRepositorio;
use SolicitudesProveedores\Dominio\Puerto\Transaccion;
use SolicitudesProveedores\Dominio\Validacion\Reglas;
use SolicitudesProveedores\Dominio\Validacion\Validador;

class CambiarEstadoSolicitud
{
    private $solicitudes;
    private $seguimiento;
    private $politica;
    private $transaccion;
    private $notificador;
    private $limite;

    public function __construct(SolicitudRepositorio $solicitudes, SeguimientoRepositorio $seguimiento,
                                PoliticaAcceso $politica, Transaccion $transaccion, Notificador $notificador, $limiteMercadeo = 500)
    {
        $this->limite      = (int) $limiteMercadeo;
        $this->solicitudes = $solicitudes;
        $this->seguimiento = $seguimiento;
        $this->politica    = $politica;
        $this->transaccion = $transaccion;
        $this->notificador = $notificador;
    }

    /**
     * Reglas extra segun el estado destino. Agregue aqui nuevas exigencias por estado.
     * @return Validador
     */
    protected function validadorPara($estadoDestino)
    {
        $v = new Validador();
        $v->campo('estado', 'Estado', array(new Reglas\Requerido(), new Reglas\EnLista(EstadoSolicitud::todos())))
          ->campo('comentario', 'Comentario', array(new Reglas\LongitudMaxima($this->limite)));

        if ($estadoDestino === EstadoSolicitud::FINALIZADO) {
            $v->campo('comentario', 'La respuesta de cierre', array(
                new Reglas\Requerido(), new Reglas\LongitudMinima(5), new Reglas\LongitudMaxima($this->limite),
            ));
        } elseif ($estadoDestino === EstadoSolicitud::DEVUELTO) {
            // El proveedor necesita saber que debe corregir
            $v->campo('comentario', 'El motivo de la devolucion', array(
                new Reglas\Requerido(), new Reglas\LongitudMinima(5), new Reglas\LongitudMaxima($this->limite),
            ));
        }
        return $v;
    }

    public function ejecutar(Actor $actor, array $entrada)
    {
        $s = $this->solicitudes->obtener(Entrada::entero($entrada, 'id'));
        if ($s === null || !$this->politica->puedeVer($actor, $s)) {
            throw new NoEncontradoException('La solicitud no existe o no tiene acceso a ella');
        }
        $this->politica->asegurar(
            $this->politica->puedeCambiarEstado($actor, $s),
            'No puede cambiar el estado: la solicitud esta finalizada, devuelta al proveedor o asignada a otra persona'
        );

        $datos = array(
            'estado'     => Entrada::texto($entrada, 'estado'),
            'comentario' => Entrada::texto($entrada, 'comentario'),
        );
        $this->validadorPara($datos['estado'])->validar($datos);

        // Quien la pone en curso sin que este asignada, la toma
        $asignadoAnterior = null;
        $autoAsignada     = false;
        if (!$s->estaAsignada()) {
            $asignadoAnterior = $s->asignar($actor->id());
            $autoAsignada     = true;
        }
        $estadoAnterior = $s->cambiarEstado($datos['estado']);

        $repo        = $this->solicitudes;
        $seguimiento = $this->seguimiento;
        $this->transaccion->ejecutar(function () use ($repo, $seguimiento, $s, $actor, $datos, $estadoAnterior, $autoAsignada, $asignadoAnterior) {
            if ($autoAsignada) {
                $repo->actualizarAsignacion($s);
                $seguimiento->registrarEvento($s->id(), $actor->id(), 'ASIGNADA', array(
                    'asignado_anterior' => $asignadoAnterior,
                    'asignado_nuevo'    => $actor->id(),
                ));
            }
            $repo->actualizarEstado($s);
            $comentarioId = null;
            if ($datos['comentario'] !== '') {
                // DEVOLUCION se muestra en rojo al proveedor; RESPUESTA es el cierre de mercadeo
                $tipo = $s->estado() === EstadoSolicitud::DEVUELTO ? 'DEVOLUCION'
                      : ($s->estado() === EstadoSolicitud::FINALIZADO ? 'RESPUESTA' : 'CHAT');
                $comentarioId = $seguimiento->agregarComentario($s->id(), $actor->id(), $datos['comentario'], false, $tipo);
            }
            if ($s->estado() === EstadoSolicitud::FINALIZADO) {
                $repo->guardarRespuesta($s->id(), $datos['comentario']);
            }
            $seguimiento->registrarEvento($s->id(), $actor->id(), 'ESTADO', array(
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo'    => $s->estado(),
                'detalle'         => $comentarioId ? 'Con comentario' : null,
            ));
        });

        $this->notificador->notificar('SOLICITUD_ESTADO', array(
            'id' => $s->id(), 'estado' => $s->estado(), 'anterior' => $estadoAnterior, 'actor' => $actor->id(),
            'actor_es_proveedor' => $actor->esProveedor(), 'comentario' => $datos['comentario'],
        ));
        return array('id' => $s->id(), 'estado' => $s->estado());
    }
}
