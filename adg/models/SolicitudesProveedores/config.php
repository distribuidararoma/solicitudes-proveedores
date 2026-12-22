<?php
/**
 * Configuracion del modulo Solicitudes de Proveedores.
 * Todo lo que es "regla de negocio parametrizable" vive aqui.
 */
return array(

    // Roles de T_ROLES que participan en el modulo
    'roles' => array(
        'administrador' => 1,
        'gerente'       => 118,
        'auxiliar'      => 6,
        'proveedor'     => 9,
    ),

    // URL web de la carpeta de la aplicacion, por ejemplo '/calidad/'.
    // Vacio = se detecta sola. Definala si el servidor usa alias o enlaces simbolicos y las rutas fallan.
    'url_app' => '',

    // Charset con el que la BD entrega/recibe texto via mssql_* (FreeTDS).
    // Si su freetds.conf tiene "client charset = UTF-8", cambie a 'UTF-8'.
    'db_charset' => 'ISO-8859-1',

    // Independencia entre organizaciones (1000 y 2000): cada una ve solo lo que le llega.
    // Aplica a gestores y proveedores: solo ven solicitudes de SU organizacion. Sin organizacion no ven nada.
    'gestor_filtra_por_organizacion' => true,
    // El administrador (rol 1) ve las dos organizaciones. Ponga false para limitarlo a la suya.
    'administrador_ve_todas_las_organizaciones' => true,
    // Organizaciones del modulo (para los filtros del administrador)
    'organizaciones' => array('1000' => 'Org. 1000', '2000' => 'Org. 2000'),

    // Limite de caracteres: solicitud / mensajes del proveedor, y respuestas de mercadeo
    'limites' => array('solicitud' => 1500, 'mercadeo' => 500),
    'gestor_filtra_por_proceso_rol'  => false, // solo ve tipos cuyo PROCESO_ID = T_ROLES.PROCESO_ID

    // El proveedor solo ve tipos de procesos de su organizacion (o sin organizacion)
    'tipos_filtra_por_organizacion' => true,

    // El proveedor ve todas las solicitudes de su laboratorio (CODIGO_SAP), no solo las suyas
    'proveedor_ve_todo_el_laboratorio' => true,

    // Si es true, en descuentos/bonificados el material debe pertenecer al laboratorio
    // del proveedor (T_MATERIALES.CODIGO_SAP = codigo SAP del proveedor)
    'validar_material_del_laboratorio' => false,

    // Adjuntos
    'adjuntos' => array(
        // Carpeta del FTP donde ServiceUploadFile.php deja los archivos (debe existir).
        'ruta_ftp'        => 'web/soportes-solicitudes-mercadeo',
        // URL publica de esa carpeta, para abrir/descargar los archivos desde el navegador.
        // Verifiquela abriendo un archivo subido: si la carpeta "web" del FTP es la raiz del sitio,
        // quite "/web" -> 'https://app.pwmultiroma.com/soportes-solicitudes-mercadeo'.
        'url_archivos'    => 'https://app.pwmultiroma.com/web/soportes-solicitudes-mercadeo',
        'max_mb'          => 10,
        'max_por_envio'   => 10,   // comentarios / mensajes
        'max_por_solicitud' => 4,  // archivos adjuntos (o imagenes pegadas) al crear una solicitud
        'ext_gestion'     => array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'zip', 'msg'),
        'ext_plantilla'   => array('xlsx', 'xls'),
    ),

    // Plantillas Excel
    'max_filas_excel' => 3000,

    // Notificaciones por correo (usa Enviar_email_notificacion() de adg/resources/Email.php, PHPMailer)
    'correo' => array(
        'activo'    => true,
        // Bitacora de cada intento de envio y su error (carpeta logs de adg). Vacio = solo error_log de PHP
        'archivo_log' => dirname(dirname(dirname(__FILE__))) . '/logs/solicitudes-proveedores-correo.log',
        'remitente' => 'Solicitudes de Proveedores',
        // Tope total de archivos adjuntos en el correo a mercadeo (MB). 0 = solo enlaces
        'max_mb_adjuntos' => 15,
        // Ruta de Email.php (en el servidor: /var/www/adg/resources/PhPMailer/Email.php)
        'ruta_email' => dirname(dirname(dirname(__FILE__))) . '/resources/PhPMailer/Email.php',
        // Roles de mercadeo que reciben el aviso de una solicitud nueva (de la organizacion de la solicitud)
        'roles_nuevas' => array(118),
        // Enviar tambien una confirmacion de recibido al proveedor que creo la solicitud
        'confirmar_al_proveedor' => true,
        // URL de la pantalla del modulo para el boton del correo (se le agrega ?id=N). Vacio = sin boton.
        'url_modulo' => '',
        // Logo por organizacion de venta
        'logos' => array(
            '1000' => 'https://www.pwmultiroma.com/adg/resources/images/logo_cm.jpg',
            '2000' => 'https://www.pwmultiroma.com/adg/resources/images/logo_roma.jpg',
        ),
    ),

    // Semaforo de antiguedad (horas) para solicitudes abiertas en la bandeja/dashboard
    'sla_horas' => array('alerta' => 24, 'critico' => 72),

    'paginacion' => array('por_pagina' => 25, 'maximo' => 200),
);
