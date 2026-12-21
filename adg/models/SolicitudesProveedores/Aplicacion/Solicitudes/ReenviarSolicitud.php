<?php
namespace SolicitudesProveedores\Aplicacion\Solicitudes;

use SolicitudesProveedores\Aplicacion\Entrada;
use SolicitudesProveedores\Dominio\Actor;
use SolicitudesProveedores\Dominio\EstadoSolicitud;
use SolicitudesProveedores\Dominio\Excepcion\NoEncontradoException;
use SolicitudesProveedores\Dominio\Excepcion\ValidacionException;
use SolicitudesProveedores\Dominio\PoliticaAcceso;
use SolicitudesProveedores\Dominio\Plantilla\RegistroPlantillas;
use SolicitudesProveedores\Dominio\Puerto\DetalleRepositorio;
use SolicitudesProveedores\Dominio\Puerto\Notificador;
use SolicitudesProveedores\Dominio\Puerto\SeguimientoRepositorio;
use SolicitudesProveedores\Dominio\Puerto\SolicitudRepositorio;
use SolicitudesProveedores\Dominio\Puerto\TipoSolicitudRepositorio;
use SolicitudesProveedores\Dominio\Puerto\Transaccion;
use SolicitudesProveedores\Dominio\ReglasAdjunto;
use SolicitudesProveedores\Dominio\Validacion\Reglas;
use SolicitudesProveedores\Dominio\Validacion\Validador;

/**
 * El proveedor corrige su solicitud devuelta y la reenvia a mercadeo.
 * Puede modificar asunto, descripcion, fechas y adjuntos, y volver a montar el Excel
 * de descuentos / bonificados. DEVUELTO -> PENDIENTE: el responsable se conserva y el
 * tiempo de ejecucion vuelve a correr (el tiempo devuelto no cuenta, ver
 * MssqlSolicitudRepositorio::actualizarEstado).
 *
 * Entrada: id, comentario (mensaje para mercadeo), asunto, observacion, fecha_inicio, fecha_fin,
 * adjuntos (nuevos), retirar_adjuntos (ids de los iniciales a quitar), archivo_excel + filas (opcional).
 */
class ReenviarSolicitud
{
    private $solicitudes;
    private $seguimiento;
    private $tipos;
    private $detalle;
    private $plantillas;
    private $analizador;
    private $reglasAdjunto;
    private $politica;
    private $transaccion;
    private $notificador;
    private $config;

    public function __construct(SolicitudRepositorio $solicitudes, SeguimientoRepositorio $seguimiento,
                                TipoSolicitudRepositorio $tipos, DetalleRepositorio $detalle,
                                RegistroPlantillas $plantillas, AnalizarDetalle $analizador,
                                ReglasAdjunto $reglasAdjunto, PoliticaAcceso $politica,
                                Transaccion $transaccion, Notificador $notificador, array $config)
    {
        $this->solicitudes   = $solicitudes;
        $this->seguimiento   = $seguimiento;
        $this->tipos         = $tipos;
        $this->detalle       = $detalle;
        $this->plantillas    = $plantillas;
        $this->analizador    = $analizador;
        $this->reglasAdjunto = $reglasAdjunto;
        $this->politica      = $politica;
        $this->transaccion   = $transaccion;
        $this->notificador   = $notificador;
        $this->config        = $config;
    }

