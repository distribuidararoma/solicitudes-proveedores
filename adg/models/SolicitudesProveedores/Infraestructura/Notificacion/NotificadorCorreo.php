<?php
namespace SolicitudesProveedores\Infraestructura\Notificacion;

use SolicitudesProveedores\Dominio\EstadoSolicitud;
use SolicitudesProveedores\Dominio\Puerto\CatalogoRepositorio;
use SolicitudesProveedores\Dominio\Puerto\Notificador;
use SolicitudesProveedores\Dominio\Puerto\SeguimientoRepositorio;
use SolicitudesProveedores\Dominio\Puerto\SolicitudRepositorio;

/**
 * Envia correos con la funcion Enviar_email_notificacion() de adg/resources/PhPMailer/Email.php (PHPMailer).
 *
 *  SOLICITUD_CREADA      -> mercadeo (gerentes de la organizacion) y, opcionalmente, confirmacion al proveedor
 *  SOLICITUD_COMENTARIO  -> proveedor, cuando responde mercadeo (no las notas internas)
 *  SOLICITUD_ESTADO      -> proveedor, cuando mercadeo cambia el estado o la devuelve (con el motivo)
 *  SOLICITUD_REENVIADA   -> quien atiende la solicitud (o los gerentes), cuando el proveedor corrige y reenvia
 *
 * Un fallo de correo NUNCA interrumpe la operacion: se registra en el log de PHP y se continua.
 */
class NotificadorCorreo implements Notificador
{
    private $solicitudes;
    private $catalogo;
    private $config;
    private $remitente;
    private $seguimiento;

    /** @var callable function ($titulo, $html, $remitente, $destinatarios "a;b", array $adjuntos ruta => nombre) : string JSON o '' */
    private $emisor;

    public function __construct(SolicitudRepositorio $solicitudes, CatalogoRepositorio $catalogo, array $config, $emisor = null, SeguimientoRepositorio $seguimiento = null)
    {
        $this->seguimiento = $seguimiento;
        $this->solicitudes = $solicitudes;
        $this->catalogo    = $catalogo;
        $this->config      = $config;
        $this->remitente   = $config['correo']['remitente'];
        $this->emisor      = $emisor !== null ? $emisor : array($this, 'emitirConPhpMailer');
    }

