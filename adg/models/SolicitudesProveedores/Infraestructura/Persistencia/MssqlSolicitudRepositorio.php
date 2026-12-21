<?php
namespace SolicitudesProveedores\Infraestructura\Persistencia;

use SolicitudesProveedores\Dominio\EstadoSolicitud;
use SolicitudesProveedores\Dominio\Puerto\SolicitudRepositorio;
use SolicitudesProveedores\Dominio\Solicitud;

class MssqlSolicitudRepositorio implements SolicitudRepositorio
{
    private $db;

    public function __construct(ConexionMssql $db)
    {
        $this->db = $db;
    }

    public function crear(Solicitud $s)
    {
        return $this->db->insertar(
            'INSERT INTO T_MER_SOLICITUDES_PROVEEDORES
                (TIPO_ID, ASUNTO, OBSERVACION, ESTADO, CODIGO_SAP_PROVEEDOR, USUARIO_ID, ORGANIZACION_VENTA, OFICINA_VENTAS, EVENTO_ID,
                 FECHA_INICIO, FECHA_FIN)
             VALUES (:tipo, :asunto, :obs, :estado, :sap, :usuario, :org, :ofi, :evento, :f_ini, :f_fin)',
            array(
                'tipo'    => $s->tipoId(),
                'asunto'  => $s->asunto(),
                'obs'     => $s->observacion(),
                'estado'  => $s->estado(),
                'sap'     => $s->codigoSapProveedor(),
                'usuario' => $s->usuarioId(),
                'org'     => $s->organizacion() === '' ? null : $s->organizacion(),
                'ofi'     => $s->oficina() === '' ? null : $s->oficina(),
                'evento'  => $s->eventoId(),
                'f_ini'   => $s->fechaInicio() ? SqlComun::fechaSql($s->fechaInicio()) : null,
                'f_fin'   => $s->fechaFin() ? SqlComun::fechaSql($s->fechaFin()) : null,
            )
        );
    }

    public function obtener($id)
    {
        $f = $this->db->fila(
            'SELECT S.ID, S.TIPO_ID, S.ASUNTO, CAST(S.OBSERVACION AS VARCHAR(MAX)) AS OBSERVACION, S.ESTADO, S.CODIGO_SAP_PROVEEDOR, S.USUARIO_ID,
                    S.ORGANIZACION_VENTA, S.OFICINA_VENTAS, S.ASIGNADO_A, T.PROCESO_ID,
                    CONVERT(varchar(10), S.FECHA_INICIO, 120) AS FECHA_INICIO, CONVERT(varchar(10), S.FECHA_FIN, 120) AS FECHA_FIN
               FROM T_MER_SOLICITUDES_PROVEEDORES S
              INNER JOIN T_MER_TIPOS_SOLICITUD_PROV T ON T.ID = S.TIPO_ID
              WHERE S.ID = :id',
            array('id' => (int) $id)
        );
        return $f === null ? null : Solicitud::desdeFila($f);
    }