    public function ejecutar(Actor $actor, array $entrada)
    {
        $s = $this->solicitudes->obtener(Entrada::entero($entrada, 'id'));
        if ($s === null || !$this->politica->puedeVer($actor, $s)) {
            throw new NoEncontradoException('La solicitud no existe o no tiene acceso a ella');
        }
        $this->politica->asegurar($this->politica->puedeReenviar($actor, $s), 'Solo se puede reenviar una solicitud devuelta por mercadeo');

        $datos = array(
            'comentario'   => Entrada::texto($entrada, 'comentario'),
            'asunto'       => Entrada::texto($entrada, 'asunto'),
            'observacion'  => Entrada::texto($entrada, 'observacion'),
            'fecha_inicio' => Entrada::texto($entrada, 'fecha_inicio'),
            'fecha_fin'    => Entrada::texto($entrada, 'fecha_fin'),
        );
        $hoy      = date('Y-m-d');
        $inicioPrevio = $s->fechaInicio();
        $limite   = $this->config['limites']['solicitud'];
        $v = new Validador();
        $v->campo('comentario', 'El mensaje', array(new Reglas\Requerido(), new Reglas\LongitudMinima(5), new Reglas\LongitudMaxima($limite)))
          ->campo('asunto', 'Asunto', array(new Reglas\Requerido(), new Reglas\LongitudMinima(5), new Reglas\LongitudMaxima(150)))
          ->campo('observacion', 'Observacion', array(new Reglas\Requerido(), new Reglas\LongitudMinima(10), new Reglas\LongitudMaxima($limite)))
          ->campo('fecha_inicio', 'La fecha inicial', array(
              new Reglas\Requerido(), new Reglas\Fecha(),
              // Si no la cambia, se respeta aunque ya haya pasado
              new Reglas\Callback(function ($v) use ($hoy, $inicioPrevio) { return $v >= $hoy || $v === $inicioPrevio; }, 'no puede ser anterior a hoy'),
          ))
          ->campo('fecha_fin', 'La fecha final', array(
              new Reglas\Requerido(), new Reglas\Fecha(),
              new Reglas\Callback(function ($v, $d) { return $d['fecha_inicio'] === '' || $v >= $d['fecha_inicio']; }, 'no puede ser anterior a la fecha inicial'),
          ))
          ->validar($datos);

        $tipo      = $this->tipos->obtener($s->tipoId());
        if ($tipo === null) {
            throw new NoEncontradoException('El tipo de la solicitud ya no existe');
        }
        $plantilla = $this->plantillas->obtener($tipo['PLANTILLA']);
        $extTipo   = trim($tipo['EXTENSIONES']) === '' ? $this->config['adjuntos']['ext_gestion'] : explode(',', $tipo['EXTENSIONES']);

        // Adjuntos iniciales: se pueden quitar los actuales y sumar nuevos, hasta el maximo por solicitud
        $iniciales = array();
        foreach ($this->seguimiento->listarAdjuntos($s->id(), false) as $a) {
            if (empty($a['COMENTARIO_ID']) && (int) $a['ES_PLANTILLA'] !== 1) {
                $iniciales[(int) $a['ID']] = $a;
            }
        }
        $retirar = array();
        foreach (Entrada::lista($entrada, 'retirar_adjuntos') as $idAdj) {
            $idAdj = (int) $idAdj;
            if (!isset($iniciales[$idAdj])) {
                throw new ValidacionException('Un adjunto a retirar no pertenece a la solicitud', array('retirar_adjuntos' => 'No valido'));
            }
            $retirar[$idAdj] = $idAdj;
        }
        $maxAdj   = (int) $this->config['adjuntos']['max_por_solicitud'];
        $quedan   = count($iniciales) - count($retirar);
        $nuevos   = $this->reglasAdjunto->normalizar(
            Entrada::lista($entrada, 'adjuntos'),
            $plantilla->requiereExcel() ? $this->config['adjuntos']['ext_gestion'] : $extTipo,
            max(0, $maxAdj - $quedan)
        );
        if ($quedan + count($nuevos) > $maxAdj) {
            throw new ValidacionException('Maximo ' . $maxAdj . ' adjuntos por solicitud', array('adjuntos' => 'Maximo ' . $maxAdj . ' archivos'));
        }
        if (!$plantilla->requiereExcel() && (int) $tipo['REQUIERE_ADJUNTO'] === 1 && $quedan + count($nuevos) === 0) {
            throw new ValidacionException('Este tipo de solicitud requiere al menos un adjunto', array('adjuntos' => 'Obligatorio'));
        }

        // Excel nuevo (opcional): reemplaza al anterior y su detalle
        $filas = null;
        $excel = null;
        $archivo = Entrada::objeto($entrada, 'archivo_excel');
        if ($archivo !== null) {
            if (!$plantilla->requiereExcel()) {
                throw new ValidacionException('Este tipo de solicitud no usa archivo Excel', array('archivo_excel' => 'No aplica'));
            }
            $lista = $this->reglasAdjunto->normalizar(array($archivo), $this->config['adjuntos']['ext_plantilla']);
            $excel = $lista[0];
            $analisis = $this->analizador->analizar($actor, $tipo, Entrada::lista($entrada, 'filas'));
            if (!$analisis['valido']) {
                throw new ValidacionException('El archivo tiene errores. Corrijalos y vuelva a cargarlo', $analisis['errores']);
            }
            $filas = $analisis['filas'];
        }

        $cambios = array();
        if ($datos['asunto'] !== $s->asunto() || $datos['observacion'] !== $s->observacion()) { $cambios[] = 'descripcion'; }
        if ($datos['fecha_inicio'] !== $s->fechaInicio() || $datos['fecha_fin'] !== $s->fechaFin()) { $cambios[] = 'fechas'; }
        if ($retirar || $nuevos) { $cambios[] = 'adjuntos (+' . count($nuevos) . ' / -' . count($retirar) . ')'; }
        if ($excel !== null) { $cambios[] = 'archivo Excel (' . count($filas) . ' registros)'; }

        $s->corregir($datos['asunto'], $datos['observacion'], $datos['fecha_inicio'], $datos['fecha_fin']);
        $estadoAnterior = $s->cambiarEstado(EstadoSolicitud::PENDIENTE);
        $repo        = $this->solicitudes;
        $seguimiento = $this->seguimiento;
        $detalle     = $this->detalle;
        $texto       = $datos['comentario'];
        $resumen     = $cambios ? 'Corrigio: ' . implode(', ', $cambios) : null;

        $this->transaccion->ejecutar(function () use ($repo, $seguimiento, $detalle, $plantilla, $s, $actor, $texto, $nuevos, $retirar, $excel, $filas, $estadoAnterior, $resumen) {
            $repo->actualizarContenido($s);
            $repo->actualizarEstado($s);
            $seguimiento->agregarComentario($s->id(), $actor->id(), $texto, false, 'CHAT');
            if ($retirar) {
                $seguimiento->retirarAdjuntos($s->id(), array_values($retirar));
            }
            foreach ($nuevos as $a) {
                $seguimiento->agregarAdjunto($s->id(), null, $a, $actor->id(), false);
            }
            if ($excel !== null) {
                $detalle->eliminar($s->id());
                $plantilla->guardar($detalle, $s->id(), $filas);
                $seguimiento->retirarPlantilla($s->id());
                $seguimiento->agregarAdjunto($s->id(), null, $excel, $actor->id(), true);
            }
            $seguimiento->registrarEvento($s->id(), $actor->id(), 'REENVIADA', array(
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo'    => $s->estado(),
                'detalle'         => $resumen,
            ));
        });

        $this->notificador->notificar('SOLICITUD_REENVIADA', array('id' => $s->id(), 'actor' => $actor->id(), 'comentario' => $texto, 'cambios' => $cambios));
        return array('id' => $s->id(), 'estado' => $s->estado());
    }
}
