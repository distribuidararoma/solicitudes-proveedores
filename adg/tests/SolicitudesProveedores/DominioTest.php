<?php
// Ejecutar desde consola:  php adg/tests/SolicitudesProveedores/DominioTest.php
// Pruebas de dominio/aplicacion con dobles en memoria (sin SQL Server)
error_reporting(E_ALL);
$GLOBALS['SQL'] = array();
function mssql_query($sql, $link = null) { $GLOBALS['SQL'][] = $sql; return true; }
function mssql_get_last_message() { return ''; }

require dirname(__FILE__) . '/../../models/SolicitudesProveedores/bootstrap.php';
use SolicitudesProveedores\Dominio as D;
use SolicitudesProveedores\Infraestructura\Persistencia\ConexionMssql;

$fallos = 0;
function ok($cond, $msg) { global $fallos; echo ($cond ? "  OK   " : "  FAIL ") . $msg . "\n"; if (!$cond) $fallos++; }
function lanza($fn, $clase) { try { $fn(); return false; } catch (Exception $e) { return $e instanceof $clase; } }

$config = require dirname(__FILE__) . '/../../models/SolicitudesProveedores/config.php';
$roles = $config['roles'];
$prov  = new D\Actor(array('id' => 50, 'rol_id' => 9, 'codigo_sap' => 777, 'organizacion' => '2000'), $roles);
$prov2 = new D\Actor(array('id' => 51, 'rol_id' => 9, 'codigo_sap' => 888, 'organizacion' => '2000'), $roles);
$ger   = new D\Actor(array('id' => 10, 'rol_id' => 118, 'organizacion' => '2000'), $roles);
$aux   = new D\Actor(array('id' => 11, 'rol_id' => 6, 'organizacion' => '2000'), $roles);
$aux2  = new D\Actor(array('id' => 12, 'rol_id' => 6, 'organizacion' => '2000'), $roles);
$auxO  = new D\Actor(array('id' => 13, 'rol_id' => 6, 'organizacion' => '1000'), $roles);
$adm   = new D\Actor(array('id' => 1, 'rol_id' => 1), $roles);

echo "== Escapado SQL\n";
$db = new ConexionMssql(null, 'UTF-8');
ok($db->escapar("O'Brien") === "'O''Brien'", 'comillas simples duplicadas');
ok($db->escapar(null) === 'NULL', 'null -> NULL');
ok($db->escapar(5) === '5' && $db->escapar(true) === '1', 'int y bool');
ok($db->escapar(array('A', 1)) === "'A', 1", 'arreglo -> lista IN');
ok($db->like('50%_[x]') === '%50[%][_][[]x]%', 'comodines LIKE escapados');
$GLOBALS['SQL'] = array();
$db->ejecutar('SELECT * FROM X WHERE A = :a AND B IN (:b) AND C = :a', array('a' => "x'; DROP TABLE T--", 'b' => array(1, 2)));
ok(end($GLOBALS['SQL']) === "SELECT * FROM X WHERE A = 'x''; DROP TABLE T--' AND B IN (1, 2) AND C = 'x''; DROP TABLE T--'", 'parametros con nombre: ' . end($GLOBALS['SQL']));
ok(lanza(function () use ($db) { $db->ejecutar('SELECT :falta', array('otro' => 1)); }, 'RuntimeException'), 'parametro faltante lanza error');
$latin = new ConexionMssql(null, 'ISO-8859-1');
ok($latin->escapar('Año') === "'" . mb_convert_encoding('Año', 'Windows-1252', 'UTF-8') . "'", 'convierte UTF-8 -> charset BD');

echo "== Maquina de estados\n";
ok(D\EstadoSolicitud::siguientes('PENDIENTE') === array('EN_CURSO', 'DEVUELTO'), 'PENDIENTE -> EN_CURSO o DEVUELTO');
ok(D\EstadoSolicitud::siguientes('EN_CURSO') === array('FINALIZADO', 'DEVUELTO'), 'EN_CURSO -> FINALIZADO o DEVUELTO');
ok(D\EstadoSolicitud::siguientes('DEVUELTO') === array('PENDIENTE'), 'DEVUELTO solo vuelve a PENDIENTE (reenvio)');
ok(in_array('DEVUELTO', D\EstadoSolicitud::abiertos(), true), 'DEVUELTO sigue abierta');
ok(lanza(function () { D\EstadoSolicitud::asegurarTransicion('PENDIENTE', 'FINALIZADO'); }, 'SolicitudesProveedores\Dominio\Excepcion\ValidacionException'), 'no salta de PENDIENTE a FINALIZADO');
ok(lanza(function () { D\EstadoSolicitud::asegurarTransicion('FINALIZADO', 'EN_CURSO'); }, 'SolicitudesProveedores\Dominio\Excepcion\ValidacionException'), 'no reabre');

echo "== Politica de acceso\n";
$pol = new D\PoliticaAcceso($config);
$fila = array('ID' => 1, 'TIPO_ID' => 1, 'ASUNTO' => 'x', 'ESTADO' => 'PENDIENTE', 'CODIGO_SAP_PROVEEDOR' => 777, 'USUARIO_ID' => 50,
              'ORGANIZACION_VENTA' => '2000', 'OFICINA_VENTAS' => '', 'ASIGNADO_A' => null, 'PROCESO_ID' => 3);
