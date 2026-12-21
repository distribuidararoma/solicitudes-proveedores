/* =====================================================================
   SOLICITUDES DE PROVEEDORES - Vista del proveedor
   Crear solicitudes y seguir su estado (pendientes / en curso / finalizadas)
   ===================================================================== */
(function (window, $) {
  'use strict';

  const SP = window.SP;
  const ICONO_PLANTILLA = { DESCUENTOS: 'percent', BONIFICADOS: 'gift', LIBRE: 'file' };

  const st = {
    cat: null,
    filtros: { estado: 'PENDIENTE', texto: '', tipo_id: '', pagina: 1, novedades: 0 },
    estadoPrevio: 'PENDIENTE',
    totalNovedades: null,
    $root: null
  };

  const REFRESCO_MS = 30000;
  const ESTADOS_TAB = ['PENDIENTE', 'EN_CURSO', 'DEVUELTO', 'FINALIZADO'];
  // La primera pestana (solicitudes pendientes de mercadeo) se llama "Mis solicitudes"
  const ETIQUETA_TAB = { PENDIENTE: 'Mis solicitudes', EN_CURSO: 'En curso', DEVUELTO: 'Devueltas', FINALIZADO: 'Finalizadas' };
  const VACIO_TAB = { PENDIENTE: 'No tiene solicitudes pendientes', EN_CURSO: 'No tiene solicitudes en curso', DEVUELTO: 'No tiene solicitudes devueltas', FINALIZADO: 'No tiene solicitudes finalizadas' };

  $(function () {
    st.$root = $('#sp-root');
    SP.api('catalogos').then(function (cat) {
      st.cat = cat;
      SP.limites = $.extend({}, SP.limites, cat.limites);
      pintarShell();
      listar();
      abrirDesdeUrl();
      // Revisa cada 30 s los pendientes y las respuestas nuevas de mercadeo sin recargar la pagina
      setInterval(function () {
        if (!document.hidden) { listar(true); }
      }, REFRESCO_MS);
    }, function (err) {
      st.$root.html(SP.vacio('No fue posible cargar el modulo', err.message, 'alert'));
    });
  });

  /** Permite enlazar directo a una solicitud: ?id=123 */
  function abrirDesdeUrl() {
    const id = new URLSearchParams(window.location.search).get('id');
    if (id && /^\d+$/.test(id)) { abrirDetalle(+id); }
  }

  function pintarShell() {
    const a = st.cat.actor;
    st.$root.html(
      '<header class="sp-header"><div>' +
        '<h1 class="sp-header__title">Mis solicitudes</h1>' +
        '<p class="sp-header__sub"><span class="sp-org-chip">Org. ' + SP.esc(a.organizacion || '—') + '</span>' +
        (a.proveedor ? '<span>' + SP.esc(a.proveedor) + '</span>' : '') + '</p>' +
      '</div><button type="button" class="sp-btn sp-btn--primary" data-nueva>' + SP.icono('plus') + 'Nueva solicitud</button></header>' +
      '<nav class="sp-nav" role="tablist">' +
        ESTADOS_TAB.map(function (e) {
          return '<button type="button" class="sp-nav__item" role="tab" data-estado="' + e + '" aria-selected="' + (st.filtros.estado === e) + '">' +
            ETIQUETA_TAB[e] + ' <span class="sp-count" data-conteo="' + e + '">0</span>' +
            '<span class="sp-dot-nuevo" data-nov="' + e + '" title="Con respuestas nuevas de mercadeo" hidden></span></button>';
        }).join('') +
      '</nav>' +
      '<div data-aviso></div>' +
      '<div class="sp-toolbar">' +
        '<div class="sp-search sp-toolbar__grow">' + SP.icono('search') + '<input type="search" class="sp-input" placeholder="Buscar por numero o asunto" data-texto aria-label="Buscar"></div>' +
        '<select class="sp-select" style="width:auto;min-width:180px" data-tipo aria-label="Tipo de solicitud"><option value="">Todos los tipos</option>' +
          st.cat.tipos.map(function (t) { return '<option value="' + t.ID + '">' + SP.esc(t.NOMBRE) + '</option>'; }).join('') +
        '</select>' +
      '</div>' +
      '<div class="sp-card"><div class="sp-table-wrap"><table class="sp-table"><thead><tr>' +
        '<th style="width:70px">#</th><th>Solicitud</th><th>Estado</th><th class="sp-hide-sm">Tiempo restante</th><th class="sp-hide-sm">Responsable</th><th class="sp-hide-sm">Creada</th><th class="sp-hide-sm">Ultima actividad</th>' +
      '</tr></thead><tbody data-filas></tbody></table></div><div data-pager></div></div>'
    );

    st.$root.on('click', '[data-nueva]', abrirNueva);
    st.$root.on('click', '[data-estado]', function () {
      st.filtros.estado = $(this).data('estado');
      st.filtros.novedades = 0;
      st.filtros.pagina = 1;
      st.$root.find('[data-estado]').attr('aria-selected', 'false');
      $(this).attr('aria-selected', 'true');
      listar();
    });
    st.$root.on('input', '[data-texto]', SP.debounce(function () { st.filtros.texto = $.trim($(this).val()); st.filtros.pagina = 1; listar(); }, 350));
    st.$root.on('change', '[data-tipo]', function () { st.filtros.tipo_id = $(this).val(); st.filtros.pagina = 1; listar(); });
    st.$root.on('click', '[data-ver-novedades]', function () {
      st.estadoPrevio = st.filtros.estado || st.estadoPrevio;
      $.extend(st.filtros, { novedades: 1, estado: '', pagina: 1 });
      st.$root.find('[data-estado]').attr('aria-selected', 'false');
      listar();
    });
    st.$root.on('click', '[data-quitar-novedades]', function () {
      st.$root.find('[data-estado="' + st.estadoPrevio + '"]').trigger('click');
    });
    st.$root.on('click', '[data-pagina]', function () { st.filtros.pagina = +$(this).data('pagina'); listar(); });
    st.$root.on('click keydown', '[data-id]', function (e) {
      if (e.type === 'keydown' && e.key !== 'Enter') { return; }
      abrirDetalle(+$(this).data('id'));
    });
  }

  /** @param {boolean} silencioso true = sin esqueleto de carga (refresco automatico) */
  function listar(silencioso) {
    const $f = st.$root.find('[data-filas]');
    if (!silencioso) { $f.html(SP.skeletonFilas(7, 4)); }
    return SP.api('listar', $.extend({}, st.filtros, { orden: st.filtros.estado === 'FINALIZADO' ? 'recientes' : 'antiguas' })).then(function (r) {
      $.each(r.conteos, function (e, n) { st.$root.find('[data-conteo="' + e + '"]').text(n); });
      pintarNovedades(r.conteos);
      if (!r.filas.length) {
        $f.html('<tr><td colspan="7">' + (st.filtros.novedades
          ? SP.vacio('Esta al dia', 'No hay respuestas nuevas de mercadeo.', 'check')
          : st.filtros.texto || st.filtros.tipo_id
          ? SP.vacio('Sin resultados', 'Pruebe con otros filtros.', 'search')
          : SP.vacio(VACIO_TAB[st.filtros.estado] || 'No tiene solicitudes', st.filtros.estado === 'PENDIENTE' ? 'Cree una nueva solicitud con el boton "Nueva solicitud".' : '')) + '</td></tr>');
      } else {
        $f.html(r.filas.map(function (s) {
          const nuevo = +s.NOVEDADES > 0;
          return '<tr class="sp-row' + (nuevo ? ' sp-row--nuevo' : '') + '" tabindex="0" data-id="' + s.ID + '">' +
            '<td><span class="sp-id">#' + s.ID + '</span></td>' +
            '<td><div class="sp-cell-main">' + SP.esc(s.ASUNTO) + '</div><div class="sp-cell-sub">' + SP.esc(s.TIPO) + ' · ' + SP.esc(s.USUARIO) + '</div>' + SP.etiquetaEvento(s) +
            (nuevo ? SP.textoNovedad(s, true) : '') + '</td>' +
            '<td>' + SP.badge(s.ESTADO) + '</td>' +
            '<td class="sp-hide-sm">' + SP.restante(s) + '</td>' +
            '<td class="sp-hide-sm">' + SP.persona(s.ASIGNADO, 'Por asignar') + '</td>' +
            '<td class="sp-hide-sm sp-nowrap" title="' + SP.esc(SP.fmt.fecha(s.FECHA_CREACION)) + '">' + SP.fmt.fecha(s.FECHA_CREACION, false) + '</td>' +
            '<td class="sp-hide-sm sp-nowrap sp-muted">' + SP.fmt.relativo(s.ULTIMA_ACTIVIDAD) + '</td></tr>';
        }).join(''));
      }
      st.$root.find('[data-pager]').html(r.total > r.por_pagina ? SP.paginador(r.total, r.pagina, r.por_pagina) : '');
    }, function (err) {
      $f.html('<tr><td colspan="7">' + SP.vacio('No fue posible cargar las solicitudes', err.message, 'alert') + '</td></tr>');
    });
  }

  /** Aviso superior, puntos en las pestanas y notificacion cuando llega una respuesta nueva. */
  function pintarNovedades(c) {
    const total = c.NOVEDADES || 0;
    ESTADOS_TAB.forEach(function (e) {
      st.$root.find('[data-nov="' + e + '"]').prop('hidden', !(c['NOVEDADES_' + e] > 0));
    });
    let html = '';
    if (st.filtros.novedades) {
      html = '<div class="sp-alert sp-alert--info" style="align-items:center">' + SP.icono('chat') +
        '<span style="flex:1">Mostrando solo las solicitudes con respuestas nuevas de mercadeo.</span>' +
        '<button type="button" class="sp-btn sp-btn--sm" data-quitar-novedades>Ver todas</button></div>';
    } else if (total > 0) {
      html = '<div class="sp-aviso-nuevo" style="align-items:center">' + SP.icono('chat') +
        '<span><b>Mercadeo respondio ' + (total === 1 ? 'en 1 solicitud' : 'en ' + total + ' solicitudes') + '.</b> ' +
        'Hay asignaciones, cambios de estado o mensajes que aun no ha visto.</span>' +
        '<button type="button" class="sp-btn sp-btn--sm" data-ver-novedades>Ver respuestas</button></div>';
    }
    st.$root.find('[data-aviso]').html(html);
    if (st.totalNovedades !== null && total > st.totalNovedades) {
      SP.toast('Tiene una respuesta nueva del departamento de mercadeo', 'ok', 6000);
    }
    st.totalNovedades = total;
  }

  function abrirDetalle(id) {
    // Al cerrar se refresca la lista para quitar la marca de "nuevo" de lo que ya vio
    SP.detalle.abrir(id, { catalogos: st.cat, alCambiar: listar, alCerrar: function () { listar(true); } });
  }

  /* =================================================================
     NUEVA SOLICITUD
     ================================================================= */
  function abrirNueva() {
    if (!st.cat.tipos.length) {
      SP.toast('No hay tipos de solicitud disponibles. Contacte al administrador.', 'error');
      return;
    }
    const f = { tipo: null, excel: null, analisis: null, enviando: false, sucio: false };
    const drawer = SP.drawer.abrir({
      titulo: 'Nueva solicitud',
      subtitulo: 'Dirigida al equipo de mercadeo',
      puedeCerrar: function () { return f.enviando ? false : (!f.sucio || window.confirm('¿Descartar la solicitud que esta creando?')); },
      alCerrar: function () { if (f.cargador) { f.cargador.desconectar(); } }
    });
    f.drawer = drawer;
    pasoTipo(f);
  }

  /**
   * Corregir y reenviar: el proveedor modifica una solicitud devuelta (asunto, descripcion, fechas,
   * adjuntos y, en descuentos/bonificados, vuelve a montar el Excel) y la reenvia a mercadeo.
   * La llama el detalle (sp-detalle.js) desde el boton "Reenviar a mercadeo".
   */
  SP.corregirSolicitud = function (d, alTerminar) {
    const s = d.solicitud;
    const tipo = st.cat.tipos.filter(function (t) { return +t.ID === +s.TIPO_ID; })[0] || {
      ID: s.TIPO_ID, NOMBRE: s.TIPO, PLANTILLA: d.plantilla.codigo, REQUIERE_EXCEL: d.plantilla.columnas.length > 0,
      REQUIERE_ADJUNTO: 0, EXTENSIONES: st.cat.adjuntos.ext_gestion
    };
    const f = { tipo: tipo, excel: null, analisis: null, enviando: false, sucio: false, edicion: { d: d, alTerminar: alTerminar } };
    f.drawer = SP.drawer.abrir({
      titulo: 'Corregir y reenviar solicitud #' + s.ID,
      subtitulo: 'Modifique lo necesario y reenviela a mercadeo',
      puedeCerrar: function () { return f.enviando ? false : (!f.sucio || window.confirm('¿Descartar los cambios?')); },
      alCerrar: function () { if (f.cargador) { f.cargador.desconectar(); } }
    });
    pasoFormulario(f);
  };

  function pasos(actual) {
    return '<div class="sp-steps"><span class="sp-step-dot ' + (actual >= 1 ? 'is-active' : '') + '">1</span><span>' + (actual === 1 ? '<b>Tipo</b>' : 'Tipo') + '</span>' +
      '<span class="sp-steps__sep"></span><span class="sp-step-dot ' + (actual >= 2 ? 'is-active' : '') + '">2</span><span>' + (actual === 2 ? '<b>Informacion</b>' : 'Informacion') + '</span></div>';
  }

  function pasoTipo(f) {
    const $b = f.drawer.cuerpo(pasos(1) +
      '<p class="sp-muted" style="margin-top:0">¿Que necesita solicitar?</p>' +
      '<div class="sp-choices" role="radiogroup">' + st.cat.tipos.map(function (t) {
        return '<button type="button" class="sp-choice" role="radio" aria-checked="' + (f.tipo && f.tipo.ID === t.ID) + '" data-tipo-id="' + t.ID + '">' +
          '<span class="sp-choice__icon">' + SP.icono(ICONO_PLANTILLA[t.PLANTILLA] || 'file') + '</span>' +
          '<span class="sp-choice__title">' + SP.esc(t.NOMBRE) + '</span>' +
          '<span class="sp-choice__desc">' + SP.esc(t.DESCRIPCION || '') + '</span>' +
          (t.REQUIERE_EXCEL ? '<span class="sp-tag sp-tag--brand" style="align-self:flex-start">Requiere Excel</span>' : '') +
        '</button>';
      }).join('') + '</div>');
    f.drawer.pie('<button type="button" class="sp-btn sp-btn--ghost" data-cerrar>Cancelar</button>');
    $b.on('click', '[data-tipo-id]', function () {
      const id = +$(this).data('tipo-id');
      f.tipo = st.cat.tipos.filter(function (t) { return +t.ID === id; })[0];
      f.excel = null;
      f.analisis = null;
      pasoFormulario(f);
    });
    $b.find('.sp-choice').first().trigger('focus');
  }

  function pasoFormulario(f) {
    const t = f.tipo;
    const cat = st.cat;
    const plantilla = cat.plantillas.filter(function (p) { return p.codigo === t.PLANTILLA; })[0];
    const extAdjuntos = t.REQUIERE_EXCEL ? cat.adjuntos.ext_gestion : t.EXTENSIONES;
    const adjuntoObligatorio = !t.REQUIERE_EXCEL && +t.REQUIERE_ADJUNTO === 1;

    const ed = f.edicion ? f.edicion.d : null;
    const dev = ed ? ultimaDevolucion(ed) : null;
    const $b = f.drawer.cuerpo((ed ? '' : pasos(2)) +
      (dev ? '<div class="sp-banner sp-banner--dev">' + SP.icono('alert') + '<div style="flex:1;min-width:0"><b>Motivo de la devolucion · ' + SP.esc(dev.USUARIO) + '</b>' +
        '<div class="sp-banner__text">' + SP.esc(dev.COMENTARIO) + '</div></div></div>' : '') +
      '<div class="sp-alert sp-alert--info" style="justify-content:space-between;align-items:center">' +
        '<span class="sp-flex">' + SP.icono(ICONO_PLANTILLA[t.PLANTILLA] || 'file') + '<b>' + SP.esc(t.NOMBRE) + '</b></span>' +
        (ed ? '' : '<button type="button" class="sp-btn sp-btn--ghost sp-btn--sm" data-cambiar-tipo>Cambiar tipo</button>') + '</div>' +
      '<form data-form novalidate>' +
        '<div class="sp-field"><label for="sp-asunto" class="sp-req">Asunto</label>' +
          '<input id="sp-asunto" name="asunto" class="sp-input" maxlength="150" autocomplete="off" placeholder="Resumen corto de lo que solicita"></div>' +
        '<div class="sp-field"><label for="sp-obs" class="sp-req">Observacion</label>' +
          '<textarea id="sp-obs" name="observacion" class="sp-textarea" rows="5" maxlength="' + SP.limites.solicitud + '" placeholder="Explique el caso con el mayor detalle posible: condiciones, canales, etc."></textarea>' +
          '<div class="sp-between"><span class="sp-field__help">Minimo 10 caracteres.</span><span class="sp-contador" data-contador>0 / ' + SP.limites.solicitud + '</span></div></div>' +
        '<div class="sp-grid-fechas">' +
          '<div class="sp-field"><label for="sp-fini" class="sp-req">Fecha inicial</label>' +
            '<input id="sp-fini" type="date" name="fecha_inicio" class="sp-input" ' + (ed ? '' : 'min="' + SP.fmt.hoy() + '"') + '>' +
            '<div class="sp-field__help">Desde cuando necesita que mercadeo empiece la tarea y que aplique.</div></div>' +
          '<div class="sp-field"><label for="sp-ffin" class="sp-req">Fecha final</label>' +
            '<input id="sp-ffin" type="date" name="fecha_fin" class="sp-input" ' + (ed ? '' : 'min="' + SP.fmt.hoy() + '"') + '>' +
            '<div class="sp-field__help">Hasta cuando aplica el descuento, bonificado o solicitud.</div></div>' +
        '</div>' +
        (ed ? '' : seccionEvento(cat)) +
        (t.REQUIERE_EXCEL ? seccionExcel(plantilla, cat, ed) : '') +
        '<div class="sp-field" data-campo-adjuntos><span class="sp-label ' + (adjuntoObligatorio ? 'sp-req' : '') + '">' + (t.REQUIERE_EXCEL ? 'Soportes adicionales (opcional)' : 'Adjuntos') +
          ' <span class="sp-muted">· hasta ' + cat.adjuntos.max_por_solicitud + ' archivos</span> <span class="sp-contador" data-cuenta-adjuntos></span></span>' +
          '<input type="hidden" name="adjuntos">' +
          (ed ? '<div class="sp-files" data-lista-existentes></div>' : '') +
          '<label class="sp-drop" data-drop-adjuntos tabindex="0">' + SP.icono('upload') +
            '<div class="sp-drop__title">Arrastre varios archivos, haga clic o pegue imagenes (Ctrl+V, una por una)</div>' +
            '<div class="sp-drop__hint">' + SP.esc(extAdjuntos.join(', ')) + ' · max. ' + cat.adjuntos.max_mb + ' MB c/u</div>' +
            '<input type="file" multiple data-input-adjuntos accept="' + extAdjuntos.map(function (e) { return '.' + e; }).join(',') + '"></label>' +
          '<div class="sp-files" data-lista-adjuntos></div></div>' +
        (ed ? '<div class="sp-field"><label for="sp-msg" class="sp-req">Mensaje para mercadeo</label>' +
          '<textarea id="sp-msg" name="comentario" class="sp-textarea" rows="3" maxlength="' + SP.limites.solicitud + '" placeholder="Ej.: Ya corregi el Excel con el codigo faltante."></textarea>' +
          '<div class="sp-between"><span class="sp-field__help">Cuente que corrigio o respondio.</span><span class="sp-contador" data-contador-msg>0 / ' + SP.limites.solicitud + '</span></div></div>' : '') +
      '</form>');

    f.drawer.pie('<span class="sp-grow" data-estado-envio></span><button type="button" class="sp-btn sp-btn--ghost" data-cerrar>Cancelar</button>' +
      '<button type="button" class="sp-btn sp-btn--primary" data-enviar>' + SP.icono('arrow') + (ed ? 'Reenviar a mercadeo' : 'Enviar solicitud') + '</button>');
    const $pie = f.drawer.$el.find('.sp-drawer__foot');

    // Adjuntos
    if (f.cargador) { f.cargador.desconectar(); }
    f.cargador = new SP.Cargador({
      extensiones: extAdjuntos, maxMb: cat.adjuntos.max_mb, maxArchivos: cat.adjuntos.max_por_solicitud,
      alCambiar: function () { f.sucio = true; pintarAdjuntos(); }
    });
    // Al corregir, los adjuntos que ya tenia cuentan para el maximo; se pueden quitar uno a uno
    f.retirar = {};
    f.existentes = ed ? ed.adjuntos.filter(function (a) { return !a.COMENTARIO_ID && +a.ES_PLANTILLA !== 1; }) : [];
    const pintarAdjuntos = function () {
      const quedan = f.existentes.filter(function (a) { return !f.retirar[a.ID]; });
      f.cargador.opciones.maxArchivos = Math.max(0, cat.adjuntos.max_por_solicitud - quedan.length);
      $b.find('[data-lista-existentes]').html(quedan.map(function (a) { return SP.archivoChip(a, { quitar: a.ID }); }).join(''));
      $b.find('[data-lista-adjuntos]').html(f.cargador.html());
      $b.find('[data-cuenta-adjuntos]').text((quedan.length + f.cargador.archivos.length) + ' de ' + cat.adjuntos.max_por_solicitud);
    };
    f.pintarAdjuntos = pintarAdjuntos;
    $b.on('click', '[data-lista-existentes] [data-quitar]', function (e) {
      e.preventDefault(); e.stopPropagation();
      f.retirar[$(this).data('quitar')] = true; f.sucio = true; pintarAdjuntos();
    });
    pintarAdjuntos();
    // Ctrl+V funciona en cualquier parte de la pantalla mientras este abierto el formulario
    f.cargador.conectar($b.find('[data-drop-adjuntos]'), $b.find('[data-input-adjuntos]'), $(document));
    $b.on('click', '[data-lista-adjuntos] [data-quitar]', function (e) { e.preventDefault(); f.cargador.quitar($(this).data('quitar')); });

    $b.on('click', '[data-cambiar-tipo]', function () { pasoTipo(f); });
    $b.on('input', 'input,textarea', function () { f.sucio = true; });
    $b.on('change', '[name=asociado_evento]', function () {
      f.sucio = true;
      const si = this.value === '1';
      $b.find('[data-campo-evento]').prop('hidden', !si);
      if (!si) { $b.find('[name=evento_id]').val(''); }
      // Solo hay un evento vigente: queda elegido
      else if ((st.cat.eventos || []).length === 1) { $b.find('[name=evento_id]').val(st.cat.eventos[0].ID); }
    });
    SP.contador($b.find('[name=observacion]'), $b.find('[data-contador]'), SP.limites.solicitud);
    // La fecha final no puede ser anterior a la inicial
    $b.on('change', '[name=fecha_inicio]', function () {
      const $fin = $b.find('[name=fecha_fin]');
      $fin.attr('min', this.value || SP.fmt.hoy());
      if ($fin.val() && this.value && $fin.val() < this.value) { $fin.val(this.value); }
    });

    if (t.REQUIERE_EXCEL) { eventosExcel(f, $b, plantilla); }

    if (ed) {
      // Valores actuales de la solicitud
      const s = ed.solicitud;
      f.fechaInicioOriginal = String(s.FECHA_INICIO || '').slice(0, 10);
      $b.find('[name=asunto]').val(s.ASUNTO);
      $b.find('[name=observacion]').val(s.OBSERVACION).trigger('input');
      $b.find('[name=fecha_inicio]').val(f.fechaInicioOriginal);
      $b.find('[name=fecha_fin]').attr('min', f.fechaInicioOriginal).val(String(s.FECHA_FIN || '').slice(0, 10));
      SP.contador($b.find('[name=comentario]'), $b.find('[data-contador-msg]'), SP.limites.solicitud);
      f.sucio = false;
    }

    $pie.on('click', '[data-enviar]', function () { enviar(f, $b, $pie, adjuntoObligatorio); });
    $b.find(ed ? '[name=comentario]' : '[name=asunto]').trigger('focus');
  }

  function ultimaDevolucion(d) {
    const lista = d.comentarios.filter(function (c) { return c.TIPO === 'DEVOLUCION'; });
    return lista.length ? lista[lista.length - 1] : null;
  }

  /* ------------------------- Evento comercial ------------------------- */

  /** Toda solicitud indica si esta asociada a un evento comercial; si es asi, cual. */
  function seccionEvento(cat) {
    const eventos = cat.eventos || [];
    return '<div class="sp-field"><span class="sp-label sp-req">¿Esta asociada a un evento comercial?</span>' +
        '<div class="sp-opciones" role="radiogroup">' +
          '<label class="sp-opcion"><input type="radio" name="asociado_evento" value="1"' + (eventos.length ? '' : ' disabled') + '><span>Si</span></label>' +
          '<label class="sp-opcion"><input type="radio" name="asociado_evento" value="0"><span>No</span></label>' +
        '</div>' +
        (eventos.length ? '<div class="sp-field__help">Solo se muestra el evento comercial activo hoy.</div>' : '<div class="sp-field__help">No hay un evento comercial activo hoy para su organizacion.</div>') +
      '</div>' +
      '<div class="sp-field" data-campo-evento hidden><label for="sp-evento" class="sp-req">Evento comercial</label>' +
        '<select id="sp-evento" name="evento_id" class="sp-select"><option value="">Seleccione el evento</option>' +
        eventos.map(function (e) {
          const vigencia = e.FECHA_INICIO ? ' (' + SP.fmt.fecha(e.FECHA_INICIO, false) + (e.FECHA_FIN ? ' - ' + SP.fmt.fecha(e.FECHA_FIN, false) : '') + ')' : '';
          return '<option value="' + e.ID + '">' + SP.esc(e.NOMBRE + vigencia) + '</option>';
        }).join('') +
      '</select></div>';
  }

  /* ---------------------------- Excel -------------------------------- */

  function seccionExcel(plantilla, cat, ed) {
    const actual = ed ? ed.adjuntos.filter(function (a) { return !a.COMENTARIO_ID && +a.ES_PLANTILLA === 1; })[0] : null;
    return '<div class="sp-field" data-campo-excel><div class="sp-between"><span class="sp-label ' + (ed ? '' : 'sp-req') + '">' + (ed ? 'Volver a montar el Excel de ' : 'Archivo Excel de ') + SP.esc(plantilla.nombre.toLowerCase()) + (ed ? ' <span class="sp-muted">· opcional</span>' : '') + '</span>' +
      '<button type="button" class="sp-btn sp-btn--sm" data-plantilla>' + SP.icono('download') + 'Descargar plantilla</button></div>' +
      '<input type="hidden" name="archivo_excel">' +
      (ed ? '<div class="sp-alert sp-alert--info" style="align-items:center">' + SP.icono('file') + '<div style="flex:1;min-width:0">Archivo actual: ' +
        (actual ? SP.archivoChip(actual) : '<b>' + ed.detalle.length + ' registros</b>') + '<br><small>Si no carga uno nuevo, se conserva el actual. Si lo carga, reemplaza al anterior y a todo su detalle.</small></div></div>' : '') +
      '<div class="sp-field__help">Columnas: ' + plantilla.columnas.map(function (c) { return '<b>' + SP.esc(c.titulo) + '</b>'; }).join(', ') +
      '. La descripcion de cada material se toma automaticamente del maestro.</div>' +
      '<label class="sp-drop" data-drop-excel tabindex="0">' + SP.icono('upload') +
        '<div class="sp-drop__title">' + (ed ? 'Arrastre el nuevo archivo Excel o haga clic para seleccionarlo' : 'Arrastre el archivo Excel o haga clic para seleccionarlo') + '</div>' +
        '<div class="sp-drop__hint">.xlsx o .xls · maximo ' + cat.max_filas_excel + ' filas</div>' +
        '<input type="file" data-input-excel accept=".xlsx,.xls"></label>' +
      '<div data-resultado-excel></div></div>';
  }

  function eventosExcel(f, $b, plantilla) {
    const $zona = $b.find('[data-drop-excel]');
    const procesar = function (files) {
      const file = files && files[0];
      if (!file) { return; }
      const ext = file.name.split('.').pop().toLowerCase();
      if (st.cat.adjuntos.ext_plantilla.indexOf(ext) === -1) { SP.toast('Seleccione un archivo .xlsx o .xls', 'error'); return; }
      if (file.size / 1048576 > st.cat.adjuntos.max_mb) { SP.toast('El archivo supera ' + st.cat.adjuntos.max_mb + ' MB', 'error'); return; }
      f.excel = file;
      f.analisis = null;
      f.sucio = true;
      analizarExcel(f, $b, plantilla);
    };
    $b.on('click', '[data-plantilla]', function () {
      try { SP.excel.descargarPlantilla(plantilla); } catch (e) { SP.toast(e.message, 'error'); }
    });
    $zona.on('dragover', function (e) { e.preventDefault(); $zona.addClass('is-over'); })
      .on('dragleave drop', function () { $zona.removeClass('is-over'); })
      .on('drop', function (e) { e.preventDefault(); procesar(e.originalEvent.dataTransfer.files); });
    $b.find('[data-input-excel]').on('change', function () { procesar(this.files); this.value = ''; });
    $b.on('click', '[data-quitar-excel]', function (e) {
      e.preventDefault();
      f.excel = null; f.analisis = null;
      $b.find('[data-resultado-excel]').empty();
      $zona.prop('hidden', false);
    });
  }

  function analizarExcel(f, $b, plantilla) {
    const $r = $b.find('[data-resultado-excel]');
    const $zona = $b.find('[data-drop-excel]');
    $zona.prop('hidden', true);
    $r.html('<div class="sp-alert sp-alert--info"><span class="sp-spin"></span>Leyendo y validando "' + SP.esc(f.excel.name) + '" contra el maestro de materiales...</div>');

    SP.excel.leer(f.excel, plantilla.columnas)
      .then(function (lectura) {
        f.filasLeidas = lectura.filas;
        return SP.api('analizar_detalle', { tipo_id: f.tipo.ID, filas: JSON.stringify(lectura.filas) });
      })
      .then(function (an) {
        f.analisis = an;
        pintarAnalisis(f, $r, an);
      }, function (err) {
        f.analisis = null;
        $r.html('<div class="sp-alert sp-alert--err">' + SP.icono('alert') + '<div><b>No se pudo procesar el archivo.</b><br>' + SP.esc(err.message) +
          '</div></div><button type="button" class="sp-btn sp-btn--sm" data-quitar-excel>Elegir otro archivo</button>');
      });
  }

  function pintarAnalisis(f, $r, an) {
    const generales = an.errores.filter(function (e) { return !e.fila; });
    const porFila = an.errores.filter(function (e) { return e.fila; });
    const filasConError = {};
    porFila.forEach(function (e) { filasConError[e.fila] = true; });
    const nErr = Object.keys(filasConError).length;

    let html = '<div class="sp-files" style="margin-top:0">' + SP.archivoChip({ nombre: f.excel.name, extension: f.excel.name.split('.').pop(), tamano_kb: Math.ceil(f.excel.size / 1024) }) +
      '<button type="button" class="sp-btn sp-btn--ghost sp-btn--sm" data-quitar-excel>' + SP.icono('refresh') + 'Cambiar archivo</button></div>';

    html += '<div class="sp-check">' +
      '<div class="sp-check__item"><div class="sp-check__num">' + an.total + '</div><div class="sp-check__lbl">Filas leidas</div></div>' +
      '<div class="sp-check__item sp-check__item--ok"><div class="sp-check__num">' + Math.max(0, an.total - nErr) + '</div><div class="sp-check__lbl">Filas validas</div></div>' +
      '<div class="sp-check__item ' + (nErr ? 'sp-check__item--err' : '') + '"><div class="sp-check__num">' + nErr + '</div><div class="sp-check__lbl">Filas con error</div></div>' +
      (an.advertencias.length ? '<div class="sp-check__item sp-check__item--warn"><div class="sp-check__num">' + an.advertencias.length + '</div><div class="sp-check__lbl">Advertencias</div></div>' : '') +
    '</div>';

    if (an.valido) {
      html += '<div class="sp-alert sp-alert--ok">' + SP.icono('check') + 'El archivo es valido y esta listo para enviarse.' + (an.advertencias.length ? ' Revise las advertencias resaltadas.' : '') + '</div>';
    } else {
      html += '<div class="sp-alert sp-alert--err">' + SP.icono('alert') + '<div><b>Corrija el archivo y vuelva a cargarlo.</b>' +
        (generales.length ? '<ul>' + generales.map(function (e) { return '<li>' + SP.esc(e.mensaje) + '</li>'; }).join('') + '</ul>' : ' Las filas con error estan resaltadas en rojo.') + '</div></div>';
    }
    if (an.filas.length) {
      html += SP.excel.tablaDetalle(an.plantilla, an.filas, porFila, an.advertencias);
    }
    $r.html(html);
  }

  /* ---------------------------- Envio -------------------------------- */

  function enviar(f, $b, $pie, adjuntoObligatorio) {
    const $form = $b.find('[data-form]');
    const ed = f.edicion ? f.edicion.d : null;
    const datos = {
      asunto: $.trim($form.find('[name=asunto]').val()),
      observacion: $.trim($form.find('[name=observacion]').val()),
      fecha_inicio: $form.find('[name=fecha_inicio]').val() || '',
      fecha_fin: $form.find('[name=fecha_fin]').val() || '',
      asociado_evento: $form.find('[name=asociado_evento]:checked').val() || '',
      evento_id: $form.find('[name=evento_id]').val() || '',
      comentario: $.trim($form.find('[name=comentario]').val() || '')
    };
    const totalAdjuntos = f.existentes.filter(function (a) { return !f.retirar[a.ID]; }).length + f.cargador.archivos.length;
    const errores = {};
    if (datos.asunto.length < 5) { errores.asunto = 'Escriba un asunto de al menos 5 caracteres'; }
    if (datos.observacion.length < 10) { errores.observacion = 'Describa el caso con al menos 10 caracteres'; }
    if (!datos.fecha_inicio) { errores.fecha_inicio = 'Indique la fecha inicial'; }
    else if (datos.fecha_inicio < SP.fmt.hoy() && datos.fecha_inicio !== f.fechaInicioOriginal) { errores.fecha_inicio = 'La fecha inicial no puede ser anterior a hoy'; }
    if (!datos.fecha_fin) { errores.fecha_fin = 'Indique la fecha final'; }
    else if (datos.fecha_inicio && datos.fecha_fin < datos.fecha_inicio) { errores.fecha_fin = 'La fecha final no puede ser anterior a la inicial'; }
    if (ed && datos.comentario.length < 5) { errores.comentario = 'Escriba el mensaje para mercadeo (minimo 5 caracteres)'; }
    if (!ed && datos.asociado_evento === '') { errores.asociado_evento = 'Indique si la solicitud esta asociada a un evento comercial'; }
    if (!ed && datos.asociado_evento === '1' && !datos.evento_id) { errores.evento_id = 'Seleccione el evento comercial'; }
    if (!ed && f.tipo.REQUIERE_EXCEL && !f.excel) { errores.archivo_excel = 'Cargue el archivo Excel'; }
    if (adjuntoObligatorio && !totalAdjuntos) { errores.adjuntos = 'Adjunte al menos un archivo'; }
    SP.mostrarErrores($form, errores);
    if (Object.keys(errores).length) { return; }
    if (f.excel && (!f.analisis || !f.analisis.valido)) {
      SP.toast(f.analisis ? 'El archivo Excel tiene errores. Corrijalo antes de enviar.' : 'Espere a que termine la validacion del Excel', 'error');
      return;
    }

    const $btn = $pie.find('[data-enviar]');
    const $estado = $pie.find('[data-estado-envio]');
    const ruta = st.cat.adjuntos.ruta_ftp;
    f.enviando = true;
    SP.boton.cargando($btn, 'Enviando...');

    let excelSubido = null;
    const pasoExcel = f.excel
      ? (function () {
        $estado.text('Subiendo archivo Excel...');
        return SP.subirArchivo(f.excel, ruta).then(function (r) {
          excelSubido = { nombre: f.excel.name, ruta: r.ruta, url: r.url, tamano_kb: Math.ceil(f.excel.size / 1024) };
        });
      })()
      : Promise.resolve();

    pasoExcel
      .then(function () {
        return f.cargador.subir(ruta, function (i, n) { $estado.text('Subiendo adjunto ' + i + ' de ' + n + '...'); });
      })
      .then(function (adjuntos) {
        $estado.text(ed ? 'Reenviando solicitud...' : 'Registrando solicitud...');
        if (ed) {
          return SP.api('reenviar', {
            id: ed.solicitud.ID,
            comentario: datos.comentario,
            asunto: datos.asunto,
            observacion: datos.observacion,
            fecha_inicio: datos.fecha_inicio,
            fecha_fin: datos.fecha_fin,
            retirar_adjuntos: JSON.stringify(Object.keys(f.retirar).map(Number)),
            filas: excelSubido ? JSON.stringify(f.filasLeidas) : '',
            archivo_excel: excelSubido ? JSON.stringify(excelSubido) : '',
            adjuntos: JSON.stringify(adjuntos)
          });
        }
        return SP.api('crear', {
          tipo_id: f.tipo.ID,
          asunto: datos.asunto,
          observacion: datos.observacion,
          fecha_inicio: datos.fecha_inicio,
          fecha_fin: datos.fecha_fin,
          asociado_evento: datos.asociado_evento,
          evento_id: datos.asociado_evento === '1' ? datos.evento_id : '',
          filas: f.tipo.REQUIERE_EXCEL ? JSON.stringify(f.filasLeidas) : '',
          archivo_excel: excelSubido ? JSON.stringify(excelSubido) : '',
          adjuntos: JSON.stringify(adjuntos)
        });
      })
      .then(function (r) {
        f.enviando = false;
        f.sucio = false;
        f.drawer.cerrar();
        if (ed) { f.edicion.alTerminar(); return; }
        SP.toast('Solicitud #' + r.id + ' enviada a mercadeo', 'ok');
        st.filtros.estado = 'PENDIENTE';
        st.filtros.novedades = 0;
        st.$root.find('[data-estado]').attr('aria-selected', 'false').filter('[data-estado=PENDIENTE]').attr('aria-selected', 'true');
        listar();
      }, function (err) {
        f.enviando = false;
        SP.boton.restaurar($btn);
        $estado.text('');
        SP.toast(err.message, 'error');
        if (err.errores && !$.isArray(err.errores)) { SP.mostrarErrores($form, err.errores); }
        if ($.isArray(err.errores) && err.errores.length && f.analisis) {
          f.analisis.valido = false;
          f.analisis.errores = err.errores;
          pintarAnalisis(f, $b.find('[data-resultado-excel]'), f.analisis);
        }
      });
  }

})(window, jQuery);