    public function notificar($evento, array $datos)
    {
        $cfg = $this->config['correo'];
        if (empty($cfg['activo'])) {
            return;
        }
        try {
            $s = $this->solicitudes->obtenerVista((int) $datos['id']);
            if ($s === null) {
                $this->log('ERROR ' . $evento . ' #' . $datos['id'] . ': no se encontro la solicitud');
                return;
            }
            switch ($evento) {
                case 'SOLICITUD_CREADA':
                    $this->alCrearse($s);
                    break;
                case 'SOLICITUD_COMENTARIO':
                    $this->alResponder($s, $datos, 'Mercadeo respondio su solicitud #' . $s['ID'], 'Mercadeo respondio su solicitud', null);
                    break;
                case 'SOLICITUD_REENVIADA':
                    $this->alReenviar($s, $datos);
                    break;
                case 'SOLICITUD_ESTADO':
                    $this->alCambiarEstado($s, $datos);
                    break;
            }
        } catch (\Exception $e) {
            $this->log('ERROR ' . $evento . ' #' . $datos['id'] . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        } catch (\Throwable $e) {
            $this->log('ERROR ' . $evento . ' #' . $datos['id'] . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        }
    }

    /** Bitacora: archivo configurado + error_log de PHP. Nunca lanza excepciones. */
    private function log($linea)
    {
        $linea = '[SolicitudesProveedores] ' . $linea;
        error_log($linea);
        $archivo = isset($this->config['correo']['archivo_log']) ? $this->config['correo']['archivo_log'] : '';
        if ($archivo !== '') {
            @file_put_contents($archivo, date('Y-m-d H:i:s') . ' ' . $linea . "\n", FILE_APPEND);
        }
    }

    // ------------------------------------------------------------------ eventos

    private function alCrearse(array $s)
    {
        $cfg = $this->config['correo'];
        $detalle = array(
            'Solicitud'   => '#' . $s['ID'] . ' - ' . $s['ASUNTO'],
            'Tipo'        => $s['TIPO'],
            'Proveedor'   => $s['PROVEEDOR'] . ' (' . $s['CODIGO_SAP_PROVEEDOR'] . ')',
            'Creada por'  => $s['USUARIO'],
        );
        $detalle = array_merge($detalle, $this->fechas($s));
        if (!empty($s['EVENTO'])) {
            $detalle['Evento comercial'] = $s['EVENTO'];
        }

        $gestores = $this->emailsGestores($cfg['roles_nuevas'], (string) $s['ORGANIZACION_VENTA']);
        $archivos = $this->archivosSolicitud($s['ID']);
        $this->enviarConArchivos(
            $archivos,
            'Nueva solicitud de proveedor #' . $s['ID'] . ' - ' . $s['ASUNTO'],
            $this->plantilla($s, 'Nueva solicitud de proveedor', 'Un proveedor registro una nueva solicitud.', $detalle, $s['OBSERVACION'], 'Revisar solicitud', $archivos),
            $gestores
        );

        if (!empty($cfg['confirmar_al_proveedor'])) {
            $this->enviar(
                'Recibimos su solicitud #' . $s['ID'],
                $this->plantilla($s, 'Recibimos su solicitud', 'Su solicitud fue registrada y sera atendida por el equipo de mercadeo. Le avisaremos por este medio cuando haya una respuesta.', $detalle, null, 'Ver mi solicitud'),
                array($s['USUARIO_EMAIL'])
            );
        }
    }

    private function alResponder(array $s, array $datos, $asunto, $titulo, $extra, $boton = 'Ver respuesta')
    {
        if ($this->esDelProveedor($datos)) {
            return;
        }
        $detalle = array(
            'Solicitud' => '#' . $s['ID'] . ' - ' . $s['ASUNTO'],
            'Tipo'      => $s['TIPO'],
            'Estado'    => EstadoSolicitud::etiqueta($s['ESTADO']),
        );
        if ($extra !== null) {
            $detalle = array_merge($detalle, $extra);
        }
        $texto = isset($datos['comentario']) ? trim($datos['comentario']) : '';
        if (!empty($datos['adjuntos'])) {
            $texto .= ($texto !== '' ? "\n\n" : '') . '(' . (int) $datos['adjuntos'] . ' archivo(s) adjunto(s): ingrese al modulo para verlos)';
        }
        $this->enviar($asunto, $this->plantilla($s, $titulo, null, $detalle, $texto, $boton), array($s['USUARIO_EMAIL']));
    }

    private function alCambiarEstado(array $s, array $datos)
    {
        $nuevo    = isset($datos['estado']) ? $datos['estado'] : $s['ESTADO'];
        $anterior = isset($datos['anterior']) ? $datos['anterior'] : '';
        if ($nuevo === EstadoSolicitud::DEVUELTO) {
            $this->alResponder(
                $s, $datos,
                'Su solicitud #' . $s['ID'] . ' fue devuelta: requiere correcciones',
                'Mercadeo devolvio su solicitud',
                array('Cambio de estado' => EstadoSolicitud::etiqueta($anterior) . ' -> ' . EstadoSolicitud::etiqueta($nuevo)),
                'Corregir y reenviar'
            );
            return;
        }
        $this->alResponder(
            $s, $datos,
            'Su solicitud #' . $s['ID'] . ' ahora esta: ' . EstadoSolicitud::etiqueta($nuevo),
            'Actualizacion de su solicitud',
            array('Cambio de estado' => EstadoSolicitud::etiqueta($anterior) . ' -> ' . EstadoSolicitud::etiqueta($nuevo))
        );
    }

    /** El proveedor corrigio una solicitud devuelta y la reenvio: avisa a quien la atiende (o a los gerentes). */
    private function alReenviar(array $s, array $datos)
    {
        $cfg = $this->config['correo'];
        $detalle = array_merge(array(
            'Solicitud' => '#' . $s['ID'] . ' - ' . $s['ASUNTO'],
            'Tipo'      => $s['TIPO'],
            'Proveedor' => $s['PROVEEDOR'] . ' (' . $s['CODIGO_SAP_PROVEEDOR'] . ')',
        ), $this->fechas($s));
        if (!empty($datos['cambios'])) {
            $detalle['Correcciones'] = implode(', ', $datos['cambios']);
        }
        $destino = !empty($s['ASIGNADO_EMAIL'])
            ? array($s['ASIGNADO_EMAIL'])
            : $this->emailsGestores($cfg['roles_nuevas'], (string) $s['ORGANIZACION_VENTA']);
        $archivos = $this->archivosSolicitud($s['ID']);
        $this->enviarConArchivos(
            $archivos,
            'Solicitud #' . $s['ID'] . ' corregida y reenviada por el proveedor',
            $this->plantilla($s, 'Solicitud reenviada', 'El proveedor corrigio la solicitud devuelta y la envio nuevamente.', $detalle, isset($datos['comentario']) ? $datos['comentario'] : '', 'Revisar solicitud', $archivos),
            $destino
        );
    }

    private function fechas(array $s)
    {
        $f = array();
        if (!empty($s['FECHA_INICIO'])) { $f['Fecha inicial'] = substr($s['FECHA_INICIO'], 0, 10); }
        if (!empty($s['FECHA_FIN']))    { $f['Fecha final']   = substr($s['FECHA_FIN'], 0, 10); }
        return $f;
    }

    /** El actor es el propio proveedor (o un usuario sin rol de mercadeo): no se le escribe al proveedor. */
    private function esDelProveedor(array $datos)
    {
        return !empty($datos['actor_es_proveedor']);
    }

    // ------------------------------------------------------------------ destinatarios

    private function emailsGestores(array $roles, $organizacion)
    {
        $filas = $this->catalogo->listarGestores($roles, trim($organizacion));
        $lista = array();
        foreach ($filas as $f) {
            $lista[] = $f['EMAIL'];
        }
        return $lista;
    }

    // ------------------------------------------------------------------ envio

    /** Archivos iniciales de la solicitud (Excel de descuentos / bonificados y adjuntos del proveedor). */
    private function archivosSolicitud($solicitudId)
    {
        $lista = array();
        if ($this->seguimiento === null) {
            return $lista;
        }
        foreach ($this->seguimiento->listarAdjuntos((int) $solicitudId, false) as $a) {
            if (empty($a['COMENTARIO_ID'])) {
                $lista[] = $a;
            }
        }
        return $lista;
    }

    /**
     * Descarga los archivos a temporales para adjuntarlos al correo y los borra al terminar.
     * Si uno no se puede descargar o se pasa del tope, el correo sale igual: su enlace va en el cuerpo.
     */
    private function enviarConArchivos(array $archivos, $asunto, $html, array $destinatarios)
    {
        $maximo = (int) (isset($this->config['correo']['max_mb_adjuntos']) ? $this->config['correo']['max_mb_adjuntos'] : 0) * 1048576;
        $temporales = array();
        $total = 0;
        foreach ($archivos as $a) {
            if ($maximo <= 0) {
                break;
            }
            // Lee como mucho lo que falta para el tope (+1 byte para saber si se pasa)
            $contenido = @file_get_contents($a['URL'], false, stream_context_create(array('http' => array('timeout' => 15))), 0, $maximo - $total + 1);
            if ($contenido === false) {
                $this->log('AVISO "' . $asunto . '": no se pudo descargar para adjuntar ' . $a['URL']);
                continue;
            }
            if ($total + strlen($contenido) > $maximo) {
                $this->log('AVISO "' . $asunto . '": ' . $a['NOMBRE_ORIGINAL'] . ' supera el tope de adjuntos, va solo el enlace');
                continue;
            }
            $ruta = tempnam(sys_get_temp_dir(), 'sp_');
            if ($ruta === false || file_put_contents($ruta, $contenido) === false) {
                $this->log('AVISO "' . $asunto . '": no se pudo crear el temporal de ' . $a['NOMBRE_ORIGINAL']);
                continue;
            }
            $total += strlen($contenido);
            $temporales[$ruta] = $a['NOMBRE_ORIGINAL'];
        }
        // Sin "finally": el servidor puede ser anterior a PHP 5.5. enviar() no lanza por fallos de correo.
        $this->enviar($asunto, $html, $destinatarios, $temporales);
        foreach (array_keys($temporales) as $ruta) {
            @unlink($ruta);
        }
    }

    private function enviar($asunto, $html, array $destinatarios, array $adjuntos = array())
    {
        $validos = array();
        foreach ($destinatarios as $d) {
            $d = trim((string) $d);
            if ($d !== '' && filter_var($d, FILTER_VALIDATE_EMAIL) && !in_array(strtolower($d), $validos, true)) {
                $validos[] = strtolower($d);
            }
        }
        if (empty($validos)) {
            $this->log('ERROR "' . $asunto . '": sin destinatarios validos (recibidos: ' . json_encode($destinatarios) . ')');
            return;
        }
        $respuesta = call_user_func($this->emisor, $asunto, $html, $this->remitente, implode(';', $validos), $adjuntos);
        $json = json_decode((string) $respuesta, true);
        if (!is_array($json) || !isset($json['Tipo']) || $json['Tipo'] !== 'success') {
            $this->log('ERROR "' . $asunto . '" para ' . implode(';', $validos) . ': '
                . (is_array($json) && isset($json['Msj']) ? $json['Msj'] : 'respuesta inesperada de Email.php: [' . trim(strip_tags((string) $respuesta)) . ']'));
        } else {
            $this->log('OK "' . $asunto . '" enviado a ' . implode(';', $validos));
        }
    }

    /** Usa Enviar_email_notificacion() y captura su "echo" para no ensuciar la respuesta JSON del modulo. */
    public function emitirConPhpMailer($titulo, $html, $remitente, $destinatarios, array $adjuntos = array())
    {
        $archivo = $this->config['correo']['ruta_email'];
        if (!function_exists('Enviar_email_notificacion')) {
            if (!is_file($archivo)) {
                return json_encode(array('Tipo' => 'error', 'Msj' => 'No existe ' . $archivo));
            }
            // Email.php hace require 'PHPMailer/PHPMailerAutoload.php' (ruta relativa): se cubren
            // las carpetas resources/ y resources/PHPMailer/ para que lo encuentre donde este
            $carpeta = dirname($archivo);
            $rutas   = array($carpeta, dirname($carpeta), dirname($carpeta) . '/PHPMailer');
            set_include_path(implode(PATH_SEPARATOR, $rutas) . PATH_SEPARATOR . get_include_path());
            require_once $archivo;
        }
        ob_start();
        try {
            // El 5o parametro requiere que Email.php lo reciba (ver README); si no, PHP lo ignora
            \Enviar_email_notificacion($titulo, $html, $remitente, $destinatarios, $adjuntos);
        } catch (\Exception $e) {
            ob_end_clean();
            return json_encode(array('Tipo' => 'error', 'Msj' => $e->getMessage()));
        } catch (\Throwable $e) {
            ob_end_clean();
            return json_encode(array('Tipo' => 'error', 'Msj' => get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'));
        }
        return ob_get_clean();
    }

    // ------------------------------------------------------------------ HTML

    private function plantilla(array $s, $titulo, $intro, array $detalle, $texto, $textoBoton, array $archivos = array())
    {
        $cfg   = $this->config['correo'];
        $e     = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $logos = $cfg['logos'];
        $logo  = isset($logos[trim((string) $s['ORGANIZACION_VENTA'])]) ? $logos[trim((string) $s['ORGANIZACION_VENTA'])] : '';

        $h  = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222;max-width:640px;margin:0 auto;border:1px solid #e3e3e3;border-radius:6px;overflow:hidden">';
        $h .= '<div style="padding:16px 20px;border-bottom:3px solid #1a5fb4;background:#fff">';
        if ($logo !== '') {
            $h .= '<img src="' . $e($logo) . '" alt="Logo" style="max-height:60px;max-width:240px;display:block">';
        }
        $h .= '</div><div style="padding:20px">';
        $h .= '<h2 style="margin:0 0 12px;font-size:18px;color:#1a5fb4">' . $e($titulo) . '</h2>';
        if ($intro) {
            $h .= '<p style="margin:0 0 14px">' . $e($intro) . '</p>';
        }
        $h .= '<table style="border-collapse:collapse;width:100%;margin-bottom:14px">';
        foreach ($detalle as $k => $v) {
            $h .= '<tr><td style="padding:6px 10px;background:#f4f6f8;border:1px solid #e3e3e3;width:32%"><b>' . $e($k) . '</b></td>'
                . '<td style="padding:6px 10px;border:1px solid #e3e3e3">' . $e($v) . '</td></tr>';
        }
        $h .= '</table>';
        if ($texto !== null && trim($texto) !== '') {
            $h .= '<div style="padding:10px 14px;background:#f9f9f9;border-left:4px solid #1a5fb4;margin-bottom:16px">'
                . nl2br($e(trim($texto))) . '</div>';
        }
        if (!empty($archivos)) {
            $h .= '<p style="margin:0 0 6px"><b>Archivos de la solicitud</b></p><ul style="margin:0 0 16px;padding-left:20px">';
            foreach ($archivos as $a) {
                $h .= '<li style="margin-bottom:4px"><a href="' . $e($a['URL']) . '">' . $e($a['NOMBRE_ORIGINAL']) . '</a></li>';
            }
            $h .= '</ul>';
        }
        if (!empty($cfg['url_modulo'])) {
            $sep = strpos($cfg['url_modulo'], '?') === false ? '?' : '&';
            $h .= '<p><a href="' . $e($cfg['url_modulo'] . $sep . 'id=' . (int) $s['ID']) . '" style="display:inline-block;padding:10px 18px;background:#1a5fb4;color:#fff;text-decoration:none;border-radius:4px">'
                . $e($textoBoton) . '</a></p>';
        }
        $h .= '<p style="color:#888;font-size:12px;margin-top:20px">Mensaje automatico, por favor no responda a este correo.</p>';
        $h .= '</div></div>';
        return $h;
    }
}