$s = D\Solicitud::desdeFila($fila);
ok($pol->puedeVer($prov, $s) && !$pol->puedeVer($prov2, $s), 'proveedor solo ve su laboratorio');
ok($pol->puedeVer($aux, $s) && !$pol->puedeVer($auxO, $s), 'gestor filtra por organizacion');
ok($pol->puedeVer($adm, $s), 'administrador ve todo');
ok($pol->puedeAsignar($aux, $s, 11), 'auxiliar se puede tomar una sin asignar');
ok(!$pol->puedeAsignar($aux, $s, 12), 'auxiliar NO asigna a otro');
ok($pol->puedeAsignar($ger, $s, 12), 'gerente asigna a cualquiera');
ok(!$pol->puedeAsignar($prov, $s, 50), 'proveedor no asigna');
$s->asignar(12);
ok(!$pol->puedeAsignar($aux, $s, 11), 'auxiliar NO toma una ya asignada a otro');
ok(!$pol->puedeCambiarEstado($aux, $s) && $pol->puedeCambiarEstado($aux2, $s), 'solo el asignado (auxiliar) cambia estado');
ok($pol->puedeCambiarEstado($ger, $s), 'gerente cambia estado de cualquiera');
ok($pol->puedeComentar($prov, $s) && !$pol->puedeComentar($prov2, $s), 'comentarios del proveedor');
$p = $pol->permisos($aux2, $s);
ok($p['cambiar_estado'] && $p['estados_destino'] === array('EN_CURSO', 'DEVUELTO') && !$p['asignar_a_otros'] && !$p['tomar'], 'permisos UI auxiliar asignado');
ok(D\Alcance::para($prov, $config) === array('codigo_sap_proveedor' => 777, 'organizacion' => '2000'), 'alcance proveedor (laboratorio + organizacion)');
ok(D\Alcance::para($ger, $config) === array('organizacion' => '2000'), 'alcance gestor');

echo "== Independencia entre organizaciones\n";
$provO = new D\Actor(array('id' => 60, 'rol_id' => 9, 'codigo_sap' => 777, 'organizacion' => '1000'), $roles);   // mismo laboratorio, otra organizacion
$provSin = new D\Actor(array('id' => 61, 'rol_id' => 9, 'codigo_sap' => 777, 'organizacion' => ''), $roles);
$gerSin  = new D\Actor(array('id' => 14, 'rol_id' => 118, 'organizacion' => ''), $roles);
$ger1    = new D\Actor(array('id' => 15, 'rol_id' => 118, 'organizacion' => '1000'), $roles);
ok(!$pol->puedeVer($provO, $s), 'proveedor de la otra organizacion NO ve la solicitud aunque tenga el mismo CODIGO_SAP');
ok(!$pol->puedeVer($provSin, $s), 'proveedor sin organizacion no ve nada');
ok(!$pol->puedeCrearSolicitud($provSin) && $pol->puedeCrearSolicitud($prov), 'proveedor sin organizacion no puede crear');
ok($pol->puedeVer($ger, $s) && !$pol->puedeVer($ger1, $s), 'gerente 2000 ve la 2000; gerente 1000 no');
ok(!$pol->puedeVer($gerSin, $s), 'gestor sin organizacion no ve nada (antes veia todo)');
ok(D\Alcance::para($gerSin, $config) === array('organizacion' => '-'), 'alcance de gestor sin organizacion: ninguna');
ok(D\Alcance::para($ger1, $config) === array('organizacion' => '1000'), 'alcance gerente 1000');
ok(D\Alcance::para($adm, $config) === array(), 'administrador ve las dos organizaciones');
$cfgAdm = $config; $cfgAdm['administrador_ve_todas_las_organizaciones'] = false;
$admO = new D\Actor(array('id' => 2, 'rol_id' => 1, 'organizacion' => '1000'), $roles);
ok(D\Alcance::para($admO, $cfgAdm) === array('organizacion' => '1000') && !(new D\PoliticaAcceso($cfgAdm))->puedeVer($admO, $s), 'administrador limitado por config');

echo "== Devolucion y reenvio\n";
$d = D\Solicitud::desdeFila(array_merge($fila, array('ID' => 2, 'ESTADO' => 'EN_CURSO', 'ASIGNADO_A' => 11)));
$d->cambiarEstado('DEVUELTO');
ok($d->estaDevuelta(), 'EN_CURSO -> DEVUELTO');
ok(!$pol->puedeCambiarEstado($aux, $d) && !$pol->puedeCambiarEstado($ger, $d), 'mercadeo no cambia el estado mientras esta devuelta');
$pd = $pol->permisos($prov, $d);
ok($pd['reenviar'] && $pd['comentar'], 'proveedor puede reenviar y conversar');
ok(!$pol->puedeReenviar($provO, $d) && !$pol->puedeReenviar($aux, $d), 'solo el proveedor dueno la reenvia');
ok(!$pol->puedeReenviar($prov, $s), 'no se reenvia lo que no esta devuelto');
$d->cambiarEstado('PENDIENTE');
ok($d->estado() === 'PENDIENTE' && $d->asignadoA() === 11, 'reenvio: vuelve a PENDIENTE y conserva responsable');
ok(lanza(function () use ($d) { $d->cambiarEstado('FINALIZADO'); }, 'SolicitudesProveedores\Dominio\Excepcion\ValidacionException'), 'no se finaliza directo desde PENDIENTE');
$fin = D\Solicitud::desdeFila(array_merge($fila, array('ESTADO' => 'FINALIZADO')));
ok(!$pol->puedeReenviar($prov, $fin), 'finalizada no se reenvia');

