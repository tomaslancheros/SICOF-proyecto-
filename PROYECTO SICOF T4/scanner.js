"use strict";
const Scanner = (() => {
  let dlg, onRead;
  const q = s => dlg.querySelector(s);

  function decir(texto, ok) {
    const el = q(".msg");
    el.textContent = texto;
    el.className = "msg " + (ok ? "ok" : "err");
  }

  function crear() {
    dlg = document.createElement("dialog");
    dlg.innerHTML = `<div class="in"><h2></h2>
      <p class="msg" role="status"></p>
      <form class="grid" novalidate><label>O escribe el código<input autocomplete="off"></label>
        <div><button class="btn sec" type="submit">Aceptar</button></div></form>
      <p><button class="btn small" type="button" data-x>Terminar</button></p></div>`;
    document.body.append(dlg);
    q("[data-x]").onclick = () => dlg.close();
  }

  function abrir({titulo, numerico, alLeer}) {
    if (!dlg) crear();
    onRead = alLeer;
    const form = q("form"), input = q("input");
    q("h2").textContent = titulo;
    input.inputMode = numerico ? "numeric" : "text";
    input.value = "";
    decir("Cámara desactivada: requiere permiso del navegador. Ingresa el código manualmente.", false);

    form.onsubmit = e => {
      e.preventDefault();
      const cod = input.value.trim();
      if (!cod) return;
      const r = onRead(cod);
      decir(r.msg, r.ok);
      input.value = "";
      input.focus();
    };

    if (!dlg.open) dlg.showModal();
    setTimeout(() => input.focus(), 50);
  }

  return {abrir};
})();