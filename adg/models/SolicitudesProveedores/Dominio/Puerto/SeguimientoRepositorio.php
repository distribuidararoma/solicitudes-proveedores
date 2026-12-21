<?php
namespace SolicitudesProveedores\Dominio\Puerto;

/** Comentarios, adjuntos e historial de una solicitud. */
interface SeguimientoRepositorio
{
    /**
     * @param string $tipo CHAT (conversacion), DEVOLUCION (mercadeo devuelve al proveedor) o RESPUESTA (cierre)
     * @return int id
     */
    public function agregarComentario($solicitudId, $usuarioId, $texto, $interno, $tipo = 'CHAT');

    public function listarComentarios($solicitudId, $incluirInternos);

    /** @return int id */
    public function agregarAdjunto($solicitudId, $comentarioId, array $adjunto, $usuarioId, $esPlantilla);

    /** Retira adjuntos iniciales (no del chat ni la plantilla) de la solicitud. */
    public function retirarAdjuntos($solicitudId, array $ids);

    /** Retira el Excel inicial de la solicitud (se reemplaza por uno nuevo). */
    public function retirarPlantilla($solicitudId);

    public function listarAdjuntos($solicitudId, $incluirInternos);

    /**
     * @param array $datos estado_anterior, estado_nuevo, asignado_anterior, asignado_nuevo, detalle
     */
    public function registrarEvento($solicitudId, $usuarioId, $evento, array $datos = array());

    public function listarHistorial($solicitudId, $incluirInternos);

    /** @return string|null fecha (AAAA-MM-DD HH:MM:SS) en que el usuario abrio por ultima vez la solicitud */
    public function ultimaLectura($solicitudId, $usuarioId);

    /** Registra que el usuario acaba de abrir la solicitud (para el indicador de novedades). */
    public function marcarLectura($solicitudId, $usuarioId);
}