echo "== Plantillas Excel\n";
class CatalogoFalso implements D\Puerto\CatalogoRepositorio {
    public $mat = array(
        '000000000000100245' => array('CODIGO_MATERIAL' => '000000000000100245', 'DESCRIPCION' => 'ACETAMINOFEN 500MG', 'ANULADA' => 0, 'BLOQUEO_VENTA' => 0),
        'ABC1' => array('CODIGO_MATERIAL' => 'ABC1', 'DESCRIPCION' => 'GEL 30G', 'ANULADA' => 0, 'BLOQUEO_VENTA' => 0),
        'ANU' => array('CODIGO_MATERIAL' => 'ANU', 'DESCRIPCION' => 'ANULADO', 'ANULADA' => 1, 'BLOQUEO_VENTA' => 0),
    );
    public function buscarMateriales(array $codigos, $lab = null) {
        $r = array();
        foreach ($codigos as $c) {
            $p = ctype_digit($c) ? str_pad($c, 18, '0', STR_PAD_LEFT) : $c;
            if (isset($this->mat[$c])) $r[$c] = $this->mat[$c]; elseif (isset($this->mat[$p])) $r[$c] = $this->mat[$p];
        }
        return $r;
    }
    public function buscarOficinas($org, array $c) { $m = array('1001' => 'BOGOTA', '0101' => 'MEDELLIN'); $r = array(); foreach ($c as $x) { if (isset($m[$x]) && $org === '2000') $r[$x] = $m[$x]; } return $r; }
    public function listarProcesos() { return array(); }
    public function obtenerProceso($id) { return null; }
    public function listarProveedoresConSolicitudes(array $a) { return array(); }
    public function nombreProveedor($c) { return ''; }
    public function listarGestores(array $r, $o = '') { return array(); }
    public function obtenerUsuario($id) { return null; }
    public function procesoDeRol($r) { return 0; }
    public function listarEventosActivos($o) { return array(); }
    public function obtenerEventoActivo($id, $o) { return null; }
}
$cat = new CatalogoFalso();
$reg = D\Plantilla\RegistroPlantillas::predeterminado();
$r = $reg->obtener('DESCUENTOS')->analizar(array(
    array('oficina_ventas' => '1001', 'fila' => 2, 'codigo_material' => ' 100245 ', 'descuento' => '10%'),
    array('oficina_ventas' => '1001', 'fila' => 3, 'codigo_material' => 'abc1', 'descuento' => '12,5'),
    array('oficina_ventas' => '1001', 'fila' => 4, 'codigo_material' => '100245', 'descuento' => 5),
    array('oficina_ventas' => '1001', 'fila' => 5, 'codigo_material' => 'NOEXISTE', 'descuento' => 150),
    array('oficina_ventas' => '1001', 'fila' => 6, 'codigo_material' => 'ANU', 'descuento' => 0.5),
    array('oficina_ventas' => '', 'fila' => 7, 'codigo_material' => '', 'descuento' => ''),
), $cat, null, 3000, '2000');
ok(count($r['filas']) === 5, 'ignora filas vacias');
ok($r['filas'][0]['codigo_material'] === '000000000000100245' && $r['filas'][0]['descuento'] == 10 && $r['filas'][0]['descripcion'] === 'ACETAMINOFEN 500MG', 'resuelve ceros a la izquierda, "10%" y descripcion');
ok($r['filas'][1]['descuento'] == 12.5 && $r['filas'][1]['codigo_material'] === 'ABC1', 'coma decimal y mayusculas');
$porFila = array(); foreach ($r['errores'] as $e) { $porFila[$e['fila']][] = $e['mensaje']; }
ok(isset($porFila[4]) && strpos($porFila[4][0], 'repetido') !== false, 'detecta material repetido');
ok(isset($porFila[5]) && count($porFila[5]) === 2, 'material inexistente + descuento fuera de rango');
ok(isset($porFila[6]) && strpos($porFila[6][0], 'anulado') !== false, 'material anulado');
ok(count($r['advertencias']) === 1 && $r['advertencias'][0]['fila'] === 6, 'advierte descuento < 1%');

$r = $reg->obtener('BONIFICADOS')->analizar(array(
    array('oficina_ventas' => '1001', 'fila' => 2, 'codigo_regular' => '100245', 'cantidad_regular' => '12', 'codigo_bonificado' => 'ABC1', 'cantidad_bonificada' => '1'),
    array('oficina_ventas' => '1001', 'fila' => 3, 'codigo_regular' => '100245', 'cantidad_regular' => '1.5', 'codigo_bonificado' => 'ABC1', 'cantidad_bonificada' => '0'),
    array('oficina_ventas' => '1001', 'fila' => 4, 'codigo_regular' => 'ABC1', 'cantidad_regular' => 2, 'codigo_bonificado' => 'ABC1', 'cantidad_bonificada' => 5),
), $cat, null, 3000, '2000');
$porFila = array(); foreach ($r['errores'] as $e) { $porFila[$e['fila']][] = $e['campo']; }
ok(!isset($porFila[2]), 'fila valida de bonificados');
ok(isset($porFila[3]) && in_array('cantidad_regular', $porFila[3]) && in_array('cantidad_bonificada', $porFila[3]) && in_array('codigo_regular', $porFila[3]), 'cantidades no enteras/cero y combinacion repetida');
ok(count($r['advertencias']) === 1, 'advierte bonificado > regular');
ok($r['filas'][0]['descripcion_bonificado'] === 'GEL 30G', 'descripcion del bonificado');
$r = $reg->obtener('DESCUENTOS')->analizar(array(), $cat, null, 3000, '2000');
ok(count($r['errores']) === 1 && $r['errores'][0]['fila'] === 0, 'archivo vacio');