    public function obtenerVista($id)
    {
        return $this->db->fila(
            "SELECT S.ID, S.TIPO_ID, T.NOMBRE AS TIPO, T.PLANTILLA, P.PROCESO, S.ASUNTO,
                    CAST(S.OBSERVACION AS TEXT) AS OBSERVACION, S.ESTADO,
                    S.CODIGO_SAP_PROVEEDOR, TE.NOMBRES AS PROVEEDOR,
                    S.USUARIO_ID, U.NOMBRES + ' ' + U.APELLIDOS AS USUARIO, U.EMAIL AS USUARIO_EMAIL,
                    S.ORGANIZACION_VENTA, S.OFICINA_VENTAS, OV.DESCRIPCION AS OFICINA,
                    S.ASIGNADO_A, A.NOMBRES + ' ' + A.APELLIDOS AS ASIGNADO, A.EMAIL AS ASIGNADO_EMAIL,
                    S.EVENTO_ID, EV.NOMBRE AS EVENTO,
                    " . SqlComun::fecha('S.FECHA_CREACION') . " AS FECHA_CREACION,
                    " . SqlComun::fecha('S.FECHA_ASIGNACION') . " AS FECHA_ASIGNACION,
                    " . SqlComun::fecha('S.FECHA_INICIO_GESTION') . " AS FECHA_INICIO_GESTION,
                    " . SqlComun::fecha('S.FECHA_FINALIZACION') . " AS FECHA_FINALIZACION,
                    " . SqlComun::fecha('S.FECHA_INICIO') . " AS FECHA_INICIO,
                    " . SqlComun::fecha('S.FECHA_FIN') . " AS FECHA_FIN,
                    " . SqlComun::fecha('S.FECHA_INICIO_EJECUCION') . " AS FECHA_INICIO_EJECUCION,
                    " . SqlComun::fecha('S.FECHA_DEVOLUCION') . " AS FECHA_DEVOLUCION,
                    " . SqlComun::fecha('S.FECHA_RESPUESTA') . " AS FECHA_RESPUESTA,
                    S.RESPUESTA,
                    " . SqlComun::DIAS_RESTANTES . " AS DIAS_RESTANTES,
                    " . SqlComun::MIN_EJECUCION . " AS MIN_EJECUCION,
                    DATEDIFF(MINUTE, S.FECHA_CREACION, ISNULL(S.FECHA_FINALIZACION, GETDATE())) AS MINUTOS
             " . SqlComun::FROM_SOLICITUDES . "
             INNER JOIN T_CAL_PROCESOS P ON P.ID = T.PROCESO_ID
             INNER JOIN T_USUARIOS U ON U.ID = S.USUARIO_ID
             LEFT JOIN T_USUARIOS A ON A.ID = S.ASIGNADO_A
             LEFT JOIN T_EVENTOS_CONVOCATORIA EV ON EV.ID = S.EVENTO_ID
             OUTER APPLY (SELECT TOP 1 O.DESCRIPCION FROM T_OFICINAS_VENTAS O
                           WHERE O.ORGANIZACION_VENTAS = S.ORGANIZACION_VENTA AND O.OFICINA_VENTAS = S.OFICINA_VENTAS) OV
             WHERE S.ID = :id",
            array('id' => (int) $id)
        );
    }

    public function actualizarAsignacion(Solicitud $s)
    {
        $this->db->ejecutar(
            'UPDATE T_MER_SOLICITUDES_PROVEEDORES
                SET ASIGNADO_A = :asignado, FECHA_ASIGNACION = GETDATE(), FECHA_MODIFICACION = GETDATE(),
                    FECHA_INICIO_EJECUCION = ISNULL(FECHA_INICIO_EJECUCION, GETDATE())
              WHERE ID = :id',
            array('asignado' => $s->asignadoA(), 'id' => $s->id())
        );
    }

    public function actualizarEstado(Solicitud $s)
    {
        $extra = '';
        if ($s->estado() === EstadoSolicitud::EN_CURSO) {
            $extra = ', FECHA_INICIO_GESTION = ISNULL(FECHA_INICIO_GESTION, GETDATE())';
        } elseif ($s->estado() === EstadoSolicitud::FINALIZADO) {
            $extra = ', FECHA_FINALIZACION = GETDATE()';
        } elseif ($s->estado() === EstadoSolicitud::DEVUELTO) {
            // Pausa el tiempo de ejecucion hasta que el proveedor la reenvie
            $extra = ', FECHA_DEVOLUCION = GETDATE()';
        } elseif ($s->estado() === EstadoSolicitud::PENDIENTE) {
            // Reenvio del proveedor: suma lo que estuvo en pausa y el tiempo vuelve a correr
            // (en SQL Server el lado derecho usa los valores previos a la actualizacion)
            $extra = ', MINUTOS_PAUSA = MINUTOS_PAUSA + ISNULL(DATEDIFF(MINUTE, FECHA_DEVOLUCION, GETDATE()), 0), FECHA_DEVOLUCION = NULL';
        }
        $this->db->ejecutar(
            'UPDATE T_MER_SOLICITUDES_PROVEEDORES SET ESTADO = :estado, FECHA_MODIFICACION = GETDATE()' . $extra . ' WHERE ID = :id',
            array('estado' => $s->estado(), 'id' => $s->id())
        );
    }

