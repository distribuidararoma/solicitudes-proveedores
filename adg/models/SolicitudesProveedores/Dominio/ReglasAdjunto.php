<?php
namespace SolicitudesProveedores\Dominio;

use SolicitudesProveedores\Dominio\Excepcion\ValidacionException;

/**
 * Valida los metadatos de un archivo ya subido al FTP (ServiceUploadFile.php)
 * antes de registrarlo. Evita registrar URLs externas o extensiones no permitidas.
 */
class ReglasAdjunto
{
    private $config;

    public function __construct(array $configAdjuntos)
    {
        $this->config = $configAdjuntos;
    }

    /**
     * La URL publica se arma aqui (url_archivos + nombre del archivo); no se confia en la del cliente.
     * @param array $adjuntos lista de {nombre, ruta, tamano_kb}
     * @param array $extPermitidas
     * @return array adjuntos normalizados
     */
    public function normalizar(array $adjuntos, array $extPermitidas, $max = null)
    {
        $max = $max === null ? (int) $this->config['max_por_envio'] : (int) $max;
        if (count($adjuntos) > $max) {
            throw new ValidacionException('Maximo ' . $max . ' archivos por envio', array('adjuntos' => 'Maximo ' . $max . ' archivos'));
        }
        $prefijoRuta = trim($this->config['ruta_ftp'], '/') . '/';
        $urlCarpeta  = rtrim($this->config['url_archivos'], '/') . '/';
        $maxKb       = (int) $this->config['max_mb'] * 1024;
        $salida      = array();

        foreach ($adjuntos as $i => $a) {
            $nombre = isset($a['nombre']) ? trim($a['nombre']) : '';
            // Con o sin "/" inicial: ServiceUploadFile devuelve la ruta tal como se le envio
            $ruta   = isset($a['ruta']) ? ltrim(trim($a['ruta']), '/') : '';
            $archivo = substr($ruta, strlen($prefijoRuta));
            $kb     = isset($a['tamano_kb']) ? (int) $a['tamano_kb'] : 0;
            $ext    = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            $campo  = 'adjuntos.' . $i;

            if ($nombre === '' || $ruta === '') {
                throw new ValidacionException('Adjunto incompleto', array($campo => 'Faltan datos del archivo'));
            }
            if (strpos($ruta, $prefijoRuta) !== 0 || !preg_match('/^[A-Za-z0-9._-]+$/', (string) $archivo) || strpos($ruta, '..') !== false) {
                throw new ValidacionException('Ubicacion de archivo no valida', array($campo => $nombre));
            }
            if (!in_array($ext, $extPermitidas, true)) {
                throw new ValidacionException(
                    'Tipo de archivo no permitido: .' . $ext,
                    array($campo => 'Permitidos: ' . implode(', ', $extPermitidas))
                );
            }
            if ($kb > $maxKb) {
                throw new ValidacionException('El archivo ' . $nombre . ' supera ' . $this->config['max_mb'] . ' MB');
            }
            $salida[] = array(
                'nombre'    => substr($nombre, 0, 255),
                'ruta'      => $ruta,
                'url'       => $urlCarpeta . $archivo,
                'extension' => $ext,
                'tamano_kb' => $kb,
            );
        }
        return $salida;
    }
}