// Oficina de ventas
$r = $reg->obtener('DESCUENTOS')->analizar(array(
    array('fila' => 2, 'oficina_ventas' => '1001', 'codigo_material' => '100245', 'descuento' => 10),
    array('fila' => 3, 'oficina_ventas' => '101', 'codigo_material' => '100245', 'descuento' => 10),
    array('fila' => 4, 'oficina_ventas' => '9999', 'codigo_material' => 'ABC1', 'descuento' => 10),
    array('fila' => 5, 'oficina_ventas' => '', 'codigo_material' => 'ABC1', 'descuento' => 10),
    array('fila' => 6, 'oficina_ventas' => '1001', 'codigo_material' => '100245', 'descuento' => 7),
), $cat, null, 3000, '2000');
$porFila = array(); foreach ($r['errores'] as $e) { $porFila[$e['fila']][] = $e['mensaje']; }
ok(!isset($porFila[2]) && !isset($porFila[3]), 'el mismo material en oficinas distintas es valido (y "101" se completa a 0101)');
ok($r['filas'][1]['oficina_ventas'] === '0101' && $r['filas'][1]['oficina'] === 'MEDELLIN', 'oficina con ceros restituidos y descripcion');
ok(isset($porFila[4]) && strpos($porFila[4][0], 'no existe') !== false, 'oficina inexistente');
ok(isset($porFila[5]) && strpos($porFila[5][0], 'obligatoria') !== false, 'oficina obligatoria');
ok(isset($porFila[6]) && strpos($porFila[6][0], 'repetido') !== false, 'material repetido en la misma oficina');
$r = $reg->obtener('DESCUENTOS')->analizar(array(array('fila' => 2, 'oficina_ventas' => '1001', 'codigo_material' => '100245', 'descuento' => 10)), $cat, null, 3000, '1000');
ok(count($r['errores']) === 1 && strpos($r['errores'][0]['mensaje'], 'no existe') !== false, 'una oficina de otra organizacion no es valida');

echo "== Validador\n";
$v = new D\Validacion\Validador();
$v->campo('asunto', 'Asunto', array(new D\Validacion\Reglas\Requerido(), new D\Validacion\Reglas\LongitudMaxima(5)))
  ->campo('n', 'N', array(new D\Validacion\Reglas\Entero(1, 3)));
$e = $v->errores(array('asunto' => 'demasiado largo', 'n' => '7'));
ok(isset($e['asunto']) && isset($e['n']), 'reglas encadenadas: ' . json_encode($e));
ok($v->errores(array('asunto' => 'ok', 'n' => 2)) === array(), 'datos validos');

echo "== Casos de uso: devolver, finalizar y reenviar\n";
class SolRepoFalso implements D\Puerto\SolicitudRepositorio {
    public $s; public $respuesta = null; public $log = array();
    public function crear(D\Solicitud $s) { $this->s = $s; return 99; }
    public function obtener($id) { return $this->s; }
    public function obtenerVista($id) { return array(); }
    public function actualizarAsignacion(D\Solicitud $s) { $this->log[] = 'asignacion:' . $s->asignadoA(); }
    public function actualizarEstado(D\Solicitud $s) { $this->log[] = 'estado:' . $s->estado(); }
    public function guardarRespuesta($id, $texto) { $this->respuesta = $texto; }
    public $contenido = null;
    public function actualizarContenido(D\Solicitud $s) { $this->contenido = array($s->asunto(), $s->observacion(), $s->fechaInicio(), $s->fechaFin()); $this->log[] = 'contenido'; }
    public function buscar(array $f, array $a, $u) { return array('filas' => array(), 'total' => 0); }
    public function contarPorEstado(array $f, array $a, $u) { return array(); }
}
class SegRepoFalso implements D\Puerto\SeguimientoRepositorio {
    public $comentarios = array(); public $eventos = array();
    public function agregarComentario($sol, $usr, $texto, $interno, $tipo = 'CHAT') { $this->comentarios[] = array($tipo, $texto, $interno); return count($this->comentarios); }
    public function listarComentarios($sol, $i) { return array(); }
    public function agregarAdjunto($sol, $com, array $a, $usr, $plantilla) { $this->nuevos[] = array($a['nombre'], $plantilla); return 1; }
    public $adjuntos = array(); public $retirados = array(); public $plantillaRetirada = false; public $nuevos = array(); public $detalleEventos = array();
    public function listarAdjuntos($sol, $i) { return $this->adjuntos; }
    public function retirarAdjuntos($sol, array $ids) { $this->retirados = $ids; }
    public function retirarPlantilla($sol) { $this->plantillaRetirada = true; }
    public function registrarEvento($sol, $usr, $evento, array $d = array()) { $this->eventos[] = $evento; $this->detalleEventos[] = isset($d['detalle']) ? $d['detalle'] : null; }
    public function listarHistorial($sol, $i) { return array(); }
    public function ultimaLectura($sol, $usr) { return null; }
    public function marcarLectura($sol, $usr) {}
}
class DetalleFalso implements D\Puerto\DetalleRepositorio {
    public $eliminado = false; public $guardado = array();
    public function eliminar($id) { $this->eliminado = true; }
    public function guardarDescuentos($id, array $f) { $this->guardado = $f; }
    public function obtenerDescuentos($id) { return array(); }
    public function guardarBonificados($id, array $f) {}
    public function obtenerBonificados($id) { return array(); }
}
class TxFalsa implements D\Puerto\Transaccion { public function ejecutar($fn) { return $fn(); } }
class NotiFalsa implements D\Puerto\Notificador { public function notificar($evento, array $datos) {} }

