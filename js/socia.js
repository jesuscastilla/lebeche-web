(function () {
  "use strict";

  var form = document.getElementById("formSocia");
  if (!form) return;

  var ts = document.getElementById("sociaTs");
  if (ts) ts.value = String(Date.now());

  var estado = document.getElementById("sociaEstado");
  var boton = document.getElementById("sociaEnviar");

  function mostrar(texto, ok) {
    estado.textContent = texto;
    estado.className = "socia__estado" + (ok ? " socia__estado--ok" : " socia__estado--error");
  }

  form.addEventListener("submit", function (ev) {
    ev.preventDefault();
    if (!form.checkValidity()) {
      mostrar("Revisa los campos marcados antes de enviar.", false);
      form.reportValidity();
      return;
    }
    var datos = {};
    new FormData(form).forEach(function (v, k) {
      if (k === "colaboracion") {
        datos.colaboracion = datos.colaboracion || [];
        datos.colaboracion.push(v);
      } else if (k !== "web" && k !== "ts") {
        datos[k] = v;
      }
    });
    boton.disabled = true;
    mostrar("Enviando…", true);

    fetch("api/socia.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ datos: datos, ts: ts ? ts.value : "" })
    })
      .then(function (r) {
        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
      })
      .then(function (res) {
        if (res.ok && res.j && res.j.ok) {
          mostrar(res.j.mensaje || "¡Gracias! Ya eres socia.", true);
          if (res.j.ya) return; // ya estaba: dejamos los datos por si quiere corregir
          form.reset();
          if (ts) ts.value = String(Date.now());
        } else {
          mostrar((res.j && res.j.error) || "No se pudo enviar. Inténtalo de nuevo o escríbenos a monderas@corrientelebeche.es", false);
        }
      })
      .catch(function () {
        mostrar("No se pudo enviar (¿problema de red?). Inténtalo de nuevo o escríbenos a monderas@corrientelebeche.es", false);
      })
      .finally(function () {
        boton.disabled = false;
      });
  });
})();
