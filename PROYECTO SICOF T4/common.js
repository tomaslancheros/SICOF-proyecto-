const API_BASE = "http://127.0.0.1:8000/api";

async function apiSyncProductos() {
  try {
    const r = await fetch(`${API_BASE}/productos`);
    if (r.ok) {
      const lista = await r.json();
      if (typeof Prod !== "undefined" && Prod.guardar) Prod.guardar(lista);
    }
  } catch (_) {}
}

async function apiGuardarCompra(pedidoData) {
  const payload = {
    cliente: pedidoData.cliente || "Cliente",
    fecha: pedidoData.fecha || new Date().toISOString().slice(0, 10),
    total: Number(pedidoData.total || 0),
    items: Array.isArray(pedidoData.items) ? pedidoData.items : []
  };
  try {
    const r = await fetch(`${API_BASE}/pedidos`, {
      method: "POST",
      headers: { "Content-Type": "application/json", "Accept": "application/json" },
      body: JSON.stringify(payload)
    });
    if (r.ok) return await r.json();
  } catch (_) {}
  const local = JSON.parse(localStorage.getItem("sicof_api_pedidos_fallback") || "[]");
  const fallbackPedido = { id: Date.now(), codigo: "SICOF-" + Date.now(), estado: "Pagado", ...payload };
  local.unshift(fallbackPedido);
  localStorage.setItem("sicof_api_pedidos_fallback", JSON.stringify(local));
  return { ok: true, pedido: fallbackPedido };
}

async function apiObtenerPedidos() {
  try {
    const r = await fetch(`${API_BASE}/pedidos`);
    if (r.ok) return await r.json();
  } catch (_) {}
  return JSON.parse(localStorage.getItem("sicof_api_pedidos_fallback") || "[]");
}

apiSyncProductos();