use SolicitudesProveedores\Aplicacion\Solicitudes\CambiarEstadoSolicitud;
use SolicitudesProveedores\Aplicacion\Solicitudes\ReenviarSolicitud;
use SolicitudesProveedores\Aplicacion\Solicitudes\ComentarSolicitud;
$VEx = 'SolicitudesProveedores\Dominio\Excepcion\ValidacionException';
$mk = function ($estado, $asignado) use ($fila) {
    $r = new SolRepoFalso(); $r->s = D\Solicitud::desdeFila(array_merge($fila, array('ESTADO' => $estado, 'ASIGNADO_A' => $asignado))); return $r;
};
$lim = $config['limites'];

// Devolver sin asignar: queda asignada a quien devuelve (empieza a contar su tiempo) y el motivo queda como DEVOLUCION
$r = $mk('PENDIENTE', null); $seg = new SegRepoFalso();
$uc = new CambiarEstadoSolicitud($r, $seg, $pol, new TxFalsa(), new NotiFalsa(), $lim['mercadeo']);
$uc->ejecutar($aux, array('id' => 1, 'estado' => 'DEVUELTO', 'comentario' => 'Falta el codigo del material'));
ok($r->s->estado() === 'DEVUELTO' && $r->s->asignadoA() === 11, 'devolver: estado DEVUELTO y queda asignada al que devuelve');
ok($r->log === array('asignacion:11', 'estado:DEVUELTO'), 'devolver: asigna (inicia el tiempo) y luego devuelve: ' . implode(',', $r->log));
ok($seg->comentarios[0][0] === 'DEVOLUCION' && $seg->comentarios[0][2] === false, 'el motivo se guarda como DEVOLUCION visible al proveedor');
ok(lanza(function () use ($mk, $seg, $pol, $aux, $lim) { $r = $mk('PENDIENTE', 11); $u = new CambiarEstadoSolicitud($r, $seg, $pol, new TxFalsa(), new NotiFalsa(), $lim['mercadeo']); $u->ejecutar($aux, array('id' => 1, 'estado' => 'DEVUELTO', 'comentario' => '')); }, $VEx), 'devolver exige motivo');
ok(lanza(function () use ($mk, $seg, $pol, $aux, $lim) { $r = $mk('EN_CURSO', 11); $u = new CambiarEstadoSolicitud($r, $seg, $pol, new TxFalsa(), new NotiFalsa(), $lim['mercadeo']); $u->ejecutar($aux, array('id' => 1, 'estado' => 'DEVUELTO', 'comentario' => str_repeat('x', 501))); }, $VEx), 'respuesta de mercadeo: maximo 500');
$r = $mk('EN_CURSO', 11); $u = new CambiarEstadoSolicitud($r, $seg, $pol, new TxFalsa(), new NotiFalsa(), $lim['mercadeo']);
$u->ejecutar($aux, array('id' => 1, 'estado' => 'DEVUELTO', 'comentario' => str_repeat('x', 500)));
ok($r->s->estado() === 'DEVUELTO', 'exactamente 500 caracteres es valido');
ok(lanza(function () use ($u, $aux) { $u->ejecutar($aux, array('id' => 1, 'estado' => 'FINALIZADO', 'comentario' => 'cerrada')); }, 'SolicitudesProveedores\Dominio\Excepcion\AccesoDenegadoException'), 'mercadeo no finaliza una solicitud devuelta');

// Finalizar: guarda la respuesta para el detalle
$r = $mk('EN_CURSO', 11); $seg = new SegRepoFalso();
$u = new CambiarEstadoSolicitud($r, $seg, $pol, new TxFalsa(), new NotiFalsa(), $lim['mercadeo']);
$u->ejecutar($aux, array('id' => 1, 'estado' => 'FINALIZADO', 'comentario' => 'Descuentos aplicados en SAP'));
ok($r->respuesta === 'Descuentos aplicados en SAP' && $seg->comentarios[0][0] === 'RESPUESTA', 'finalizar: la respuesta queda en la solicitud (detalle) y como RESPUESTA en la conversacion');

// Comentarios: limite segun quien escribe
$r = $mk('EN_CURSO', 11); $seg = new SegRepoFalso();
$co = new ComentarSolicitud($r, $seg, new D\ReglasAdjunto($config['adjuntos']), $pol, new TxFalsa(), new NotiFalsa(), $config);
ok(lanza(function () use ($co, $aux) { $co->ejecutar($aux, array('id' => 1, 'comentario' => str_repeat('x', 501))); }, $VEx), 'mercadeo: comentario maximo 500');
$co->ejecutar($prov, array('id' => 1, 'comentario' => str_repeat('x', 1500)));
ok(count($seg->comentarios) === 1, 'proveedor: comentario hasta 1500');