    public function actualizarContenido(Solicitud $s)
    {
        $this->db->ejecutar(
            'UPDATE T_MER_SOLICITUDES_PROVEEDORES
                SET ASUNTO = :asunto, OBSERVACION = :obs, FECHA_INICIO = :f_ini, FECHA_FIN = :f_fin, FECHA_MODIFICACION = GETDATE()
              WHERE ID = :id',
            array(
                'asunto' => $s->asunto(),
                'obs'    => $s->observacion(),
                'f_ini'  => $s->fechaInicio() ? SqlComun::fechaSql($s->fechaInicio()) : null,
                'f_fin'  => $s->fechaFin() ? SqlComun::fechaSql($s->fechaFin()) : null,
                'id'     => $s->id(),
            )
        );
    }

    public function guardarRespuesta($id, $texto)
    {
        $this->db->ejecutar(
            'UPDATE T_MER_SOLICITUDES_PROVEEDORES SET RESPUESTA = :texto, FECHA_RESPUESTA = GETDATE() WHERE ID = :id',
            array('texto' => $texto, 'id' => (int) $id)
        );
    }

    public function buscar(array $filtros, array $alcance, $actorId)
    {
        $params = array();
        $where  = SqlComun::condiciones($filtros, $alcance, $actorId, $params, $this->db);
        $orden  = $filtros['orden'] === 'antiguas' ? 'S.FECHA_CREACION ASC' : 'S.FECHA_CREACION DESC';
        $desde  = ($filtros['pagina'] - 1) * $filtros['por_pagina'] + 1;
        $hasta  = $desde + $filtros['por_pagina'] - 1;

        $from  = SqlComun::desde($filtros, $params);
        $conNov = !empty($filtros['nov_actor']);
        $total = (int) $this->db->valor('SELECT COUNT(*) ' . $from . ' WHERE ' . $where, $params);

        // Novedad no leida: cuantas y cual fue la ultima (asignacion, cambio de estado, comentario)
        $colNov = $conNov
            ? "ISNULL(NV.N, 0) AS NOVEDADES, HN.EVENTO AS NOVEDAD_EVENTO, HN.ESTADO_NUEVO AS NOVEDAD_ESTADO,
                       ANV.NOMBRES + ' ' + ANV.APELLIDOS AS NOVEDAD_ASIGNADO,"
            : '0 AS NOVEDADES,';
        $joinNov = $conNov
            ? 'LEFT JOIN T_MER_SOLICITUDES_PROV_HISTORIAL HN ON HN.ID = NV.ULTIMO_ID
                LEFT JOIN T_USUARIOS ANV ON ANV.ID = HN.ASIGNADO_NUEVO'
            : '';

        $filas = $this->db->consultar(
            "SELECT * FROM (
                SELECT ROW_NUMBER() OVER (ORDER BY $orden) AS RN,
                       S.ID, S.TIPO_ID, T.NOMBRE AS TIPO, T.PLANTILLA, S.ASUNTO, S.ESTADO,
                       S.CODIGO_SAP_PROVEEDOR, TE.NOMBRES AS PROVEEDOR, S.ORGANIZACION_VENTA AS ORGANIZACION,
                       U.NOMBRES + ' ' + U.APELLIDOS AS USUARIO,
                       S.ASIGNADO_A, A.NOMBRES + ' ' + A.APELLIDOS AS ASIGNADO,
                       S.EVENTO_ID, EV.NOMBRE AS EVENTO,
                       " . SqlComun::fecha('S.FECHA_CREACION') . " AS FECHA_CREACION,
                       " . SqlComun::fecha('S.FECHA_FINALIZACION') . " AS FECHA_FINALIZACION,
                       " . SqlComun::fecha('S.FECHA_INICIO') . " AS FECHA_INICIO,
                       " . SqlComun::fecha('S.FECHA_FIN') . " AS FECHA_FIN,
                       " . SqlComun::DIAS_RESTANTES . " AS DIAS_RESTANTES,
                       " . SqlComun::MIN_EJECUCION . " AS MIN_EJECUCION,
                       DATEDIFF(MINUTE, S.FECHA_CREACION, ISNULL(S.FECHA_FINALIZACION, GETDATE())) AS MINUTOS,
                       $colNov
                       (SELECT " . SqlComun::fecha('MAX(H.FECHA_CREACION)') . " FROM T_MER_SOLICITUDES_PROV_HISTORIAL H
                         WHERE H.SOLICITUD_ID = S.ID) AS ULTIMA_ACTIVIDAD
                $from
                INNER JOIN T_USUARIOS U ON U.ID = S.USUARIO_ID
                LEFT JOIN T_USUARIOS A ON A.ID = S.ASIGNADO_A
                LEFT JOIN T_EVENTOS_CONVOCATORIA EV ON EV.ID = S.EVENTO_ID
                $joinNov
                WHERE $where
             ) X WHERE X.RN BETWEEN :rn_desde AND :rn_hasta ORDER BY X.RN",
            array_merge($params, array('rn_desde' => (int) $desde, 'rn_hasta' => (int) $hasta))
        );
        return array('filas' => $filas, 'total' => $total);
    }

    public function contarPorEstado(array $filtros, array $alcance, $actorId)
    {
        $conteos = array();
        foreach (EstadoSolicitud::todos() as $e) {
            $conteos[$e] = 0;
        }

        $conNov = !empty($filtros['nov_actor']);
        $conteos['NOVEDADES'] = 0;

        $params = array();
        $where  = SqlComun::condiciones($filtros, $alcance, $actorId, $params, $this->db);
        $from   = SqlComun::desde($filtros, $params);
        $sql    = 'SELECT S.ESTADO, COUNT(*) AS N' . ($conNov ? ', SUM(CASE WHEN NV.N > 0 THEN 1 ELSE 0 END) AS NOV' : '')
                . ' ' . $from . ' WHERE ' . $where . ' GROUP BY S.ESTADO';
        foreach ($this->db->consultar($sql, $params) as $f) {
            $conteos[$f['ESTADO']] = (int) $f['N'];
            $nov = $conNov ? (int) $f['NOV'] : 0;
            $conteos['NOVEDADES_' . $f['ESTADO']] = $nov;
            $conteos['NOVEDADES'] += $nov;
        }

        // Contadores de bandeja (independientes del filtro de asignacion)
        $filtros['asignacion'] = 'todas';
        $params = array('yo' => (int) $actorId);
        $where  = SqlComun::condiciones($filtros, $alcance, $actorId, $params, $this->db);
        $from   = SqlComun::desde($filtros, $params);
        $f = $this->db->fila(
            "SELECT SUM(CASE WHEN S.ASIGNADO_A IS NULL AND S.ESTADO <> 'FINALIZADO' THEN 1 ELSE 0 END) AS SIN_ASIGNAR,
                    SUM(CASE WHEN S.ASIGNADO_A = :yo AND S.ESTADO <> 'FINALIZADO' THEN 1 ELSE 0 END) AS MIAS
             " . $from . ' WHERE ' . $where,
            $params
        );
        $conteos['SIN_ASIGNAR'] = $f ? (int) $f['SIN_ASIGNAR'] : 0;
        $conteos['MIAS']        = $f ? (int) $f['MIAS'] : 0;
        return $conteos;
    }
}
