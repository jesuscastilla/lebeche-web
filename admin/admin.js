(function () {
  "use strict";

  var csrf = document.body.getAttribute("data-csrf") || "";

  function h(tag, cls, text) {
    var el = document.createElement(tag);
    if (cls) el.className = cls;
    if (text != null) el.textContent = text;
    return el;
  }

  function input(tipo, cls, valor, placeholder) {
    var el = document.createElement("input");
    el.type = tipo;
    if (cls) el.className = cls;
    if (valor != null) el.value = valor;
    if (placeholder) el.placeholder = placeholder;
    return el;
  }

  function textarea(cls, valor, placeholder) {
    var el = document.createElement("textarea");
    if (cls) el.className = cls;
    if (valor != null) el.value = valor;
    if (placeholder) el.placeholder = placeholder;
    return el;
  }

  // Textarea grande con límite de caracteres y contador
  function textareaLim(cls, valor, placeholder, max) {
    var env = h("div", "campo__env");
    var el = textarea(cls, valor, placeholder);
    el.maxLength = max;
    el.classList.add("campo__textarea");
    env.appendChild(el);
    var cont = h("span", "campo__contador", String((valor || "").length) + "/" + max);
    el.addEventListener("input", function () { cont.textContent = el.value.length + "/" + max; });
    env.appendChild(cont);
    return env;
  }

  function select(cls, opciones, valor) {
    var el = document.createElement("select");
    el.className = cls;
    opciones.forEach(function (v) {
      var o = document.createElement("option");
      o.value = v;
      o.textContent = v;
      if (v === valor) o.selected = true;
      el.appendChild(o);
    });
    return el;
  }

  function campo(etiqueta, control) {
    var div = h("div", "campo");
    div.appendChild(h("label", "campo__label", etiqueta));
    div.appendChild(control);
    return div;
  }

  function fila() { return h("div", "fila"); }

  function botonQuitar() {
    var b = h("button", "btn btn--quitar", "Quitar");
    b.type = "button";
    b.addEventListener("click", function () { b.closest(".fila").remove(); });
    return b;
  }

  var datos = { programacion: null, noticias: null, apps: null, datos: null, contenido: null, mantenimiento: null };

  function get(tipo) {
    return fetch("../data/" + tipo + ".json", { cache: "no-cache" })
      .then(function (r) { if (!r.ok) throw new Error("no ok"); return r.json(); })
      .catch(function () { return null; });
  }

  function vacioProgramacion() { return { viernes: { titulo: "", texto: "" }, proximos: [] }; }
  function vacioContenido() {
    return { hero: {}, asociacion: { tarjetas: [] }, programacion: {}, noticias: {}, apps: {},
      barrioteca: { pasos: [] }, diplotech: { puntos: [], boton: {} }, haztesocia: {}, ubicacion: {}, contacto: {}, pie: {},
      secciones: { visibles: ["asociacion", "programacion", "noticias", "apps", "barrioteca", "haztesocia", "diplotech", "ubicacion", "contacto"], extras: [] } };
  }

  function cargar() {
    return Promise.all([get("programacion"), get("noticias"), get("apps"), get("datos"), get("contenido"), get("mantenimiento")])
      .then(function (r) {
        datos.programacion = r[0] || vacioProgramacion();
        datos.noticias = r[1] || [];
        datos.apps = r[2] || [];
        datos.datos = r[3] || { asociacion: {}, ubicacion: {}, contacto: [] };
        datos.contenido = r[4] || vacioContenido();
        datos.mantenimiento = r[5] || { activo: false, titulo: "", mensaje: "" };
        renderProgramacion();
        renderNoticias();
        renderApps();
        renderDatos();
        renderContenido();
        renderMantenimiento();
      });
  }

  function estado(texto, ok) {
    var el = document.getElementById("estado");
    el.textContent = texto;
    el.className = "admin__estado " + (ok ? "ok" : "error");
    clearTimeout(estado._t);
    estado._t = setTimeout(function () { el.className = "admin__estado"; el.textContent = ""; }, 3500);
  }

  function guardar(tipo, data, extra) {
    var fd = new FormData();
    fd.append("csrf", csrf);
    fd.append("tipo", tipo);
    fd.append("data", JSON.stringify(data));
    if (extra) {
      Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); });
    }
    fetch("guardar.php", { method: "POST", body: fd })
      .then(function (r) { return r.text().then(function (t) { return { ok: r.ok, texto: t }; }); })
      .then(function (res) { estado(res.ok ? "Guardado correctamente" : ("Error: " + res.texto), res.ok); })
      .catch(function () { estado("No se pudo guardar (¿está activo el servidor PHP?)", false); });
  }

  // ---- Pestañas ----
  var tabs = document.querySelectorAll(".admin__tab");
  tabs.forEach(function (tab) {
    tab.addEventListener("click", function () {
      tabs.forEach(function (t) { t.classList.remove("activo"); });
      tab.classList.add("activo");
      document.querySelectorAll(".admin__panel").forEach(function (p) { p.classList.remove("activo"); });
      document.getElementById("panel-" + tab.getAttribute("data-tab")).classList.add("activo");
    });
  });

  document.querySelectorAll("[data-save]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      var tipo = btn.getAttribute("data-save");
      var problemas = marcarCampos(tipo);
      if (problemas.length) {
        estado("Revisa antes de guardar: " + problemas.join(" · "), false);
        return;
      }
      var data = null;
      var extra = null;
      if (tipo === "programacion") data = recogerProgramacion();
      else if (tipo === "noticias") data = recogerNoticias();
      else if (tipo === "apps") data = recogerApps();
      else if (tipo === "datos") data = recogerDatos();
      else if (tipo === "contenido") data = recogerContenido();
      else if (tipo === "mantenimiento") {
        var clave = prompt("Contraseña de mantenimiento:");
        if (clave === null || clave === "") {
          estado("No se guardó: falta la contraseña de mantenimiento", false);
          return;
        }
        data = recogerMantenimiento();
        extra = { clave_mant: clave };
      }
      if (data !== null) guardar(tipo, data, extra);
    });
  });

  function marcarCampos(tipo) {
    var problemas = [];
    var panelId = tipo === "noticias" ? "form-noticias" : "form-programacion";
    var panel = document.getElementById(panelId);
    if (!panel) return problemas;
    var etiqueta = tipo === "noticias" ? "noticia" : "actividad";

    panel.querySelectorAll(".fila").forEach(function (f, idx) {
      f.classList.remove("fila--error");
      var campoFecha = f.querySelector(".fila__fecha");
      var campoTitulo = f.querySelector(".fila__titulo");
      var fecha = campoFecha ? campoFecha.value.trim() : "";
      var titulo = campoTitulo ? campoTitulo.value.trim() : "";

      if (!fecha && !titulo) return;

      var faltan = [];
      if (!fecha) faltan.push("fecha");
      if (!titulo) faltan.push("título");

      if (faltan.length) {
        f.classList.add("fila--error");
        problemas.push(etiqueta + " " + (idx + 1) + ": falta " + faltan.join(" y "));
      }
    });
    return problemas;
  }

  // ---- Programación ----
  function renderProgramacion() {
    var p = datos.programacion;
    var cont = document.getElementById("form-programacion");
    cont.innerHTML = "";

    cont.appendChild(campo("Título del aviso de los viernes", input("text", "campo__control viernes-titulo", p.viernes.titulo)));
    cont.appendChild(campo("Texto del aviso de los viernes", textarea("campo__control viernes-texto", p.viernes.texto)));

    cont.appendChild(h("div", "editor__titulo", "Próximos días"));
    var lista = h("div", "editor");
    (p.proximos || []).forEach(function (ev) { lista.appendChild(filaEvento(ev)); });
    cont.appendChild(lista);

    var anadir = h("button", "btn btn--anadir", "＋ Añadir evento");
    anadir.type = "button";
    anadir.addEventListener("click", function () { lista.appendChild(filaEvento({})); });
    cont.appendChild(anadir);
  }

  function filaEvento(ev) {
    ev = ev || {};
    var f = fila();
    f.appendChild(campo("Fecha", input("date", "campo__control fila__fecha", ev.fecha || "")));
    f.appendChild(campo("Hasta (opcional)", input("date", "campo__control fila__fechaFin", ev.fechaFin || "")));
    f.appendChild(campo("Hora", input("time", "campo__control fila__hora", ev.hora || "")));
    f.appendChild(campo("Hora fin", input("time", "campo__control fila__horaFin", ev.horaFin || "")));
    f.appendChild(campo("Título", input("text", "campo__control fila__titulo fila--ancha", ev.titulo || "", "Título")));
    f.appendChild(campo("Etiqueta", input("text", "campo__control fila__etiqueta", ev.etiqueta || "", "Taller, Actividad…")));
    f.appendChild(campo("Descripción (máx. 300)", textareaLim("campo__control fila__texto fila--ancha", ev.texto || "", "Descripción", 300)));
    f.appendChild(campo("Lugar", input("text", "campo__control fila__lugar fila--ancha", ev.lugar || "", "Espacio vecinal Acalencá, Salobreña")));
    f.appendChild(botonQuitar());
    return f;
  }

  function recogerProgramacion() {
    var cont = document.getElementById("form-programacion");
    var viernes = {
      titulo: cont.querySelector(".viernes-titulo").value,
      texto: cont.querySelector(".viernes-texto").value
    };
    var proximos = [];
    cont.querySelectorAll(".fila").forEach(function (f) {
      var fecha = f.querySelector(".fila__fecha").value;
      var fechaFin = f.querySelector(".fila__fechaFin").value;
      var hora = f.querySelector(".fila__hora").value;
      var horaFin = f.querySelector(".fila__horaFin").value;
      var titulo = f.querySelector(".fila__titulo").value;
      var etiqueta = f.querySelector(".fila__etiqueta").value;
      var texto = f.querySelector(".fila__texto").value;
      var lugar = f.querySelector(".fila__lugar").value;
      if (fecha || titulo) {
        proximos.push({ fecha: fecha, fechaFin: fechaFin, hora: hora, horaFin: horaFin, titulo: titulo, etiqueta: etiqueta, texto: texto, lugar: lugar });
      }
    });
    return { viernes: viernes, proximos: proximos };
  }

  // ---- Noticias ----
  function renderNoticias() {
    var cont = document.getElementById("form-noticias");
    cont.innerHTML = "";
    var lista = h("div", "editor");
    (datos.noticias || []).forEach(function (n) { lista.appendChild(filaNoticia(n)); });
    cont.appendChild(lista);
    var anadir = h("button", "btn btn--anadir", "＋ Añadir noticia");
    anadir.type = "button";
    anadir.addEventListener("click", function () { lista.appendChild(filaNoticia({})); });
    cont.appendChild(anadir);
  }

  function filaNoticia(n) {
    n = n || {};
    var f = fila();
    f.appendChild(campo("Título", input("text", "campo__control fila__titulo fila--ancha", n.titulo || "", "Título")));
    f.appendChild(campo("Categoría", input("text", "campo__control fila__categoria", n.categoria || "", "Lebeche, Barrioteca, Apps…")));
    f.appendChild(campo("Fecha", input("date", "campo__control fila__fecha", n.fecha || "")));
    f.appendChild(campo("Texto (máx. 600)", textareaLim("campo__control fila__texto fila--ancha", n.texto || "", "Texto", 600)));

    var chk = input("checkbox", "fila__destacada", null);
    chk.checked = !!n.destacada;
    var lab = h("label", "campo__check", "");
    lab.appendChild(chk);
    lab.appendChild(h("span", "", " Marcar como destacada"));
    f.appendChild(lab);
    f.appendChild(botonQuitar());
    return f;
  }

  function recogerNoticias() {
    var cont = document.getElementById("form-noticias");
    var out = [];
    cont.querySelectorAll(".fila").forEach(function (f) {
      var titulo = f.querySelector(".fila__titulo").value;
      var categoria = f.querySelector(".fila__categoria").value;
      var fecha = f.querySelector(".fila__fecha").value;
      var texto = f.querySelector(".fila__texto").value;
      var destacada = f.querySelector(".fila__destacada").checked;
      if (titulo || fecha) {
        out.push({ titulo: titulo, categoria: categoria, fecha: fecha, texto: texto, destacada: destacada });
      }
    });
    return out;
  }

  // ---- Apps ----
  function renderApps() {
    var cont = document.getElementById("form-apps");
    cont.innerHTML = "";
    var lista = h("div", "editor");
    (datos.apps || []).forEach(function (a) { lista.appendChild(filaApp(a)); });
    cont.appendChild(lista);
    var anadir = h("button", "btn btn--anadir", "＋ Añadir app");
    anadir.type = "button";
    anadir.addEventListener("click", function () { lista.appendChild(filaApp({})); });
    cont.appendChild(anadir);
  }

  function filaApp(a) {
    a = a || {};
    var f = fila();
    f.appendChild(campo("Nombre", input("text", "campo__control fila__nombre", a.nombre || "", "Nombre")));
    f.appendChild(campo("Emoji", input("text", "campo__control fila__emoji", a.emoji || "", "📚")));
    f.appendChild(campo("Descripción (máx. 300)", textareaLim("campo__control fila__desc fila--ancha", a.descripcion || "", "Descripción", 300)));
    f.appendChild(campo("Estado", select("campo__control fila__estado", ["activa", "proximamente"], a.estado || "proximamente")));
    f.appendChild(campo("URL (solo si está activa)", input("text", "campo__control fila__url", a.url || "", "https://…")));
    f.appendChild(campo("Texto del botón (solo si está activa)", input("text", "campo__control fila__boton", a.boton || "", "Usar la aplicación ↗")));
    f.appendChild(campo("Aviso (solo si no está activa)", input("text", "campo__control fila__aviso", a.aviso || "", "En preparación")));
    f.appendChild(campo("Etiquetas (separadas por coma)", input("text", "campo__control fila__etiquetas fila--ancha", (a.etiquetas || []).join(", "), "Web, Android, iPhone/iPad")));
    f.appendChild(botonQuitar());
    return f;
  }

  function recogerApps() {
    var cont = document.getElementById("form-apps");
    var out = [];
    cont.querySelectorAll(".fila").forEach(function (f) {
      var nombre = f.querySelector(".fila__nombre").value;
      if (!nombre) return;
      var etiquetas = f.querySelector(".fila__etiquetas").value.split(",").map(function (s) { return s.trim(); }).filter(Boolean);
      out.push({
        nombre: nombre,
        emoji: f.querySelector(".fila__emoji").value,
        descripcion: f.querySelector(".fila__desc").value,
        estado: f.querySelector(".fila__estado").value,
        url: f.querySelector(".fila__url").value,
        boton: f.querySelector(".fila__boton").value,
        aviso: f.querySelector(".fila__aviso").value,
        etiquetas: etiquetas
      });
    });
    return out;
  }

  // ---- Datos (contacto y ubicación) ----
  function renderDatos() {
    var d = datos.datos;
    var cont = document.getElementById("form-datos");
    cont.innerHTML = "";
    var a = d.asociacion || {};
    var u = d.ubicacion || {};

    cont.appendChild(h("div", "seccion", "Asociación"));
    cont.appendChild(campo("Nombre", input("text", "campo__control datos-nombre", a.nombre || "", "Lebeche")));
    cont.appendChild(campo("Tipo", input("text", "campo__control datos-tipo", a.tipo || "", "Asociación cultural y vecinal")));
    cont.appendChild(campo("Localidad", input("text", "campo__control datos-localidad", a.localidad || "", "Salobreña (Granada)")));

    cont.appendChild(h("div", "seccion", "Ubicación"));
    cont.appendChild(campo("Dirección", input("text", "campo__control datos-direccion", u.direccion || "")));
    cont.appendChild(campo("Localidad", input("text", "campo__control datos-localidad-ubi", u.localidad || "")));
    cont.appendChild(campo("Provincia", input("text", "campo__control datos-provincia", u.provincia || "")));
    cont.appendChild(campo("Código postal", input("text", "campo__control datos-cp", u.cp || "")));
    cont.appendChild(campo("País", input("text", "campo__control datos-pais", u.pais || "España")));
    cont.appendChild(campo("Búsqueda para el mapa", input("text", "campo__control datos-mapa", u.consultaMapa || "", "Calle Santa Cruz 8, 18680 Salobreña, Granada, España")));
    cont.appendChild(campo("Nota", textarea("campo__control datos-nota", u.nota || "")));

    cont.appendChild(h("div", "seccion", "Contacto"));
    var lista = h("div", "editor");
    (d.contacto || []).forEach(function (c) { lista.appendChild(filaContacto(c)); });
    cont.appendChild(lista);
    var anadir = h("button", "btn btn--anadir", "＋ Añadir contacto");
    anadir.type = "button";
    anadir.addEventListener("click", function () { lista.appendChild(filaContacto({})); });
    cont.appendChild(anadir);
  }

  function filaContacto(c) {
    c = c || {};
    var f = fila();
    f.appendChild(campo("Icono (emoji)", input("text", "campo__control fila__icono", c.icono || "", "📸")));
    f.appendChild(campo("Nombre", input("text", "campo__control fila__nombre", c.nombre || "", "Instagram…")));
    f.appendChild(campo("Valor", input("text", "campo__control fila__valor", c.valor || "", "@usuario")));
    f.appendChild(campo("URL", input("text", "campo__control fila__url", c.url || "", "https://…")));
    f.appendChild(campo("Descripción", input("text", "campo__control fila__desc fila--ancha", c.desc || "", "")));
    f.appendChild(botonQuitar());
    return f;
  }

  function recogerDatos() {
    var cont = document.getElementById("form-datos");
    var contacto = [];
    cont.querySelectorAll(".fila").forEach(function (f) {
      var nombre = f.querySelector(".fila__nombre").value;
      var valor = f.querySelector(".fila__valor").value;
      if (!nombre && !valor) return;
      contacto.push({
        icono: f.querySelector(".fila__icono").value,
        nombre: nombre,
        valor: valor,
        url: f.querySelector(".fila__url").value,
        desc: f.querySelector(".fila__desc").value
      });
    });

    return {
      asociacion: {
        nombre: cont.querySelector(".datos-nombre").value,
        tipo: cont.querySelector(".datos-tipo").value,
        localidad: cont.querySelector(".datos-localidad").value
      },
      ubicacion: {
        direccion: cont.querySelector(".datos-direccion").value,
        localidad: cont.querySelector(".datos-localidad-ubi").value,
        provincia: cont.querySelector(".datos-provincia").value,
        cp: cont.querySelector(".datos-cp").value,
        pais: cont.querySelector(".datos-pais").value,
        consultaMapa: cont.querySelector(".datos-mapa").value,
        nota: cont.querySelector(".datos-nota").value
      },
      contacto: contacto
    };
  }

  // ---- Textos de la web (contenido) ----
  function seccionTexto(cont, key, s) {
    s = s || {};
    cont.appendChild(h("div", "seccion", key.charAt(0).toUpperCase() + key.slice(1)));
    cont.appendChild(campo("Etiqueta", input("text", "campo__control c-" + key + "-etiqueta", s.etiqueta || "", "La asociación")));
    cont.appendChild(campo("Título", input("text", "campo__control c-" + key + "-titulo", s.titulo || "", "Un proyecto")));
    cont.appendChild(campo("Palabra/s destacadas (en cursiva)", input("text", "campo__control c-" + key + "-em", s.em || "", "de barrio")));
    cont.appendChild(campo("Introducción (máx. 300)", textareaLim("campo__control c-" + key + "-intro", s.intro || "", "", 300)));
  }

  function filaTarjeta(t) {
    t = t || {};
    var f = fila();
    f.appendChild(campo("Icono (emoji)", input("text", "campo__control fila__icono", t.icono || "", "🏘️")));
    f.appendChild(campo("Título", input("text", "campo__control fila__titulo", t.titulo || "", "Vecinal y cercana")));
    f.appendChild(campo("Texto (máx. 200)", textareaLim("campo__control fila__texto fila--ancha", t.texto || "", "", 200)));
    f.appendChild(botonQuitar());
    return f;
  }

  function filaPaso(p) {
    p = p || {};
    var f = fila();
    f.appendChild(campo("Título", input("text", "campo__control fila__titulo", p.titulo || "", "Hazte socia")));
    f.appendChild(campo("Texto (máx. 200)", textareaLim("campo__control fila__texto fila--ancha", p.texto || "", "", 200)));
    f.appendChild(botonQuitar());
    return f;
  }

  function filaSeccionExtra(ex) {
    ex = ex || {};
    var f = fila();
    f.classList.add("fila--extra");
    f.appendChild(campo("Etiqueta", input("text", "campo__control x-etiqueta", ex.etiqueta || "", "Nueva sección")));
    f.appendChild(campo("Título", input("text", "campo__control x-titulo", ex.titulo || "", "Título")));
    f.appendChild(campo("Palabra/s destacadas", input("text", "campo__control x-em", ex.em || "", "")));
    f.appendChild(campo("Introducción (máx. 600)", textareaLim("campo__control x-intro fila--ancha", ex.intro || "", "", 600)));
    f.appendChild(botonQuitar());
    return f;
  }

  function renderContenido() {
    var c = datos.contenido;
    var cont = document.getElementById("form-contenido");
    cont.innerHTML = "";

    cont.appendChild(h("div", "seccion", "Portada (hero)"));
    cont.appendChild(campo("Línea superior", input("text", "campo__control c-hero-sobre", (c.hero || {}).sobre || "", "Asociación cultural…")));
    cont.appendChild(campo("Lema", input("text", "campo__control c-hero-lema", (c.hero || {}).lema || "", "Cultura, barrio y memoria")));
    cont.appendChild(campo("Texto (máx. 300)", textareaLim("campo__control c-hero-texto", (c.hero || {}).texto || "", "", 300)));

    seccionTexto(cont, "asociacion", c.asociacion);
    var tarj = h("div", "editor");
    tarj.id = "editor-tarjetas";
    ((c.asociacion && c.asociacion.tarjetas) || []).forEach(function (t) { tarj.appendChild(filaTarjeta(t)); });
    cont.appendChild(tarj);
    var btarj = h("button", "btn btn--anadir", "＋ Añadir tarjeta");
    btarj.type = "button";
    btarj.addEventListener("click", function () { tarj.appendChild(filaTarjeta({})); });
    cont.appendChild(btarj);

    seccionTexto(cont, "programacion", c.programacion);
    seccionTexto(cont, "noticias", c.noticias);
    seccionTexto(cont, "apps", c.apps);
    seccionTexto(cont, "ubicacion", c.ubicacion);
    seccionTexto(cont, "contacto", c.contacto);

    seccionTexto(cont, "barrioteca", c.barrioteca);
    var pasos = h("div", "editor");
    pasos.id = "editor-pasos";
    ((c.barrioteca && c.barrioteca.pasos) || []).forEach(function (p) { pasos.appendChild(filaPaso(p)); });
    cont.appendChild(pasos);
    var bpaso = h("button", "btn btn--anadir", "＋ Añadir paso");
    bpaso.type = "button";
    bpaso.addEventListener("click", function () { pasos.appendChild(filaPaso({})); });
    cont.appendChild(bpaso);

    // ---- DiploTech (sección destacada con enlace) ----
    var dt = c.diplotech || {};
    seccionTexto(cont, "diplotech", dt);
    var puntos = h("div", "editor");
    puntos.id = "editor-puntos";
    ((dt.puntos) || []).forEach(function (p) { puntos.appendChild(filaTarjeta(p)); });
    cont.appendChild(puntos);
    var bpun = h("button", "btn btn--anadir", "＋ Añadir punto");
    bpun.type = "button";
    bpun.addEventListener("click", function () { puntos.appendChild(filaTarjeta({})); });
    cont.appendChild(bpun);
    cont.appendChild(campo("Texto del botón", input("text", "campo__control c-diplotech-boton-texto", (dt.boton || {}).texto || "", "Visitar DiploTech ↗")));
    cont.appendChild(campo("URL del botón (https://…)", input("text", "campo__control c-diplotech-boton-url", (dt.boton || {}).url || "", "https://diplotech.es/")));
    cont.appendChild(campo("Nota al pie (máx. 140)", input("text", "campo__control c-diplotech-nota", dt.nota || "", "Servicio de Pelotxo (DiploTech) · …")));

    // ---- Hazte socia (textos de la sección con el formulario) ----
    seccionTexto(cont, "haztesocia", c.haztesocia || {});

    // ---- Secciones de la web (mostrar / ocultar / añadir / quitar) ----
    var secc = c.secciones || {};
    var vis = Array.isArray(secc.visibles) ? secc.visibles : ["asociacion", "programacion", "noticias", "apps", "barrioteca", "haztesocia", "diplotech", "ubicacion", "contacto"];

    cont.appendChild(h("div", "seccion", "Secciones de la web · mostrar u ocultar"));
    var visCont = h("div", "editor");
    [["asociacion", "Asociación"], ["programacion", "Programación"], ["noticias", "Noticias"], ["apps", "Apps"], ["barrioteca", "Barrioteca"], ["haztesocia", "Hazte socia"], ["diplotech", "DiploTech"], ["ubicacion", "Ubicación"], ["contacto", "Contacto"]].forEach(function (par) {
      var chk = input("checkbox", "s-visible-" + par[0], null);
      chk.checked = vis.indexOf(par[0]) !== -1;
      var lab = h("label", "campo__check", "");
      lab.appendChild(chk);
      lab.appendChild(h("span", "", " " + par[1]));
      visCont.appendChild(lab);
    });
    cont.appendChild(visCont);
    cont.appendChild(h("p", "admin__nota", "Las secciones desmarcadas no aparecen en la web (ni su enlace del menú)."));

    cont.appendChild(h("div", "seccion", "Secciones extra · añadir o quitar"));
    var extras = h("div", "editor");
    (Array.isArray(secc.extras) ? secc.extras : []).forEach(function (ex) { extras.appendChild(filaSeccionExtra(ex)); });
    cont.appendChild(extras);
    var bext = h("button", "btn btn--anadir", "＋ Añadir sección");
    bext.type = "button";
    bext.addEventListener("click", function () { extras.appendChild(filaSeccionExtra({})); });
    cont.appendChild(bext);
    cont.appendChild(h("p", "admin__nota", "Las secciones extra aparecen entre la Barrioteca y la ubicación. Quítalas con el botón «Quitar» de cada una."));

    cont.appendChild(h("div", "seccion", "Pie de página"));
    cont.appendChild(campo("Texto de marca (máx. 300)", textareaLim("campo__control c-pie-marca", (c.pie || {}).marca || "", "", 300)));
    cont.appendChild(campo("Créditos", input("text", "campo__control c-pie-creditos", (c.pie || {}).creditos || "", "Proyecto impulsado por Lebeche.")));
  }

  function recogerSeccion(key) {
    return {
      etiqueta: document.querySelector(".c-" + key + "-etiqueta").value,
      titulo: document.querySelector(".c-" + key + "-titulo").value,
      em: document.querySelector(".c-" + key + "-em").value,
      intro: document.querySelector(".c-" + key + "-intro").value
    };
  }

  function recogerListas(cont, tipo) {
    var out = [];
    var orden = { tarjetas: "editor-tarjetas", pasos: "editor-pasos", puntos: "editor-puntos" };
    var l = document.getElementById(orden[tipo] || ("editor-" + tipo));
    if (!l) return out;
    l.querySelectorAll(".fila").forEach(function (f) {
      var titulo = f.querySelector(".fila__titulo").value;
      var texto = f.querySelector(".fila__texto").value;
      if (titulo || texto) {
        out.push(tipo === "tarjetas" || tipo === "puntos"
          ? { icono: f.querySelector(".fila__icono").value, titulo: titulo, texto: texto }
          : { titulo: titulo, texto: texto });
      }
    });
    return out;
  }

  function recogerContenido() {
    var cont = document.getElementById("form-contenido");
    return {
      hero: {
        sobre: cont.querySelector(".c-hero-sobre").value,
        lema: cont.querySelector(".c-hero-lema").value,
        texto: cont.querySelector(".c-hero-texto").value
      },
      asociacion: Object.assign(recogerSeccion("asociacion"), { tarjetas: recogerListas(cont, "tarjetas") }),
      programacion: recogerSeccion("programacion"),
      noticias: recogerSeccion("noticias"),
      apps: recogerSeccion("apps"),
      ubicacion: recogerSeccion("ubicacion"),
      contacto: recogerSeccion("contacto"),
      barrioteca: Object.assign(recogerSeccion("barrioteca"), {
        pasos: recogerListas(cont, "pasos")
      }),
      diplotech: Object.assign(recogerSeccion("diplotech"), {
        puntos: recogerListas(cont, "puntos"),
        boton: {
          texto: cont.querySelector(".c-diplotech-boton-texto").value,
          url: cont.querySelector(".c-diplotech-boton-url").value
        },
        nota: cont.querySelector(".c-diplotech-nota").value
      }),
      haztesocia: recogerSeccion("haztesocia"),
      secciones: (function () {
        var visibles = ["asociacion", "programacion", "noticias", "apps", "barrioteca", "haztesocia", "diplotech", "ubicacion", "contacto"].filter(function (k) {
          var chk = cont.querySelector(".s-visible-" + k);
          return chk && chk.checked;
        });
        var extras = [];
        cont.querySelectorAll(".fila--extra").forEach(function (f) {
          var ex = {
            etiqueta: f.querySelector(".x-etiqueta").value,
            titulo: f.querySelector(".x-titulo").value,
            em: f.querySelector(".x-em").value,
            intro: f.querySelector(".x-intro").value
          };
          if (ex.etiqueta || ex.titulo || ex.intro) extras.push(ex);
        });
        return { visibles: visibles, extras: extras };
      })(),
      pie: {
        marca: cont.querySelector(".c-pie-marca").value,
        creditos: cont.querySelector(".c-pie-creditos").value
      }
    };
  }

  // ---- Mantenimiento ----
  function renderMantenimiento() {
    var m = datos.mantenimiento;
    var cont = document.getElementById("form-mantenimiento");
    cont.innerHTML = "";

    var chk = input("checkbox", "mant-activo", null);
    chk.checked = !!m.activo;
    var lab = h("label", "campo__check", "");
    lab.appendChild(chk);
    lab.appendChild(h("span", "", " Activar mantenimiento (bloquea web, Barrioteca y Nextcloud)"));
    cont.appendChild(lab);

    cont.appendChild(campo("Título del aviso", input("text", "campo__control mant-titulo", m.titulo || "", "Estamos haciendo mejoras…")));
    cont.appendChild(campo("Mensaje (máx. 600)", textareaLim("campo__control mant-mensaje", m.mensaje || "", "Volveremos en un rato. ¡Gracias por la paciencia!", 600)));

    var estado = h("p", "admin__nota", "Guardar con el interruptor activado bloquea la web, la Barrioteca y Nextcloud; al desactivarlo y guardar, se restablecen. Para activar o desactivar se pedirá una contraseña adicional.");
    cont.appendChild(estado);
  }

  function recogerMantenimiento() {
    var cont = document.getElementById("form-mantenimiento");
    return {
      activo: cont.querySelector(".mant-activo").checked,
      titulo: cont.querySelector(".mant-titulo").value,
      mensaje: cont.querySelector(".mant-mensaje").value
    };
  }

  // ---- Iniciar ----
  cargar();
})();