echo "== Casos de uso: crear con fechas\n";
class TiposFalso implements D\Puerto\TipoSolicitudRepositorio {
    public function listar(array $f = array()) { return array(); }
    public function obtener($id) { return array('ID' => 1, 'ACTIVO' => 1, 'ORGANIZACION' => '', 'PLANTILLA' => 'LIBRE', 'REQUIERE_ADJUNTO' => 0, 'EXTENSIONES' => '', 'NOMBRE' => 'Otras'); }
    public function guardar(array $d, $u) { return 1; }
    public function cambiarActivo($id, $activo, $u) {}
    public function existeNombreEnProceso($nombre, $procesoId, $excluirId = 0) { return false; }
}
$tipos = new TiposFalso();
$plant = D\Plantilla\RegistroPlantillas::predeterminado();
$mkCrear = function (SolRepoFalso $r) use ($tipos, $plant, $pol, $config, $cat) {
    return new SolicitudesProveedores\Aplicacion\Solicitudes\CrearSolicitud(
        $r, $tipos, new DetalleFalso(), new SegRepoFalso(), $plant,
        new SolicitudesProveedores\Aplicacion\Solicitudes\AnalizarDetalle($tipos, $cat, $plant, $pol, $config),
        new D\ReglasAdjunto($config['adjuntos']), $pol, new TxFalsa(), new NotiFalsa(), $cat, $config);
};
$hoy = date('Y-m-d'); $manana = date('Y-m-d', strtotime('+1 day')); $ayer = date('Y-m-d', strtotime('-1 day'));
$base = array('tipo_id' => 1, 'asunto' => 'Descuento diciembre', 'observacion' => 'Necesitamos aplicar el descuento', 'asociado_evento' => '0');
$cr = $mkCrear(new SolRepoFalso());
ok(lanza(function () use ($cr, $prov, $base) { $cr->ejecutar($prov, $base); }, $VEx), 'las fechas inicial y final son obligatorias');
ok(lanza(function () use ($cr, $prov, $base, $manana, $hoy) { $cr->ejecutar($prov, array_merge($base, array('fecha_inicio' => $manana, 'fecha_fin' => $hoy))); }, $VEx), 'la fecha final no puede ser anterior a la inicial');
ok(lanza(function () use ($cr, $prov, $base, $ayer, $hoy) { $cr->ejecutar($prov, array_merge($base, array('fecha_inicio' => $ayer, 'fecha_fin' => $hoy))); }, $VEx), 'la fecha inicial no puede ser pasada');
ok(lanza(function () use ($cr, $prov, $base, $hoy) { $cr->ejecutar($prov, array_merge($base, array('fecha_inicio' => $hoy, 'fecha_fin' => $hoy, 'observacion' => str_repeat('x', 1501)))); }, $VEx), 'la solicitud admite maximo 1500 caracteres');
$repoCrear = new SolRepoFalso(); $cr = $mkCrear($repoCrear);
$res = $cr->ejecutar($prov, array_merge($base, array('fecha_inicio' => $manana, 'fecha_fin' => $manana, 'observacion' => str_repeat('x', 1500))));
ok($res['id'] === 99 && $repoCrear->s->fechaInicio() === $manana && $repoCrear->s->fechaFin() === $manana, 'crea con fecha inicial y final');
ok(lanza(function () use ($cr, $provSin, $base, $hoy) { $cr->ejecutar($provSin, array_merge($base, array('fecha_inicio' => $hoy, 'fecha_fin' => $hoy))); }, 'SolicitudesProveedores\Dominio\Excepcion\AccesoDenegadoException'), 'proveedor sin organizacion no puede crear');

$cinco = array(); for ($i = 1; $i <= 5; $i++) { $cinco[] = array('nombre' => "a$i.pdf", 'ruta' => "web/soportes-solicitudes-mercadeo/sp_$i.pdf", 'tamano_kb' => 1); }
ok(count((new D\ReglasAdjunto($config['adjuntos']))->normalizar(array_slice($cinco, 0, 4), array('pdf'), $config['adjuntos']['max_por_solicitud'])) === 4, 'una solicitud nueva admite hasta 4 adjuntos');
ok(lanza(function () use ($config, $cinco) { (new D\ReglasAdjunto($config['adjuntos']))->normalizar($cinco, array('pdf'), $config['adjuntos']['max_por_solicitud']); }, 'Exception'), 'el quinto adjunto se rechaza');


echo "== Casos de uso: corregir y reenviar\n";
class TiposDescuentos extends TiposFalso {
    public function obtener($id) { $t = parent::obtener($id); $t['PLANTILLA'] = 'DESCUENTOS'; return $t; }
}
$mkRe = function ($estado, $filaExtra = array(), $tiposRepo = null, &$seg = null, &$det = null) use ($fila, $pol, $config, $cat, $plant, $tipos) {
    $r = new SolRepoFalso();
    $r->s = D\Solicitud::desdeFila(array_merge($fila, array('ESTADO' => $estado, 'ASIGNADO_A' => 11, 'OBSERVACION' => 'Observacion previa larga',
        'FECHA_INICIO' => date('Y-m-d', strtotime('+2 day')), 'FECHA_FIN' => date('Y-m-d', strtotime('+9 day'))), $filaExtra));
    $seg = new SegRepoFalso(); $det = new DetalleFalso(); $t = $tiposRepo ?: $tipos;
    $uc = new ReenviarSolicitud($r, $seg, $t, $det, $plant, new SolicitudesProveedores\Aplicacion\Solicitudes\AnalizarDetalle($t, $cat, $plant, $pol, $config),
        new D\ReglasAdjunto($config['adjuntos']), $pol, new TxFalsa(), new NotiFalsa(), $config);
    return array($r, $uc);
};
$in = $mk2 = array('id' => 1, 'comentario' => 'Ya corregi lo solicitado', 'asunto' => 'Asunto corregido', 'observacion' => 'Descripcion corregida con mas detalle',
    'fecha_inicio' => date('Y-m-d', strtotime('+3 day')), 'fecha_fin' => date('Y-m-d', strtotime('+10 day')));

// Corregir descripcion y fechas
list($r, $re) = $mkRe('DEVUELTO', array(), null, $seg, $det);
$re->ejecutar($prov, $in);
ok($r->s->estado() === 'PENDIENTE' && $r->s->asignadoA() === 11, 'reenviar: vuelve a PENDIENTE y conserva responsable');
ok($r->contenido === array('Asunto corregido', 'Descripcion corregida con mas detalle', $in['fecha_inicio'], $in['fecha_fin']), 'reenviar: guarda asunto, descripcion y fechas corregidos');
ok($r->log === array('contenido', 'estado:PENDIENTE'), 'reenviar: actualiza contenido y estado: ' . implode(',', $r->log));
ok($seg->eventos === array('REENVIADA') && $seg->comentarios[0][0] === 'CHAT', 'reenviar: queda en el historial y el mensaje es chat');
ok(strpos($seg->detalleEventos[0], 'descripcion') !== false && strpos($seg->detalleEventos[0], 'fechas') !== false, 'el historial dice que se corrigio: ' . $seg->detalleEventos[0]);
ok(!$det->eliminado, 'sin Excel nuevo no se toca el detalle');
ok(lanza(function () use ($re, $prov, $in) { $re->ejecutar($prov, $in); }, 'SolicitudesProveedores\Dominio\Excepcion\AccesoDenegadoException'), 'no se reenvia dos veces');

// Validaciones
list($r, $re) = $mkRe('DEVUELTO');
ok(lanza(function () use ($re, $prov, $in) { $re->ejecutar($prov, array_merge($in, array('comentario' => str_repeat('x', 1501)))); }, $VEx), 'mensaje del proveedor: maximo 1500');
ok(lanza(function () use ($re, $prov, $in) { $re->ejecutar($prov, array_merge($in, array('observacion' => str_repeat('x', 1501)))); }, $VEx), 'descripcion corregida: maximo 1500');
ok(lanza(function () use ($re, $prov, $in) { $re->ejecutar($prov, array_merge($in, array('asunto' => ''))); }, $VEx), 'el asunto sigue siendo obligatorio');
ok(lanza(function () use ($re, $prov, $in) { $re->ejecutar($prov, array_merge($in, array('fecha_fin' => date('Y-m-d', strtotime('+1 day'))))); }, $VEx), 'la fecha final no puede ser anterior a la inicial');
ok(lanza(function () use ($re, $prov, $in, $ayer) { $re->ejecutar($prov, array_merge($in, array('fecha_inicio' => $ayer))); }, $VEx), 'no se puede poner una fecha inicial pasada nueva');
ok(lanza(function () use ($re, $provO, $in) { $re->ejecutar($provO, $in); }, 'SolicitudesProveedores\Dominio\Excepcion\NoEncontradoException'), 'proveedor de otra organizacion no la ve');
// Si la fecha inicial ya paso pero no la cambia, se respeta
list($r, $re) = $mkRe('DEVUELTO', array('FECHA_INICIO' => $ayer, 'FECHA_FIN' => $hoy));
$re->ejecutar($prov, array_merge($in, array('fecha_inicio' => $ayer, 'fecha_fin' => $hoy)));
ok($r->s->estado() === 'PENDIENTE' && $r->contenido[2] === $ayer, 'la fecha inicial que ya habia pasado se conserva si no se cambia');

// Adjuntos: quitar y agregar (maximo 4 en total)
$adj = function ($n) { return array('ID' => $n, 'COMENTARIO_ID' => null, 'ES_PLANTILLA' => 0); };
$nuevo = function ($i) { return array('nombre' => "n$i.pdf", 'ruta' => "web/soportes-solicitudes-mercadeo/sp_n$i.pdf", 'tamano_kb' => 1); };
list($r, $re) = $mkRe('DEVUELTO', array(), null, $seg, $det);
$seg->adjuntos = array($adj(1), $adj(2), $adj(3), array('ID' => 9, 'COMENTARIO_ID' => 5, 'ES_PLANTILLA' => 0));
$re->ejecutar($prov, array_merge($in, array('retirar_adjuntos' => json_encode(array(1)), 'adjuntos' => json_encode(array($nuevo(1), $nuevo(2))))));
ok($seg->retirados === array(1) && count($seg->nuevos) === 2, 'quita un adjunto y agrega dos (3 - 1 + 2 = 4)');
ok(strpos($seg->detalleEventos[0], 'adjuntos (+2 / -1)') !== false, 'el historial resume los adjuntos: ' . $seg->detalleEventos[0]);
list($r, $re) = $mkRe('DEVUELTO', array(), null, $seg, $det);
$seg->adjuntos = array($adj(1), $adj(2), $adj(3));
ok(lanza(function () use ($re, $prov, $in, $nuevo) { $re->ejecutar($prov, array_merge($in, array('adjuntos' => json_encode(array($nuevo(1), $nuevo(2)))))); }, 'Exception'), 'con 3 adjuntos no se pueden sumar 2 mas (maximo 4)');
ok(lanza(function () use ($re, $prov, $in) { $re->ejecutar($prov, array_merge($in, array('retirar_adjuntos' => json_encode(array(77))))); }, $VEx), 'no se retira un adjunto que no es de la solicitud');
ok(lanza(function () use ($re, $prov, $in, $nuevo) { $re->ejecutar($prov, array_merge($in, array('archivo_excel' => json_encode($nuevo(1))))); }, $VEx), 'un tipo sin Excel no recibe archivo Excel');

// Excel de descuentos: se vuelve a montar
$tipoD = new TiposDescuentos();
$excel = array('nombre' => 'desc.xlsx', 'ruta' => 'web/soportes-solicitudes-mercadeo/sp_x.xlsx', 'tamano_kb' => 5);
list($r, $re) = $mkRe('DEVUELTO', array(), $tipoD, $seg, $det);
$re->ejecutar($prov, array_merge($in, array('archivo_excel' => json_encode($excel),
    'filas' => json_encode(array(array('fila' => 2, 'oficina_ventas' => '1001', 'codigo_material' => '100245', 'descuento' => 10))))));
ok($det->eliminado && count($det->guardado) === 1 && $seg->plantillaRetirada, 'monta de nuevo el Excel: borra el detalle anterior y guarda el nuevo');
ok($seg->nuevos === array(array('desc.xlsx', true)) && strpos($seg->detalleEventos[0], 'archivo Excel (1 registros)') !== false, 'el Excel nuevo queda como adjunto de plantilla');
list($r, $re) = $mkRe('DEVUELTO', array(), $tipoD, $seg, $det);
ok(lanza(function () use ($re, $prov, $in, $excel) { $re->ejecutar($prov, array_merge($in, array('archivo_excel' => json_encode($excel),
    'filas' => json_encode(array(array('fila' => 2, 'oficina_ventas' => '1001', 'codigo_material' => 'NOEXISTE', 'descuento' => 10)))))); }, $VEx), 'un Excel con errores no se reenvia');
ok(!$det->eliminado && $r->s->estado() === 'DEVUELTO', 'si el Excel falla, la solicitud queda intacta (devuelta)');

echo "== Filtros SQL (reporte)\n";
$params = array();
$w = \SolicitudesProveedores\Infraestructura\Persistencia\SqlComun::condiciones(
    array('inicio_desde' => '2026-12-01', 'inicio_hasta' => '2026-12-31', 'organizacion' => '1000', 'asignado_a' => 11, 'estado' => 'DEVUELTO'),
    array('organizacion' => '2000'), 0, $params, $db);
ok(strpos($w, 'S.FECHA_INICIO >= :f_ini_d') !== false && strpos($w, 'S.FECHA_INICIO < DATEADD(DAY, 1, :f_ini_h)') !== false, 'filtra por fecha inicial de la solicitud');
ok($params['f_ini_d'] === '20261201' && $params['f_ini_h'] === '20261231', 'fechas en formato YYYYMMDD');
ok(strpos($w, 'S.ORGANIZACION_VENTA = :alc_org') !== false && $params['alc_org'] === '2000', 'el alcance de organizacion siempre se aplica');

echo "== Adjuntos\n";
$ra = new D\ReglasAdjunto($config['adjuntos']);
$n = $ra->normalizar(array(array('nombre' => 'a.PDF', 'ruta' => 'web/soportes-solicitudes-mercadeo/sp_1.pdf', 'url' => 'https://evil.com/x', 'tamano_kb' => 10)), array('pdf'));
ok(count($n) === 1 && $n[0]['url'] === 'https://app.pwmultiroma.com/web/soportes-solicitudes-mercadeo/sp_1.pdf', 'adjunto valido; la URL la arma el servidor: ' . $n[0]['url']);
$n = $ra->normalizar(array(array('nombre' => 'b.pdf', 'ruta' => '/web/soportes-solicitudes-mercadeo/sp_2.pdf')), array('pdf'));
ok($n[0]['ruta'] === 'web/soportes-solicitudes-mercadeo/sp_2.pdf', 'acepta la ruta con o sin "/" inicial');
ok(lanza(function () use ($ra) { $ra->normalizar(array(array('nombre' => 'a.exe', 'ruta' => 'web/soportes-solicitudes-mercadeo/x.exe')), array('pdf')); }, 'Exception'), 'rechaza extension');
ok(lanza(function () use ($ra) { $ra->normalizar(array(array('nombre' => 'a.pdf', 'ruta' => 'otro/x.pdf')), array('pdf')); }, 'Exception'), 'rechaza otra carpeta');
ok(lanza(function () use ($ra) { $ra->normalizar(array(array('nombre' => 'a.pdf', 'ruta' => 'web/soportes-solicitudes-mercadeo/../x.pdf')), array('pdf')); }, 'Exception'), 'rechaza ..');
ok(lanza(function () use ($ra) { $ra->normalizar(array(array('nombre' => 'a.pdf', 'ruta' => 'web/soportes-solicitudes-mercadeo/sub/x.pdf')), array('pdf')); }, 'Exception'), 'rechaza subcarpetas');

echo $fallos ? "\n$fallos FALLOS\n" : "\nTODO OK\n";
exit($fallos ? 1 : 0);
