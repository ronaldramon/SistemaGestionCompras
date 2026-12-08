const apiCompras = (m, a, extra = '') => `api_compras.php?m=${m}&a=${a}${extra}`;
const todayISO = () => new Date().toISOString().slice(0, 10);
const escHtml = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

function ensureSelectOption(selectEl, val, label) {
  if (val === null || val === undefined || val === '') return;
  const sval = String(val);
  if (![...selectEl.options].some(o => o.value === sval)) {
    const opt = document.createElement('option');
    opt.value = sval;
    opt.textContent = label;
    opt.dataset.inactive = '1';
    selectEl.appendChild(opt);
  }
  selectEl.value = sval;
}

function buildArticulosOptions(selectedId = '', fallbackLabel = '') {
  let html = '<option value="">Seleccione artículo…</option>';
  let found = false;
  const catalogo = typeof ARTICULOS_CATALOGO !== 'undefined' ? ARTICULOS_CATALOGO : [];
  for (const a of catalogo) {
    const sel = String(a.id) === String(selectedId) ? 'selected' : '';
    if (sel) found = true;
    html += `<option value="${a.id}" ${sel}>${escHtml(a.codigo)} - ${escHtml(a.nombre)} (${escHtml(a.unidad)} | Stock: ${a.existencia})</option>`;
  }
  if (selectedId && !found) {
    html += `<option value="${escHtml(selectedId)}" selected>${escHtml(fallbackLabel || ('Artículo #' + selectedId))} (Inactivo)</option>`;
  }
  return html;
}

// ======================= SOLICITUDES =======================
const solModalEl = document.getElementById('solModal');
const solForm = document.getElementById('solForm');
const solModal = solModalEl ? new bootstrap.Modal(solModalEl) : null;
const solDetailModalEl = document.getElementById('solDetailModal');
const solDetailModal = solDetailModalEl ? new bootstrap.Modal(solDetailModalEl) : null;

function addSolItemRow(item = null) {
  const tbody = document.getElementById('solItemsBody');
  const tr = document.createElement('tr');
  const artId = item ? item.articulo_id : '';
  const fallback = item ? `${item.codigo} - ${item.nombre}` : '';
  const cant = item ? item.cantidad : 1;
  tr.innerHTML = `
    <td><select class="form-select form-select-sm sol-art" required>${buildArticulosOptions(artId, fallback)}</select></td>
    <td><input type="number" class="form-control form-control-sm sol-cant" min="1" step="1" value="${escHtml(cant)}" required></td>
    <td class="text-center"><button type="button" class="btn btn-sm text-danger" onclick="this.closest('tr').remove()" title="Quitar"><i class="bi bi-x-lg"></i></button></td>
  `;
  tbody.appendChild(tr);
}

async function openSolForm(id = 0) {
  if (!solForm || !solModal) return;
  solForm.querySelectorAll('option[data-inactive="1"]').forEach(o => o.remove());
  solForm.reset();
  document.getElementById('solErr').textContent = '';
  document.getElementById('solItemsBody').innerHTML = '';
  solForm.id.value = id || '';
  solForm.fecha.value = todayISO();
  document.getElementById('solModalTitle').textContent = id ? 'Editar solicitud' : 'Nueva solicitud de artículos';

  if (id) {
    const r = await (await fetch(apiCompras('solicitudes', 'get', '&id=' + id))).json();
    if (!r.ok) { alert(r.msg); return; }
    const d = r.data;
    solForm.fecha.value = d.fecha || todayISO();
    ensureSelectOption(solForm.empleado_id, d.empleado_id, `${d.empleado_txt} (Inactivo)`);
    ensureSelectOption(solForm.departamento_id, d.departamento_id, `${d.departamento_txt} (Inactivo)`);
    solForm.observaciones.value = d.observaciones ?? '';
    for (const it of (d.items || [])) addSolItemRow(it);
  } else {
    addSolItemRow();
  }
  solModal.show();
}

if (solForm) {
  solForm.empleado_id.addEventListener('change', e => {
    const opt = e.target.selectedOptions[0];
    if (opt && opt.dataset.depto && !solForm.departamento_id.value) {
      solForm.departamento_id.value = opt.dataset.depto;
    }
  });

  solForm.addEventListener('submit', async e => {
    e.preventDefault();
    const errEl = document.getElementById('solErr');
    errEl.textContent = '';
    const rows = [...document.querySelectorAll('#solItemsBody tr')];
    if (!rows.length) { errEl.textContent = 'Debe agregar al menos un artículo.'; return; }

    const items = rows.map(tr => ({
      articulo_id: tr.querySelector('.sol-art').value,
      cantidad: tr.querySelector('.sol-cant').value,
    }));

    const fd = new FormData(solForm);
    fd.append('items', JSON.stringify(items));
    const r = await (await fetch(apiCompras('solicitudes', 'save'), { method: 'POST', body: fd })).json();
    if (r.ok) location.reload(); else errEl.textContent = r.msg;
  });
}

async function viewSol(id) {
  const r = await (await fetch(apiCompras('solicitudes', 'get', '&id=' + id))).json();
  if (!r.ok) { alert(r.msg); return; }
  const d = r.data;
  document.getElementById('solDetailTitle').textContent = `Solicitud ${d.numero} — ${d.estado}`;
  let rowsHtml = (d.items || []).map(it => `
    <tr>
      <td>${escHtml(it.codigo)}</td>
      <td>${escHtml(it.nombre)}</td>
      <td>${escHtml(it.unidad)}</td>
      <td class="text-end">${it.cantidad}</td>
      <td class="text-end">${it.existencia}</td>
    </tr>
  `).join('');
  document.getElementById('solDetailBody').innerHTML = `
    <div class="row g-2 mb-3 small">
      <div class="col-md-4"><strong>Número:</strong> ${escHtml(d.numero)}</div>
      <div class="col-md-4"><strong>Fecha:</strong> ${escHtml(d.fecha)}</div>
      <div class="col-md-4"><strong>Estado:</strong> ${escHtml(d.estado)}</div>
      <div class="col-md-6"><strong>Empleado:</strong> ${escHtml(d.empleado_txt)} (${escHtml(d.empleado_cedula)})</div>
      <div class="col-md-6"><strong>Departamento:</strong> ${escHtml(d.departamento_txt)}</div>
      <div class="col-12"><strong>Observaciones:</strong> ${escHtml(d.observaciones || '—')}</div>
    </div>
    <table class="table table-sm table-bordered items-table mb-0">
      <thead class="table-light"><tr><th>Código</th><th>Artículo</th><th>Unidad</th><th class="text-end">Cantidad</th><th class="text-end">Stock actual</th></tr></thead>
      <tbody>${rowsHtml}</tbody>
    </table>
  `;
  solDetailModal.show();
}

async function changeSolEstado(id, estado) {
  const accion = estado === 'Aprobada' ? 'aprobar' : 'rechazar';
  if (!confirm(`¿Seguro que desea ${accion} esta solicitud? Una vez ${estado.toLowerCase()}, no podrá modificarse.`)) return;
  const fd = new FormData();
  fd.append('id', id);
  fd.append('estado', estado);
  const r = await (await fetch(apiCompras('solicitudes', 'set_estado'), { method: 'POST', body: fd })).json();
  r.ok ? location.reload() : alert(r.msg);
}

async function delSol(id) {
  if (!confirm('¿Eliminar esta solicitud pendiente?')) return;
  const fd = new FormData();
  fd.append('id', id);
  const r = await (await fetch(apiCompras('solicitudes', 'delete'), { method: 'POST', body: fd })).json();
  r.ok ? location.reload() : alert(r.msg);
}

// Exponer openForm() genérico para el botón "Crear nuevo" del topbar
if (typeof MOD !== 'undefined' && MOD === 'solicitudes') {
  window.openForm = () => openSolForm();
}

// ======================= ÓRDENES DE COMPRA =======================
const fmtMoney = n => 'RD$ ' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const genToken = () => (window.crypto && crypto.randomUUID)
  ? crypto.randomUUID()
  : ('rec-' + Date.now() + '-' + Math.random().toString(16).slice(2));

const ocModalEl = document.getElementById('ocModal');
const ocForm = document.getElementById('ocForm');
const ocModal = ocModalEl ? new bootstrap.Modal(ocModalEl) : null;
const recModalEl = document.getElementById('recModal');
const recForm = document.getElementById('recForm');
const recModal = recModalEl ? new bootstrap.Modal(recModalEl) : null;
const ocDetailModalEl = document.getElementById('ocDetailModal');
const ocDetailModal = ocDetailModalEl ? new bootstrap.Modal(ocDetailModalEl) : null;

function recalcOcTotals() {
  let sub = 0;
  document.querySelectorAll('#ocItemsBody tr').forEach(tr => {
    const q = parseFloat(tr.querySelector('.oc-cant').value) || 0;
    const c = parseFloat(tr.querySelector('.oc-costo').value) || 0;
    const line = Math.round(q * c * 100) / 100;
    tr.querySelector('.oc-sub').textContent = fmtMoney(line);
    sub = Math.round((sub + line) * 100) / 100;
  });
  const subEl = document.getElementById('ocSubtotalTxt');
  const totEl = document.getElementById('ocTotalTxt');
  if (subEl) subEl.textContent = fmtMoney(sub);
  if (totEl) totEl.textContent = fmtMoney(sub);
}

function addOcItemRow(item = null) {
  const tbody = document.getElementById('ocItemsBody');
  const tr = document.createElement('tr');
  const artId = item ? item.articulo_id : '';
  const fallback = item ? `${item.codigo} - ${item.nombre}` : '';
  const cant = item ? item.cantidad : 1;
  const costo = item && item.costo_unitario !== undefined ? Number(item.costo_unitario).toFixed(2) : '0.00';
  tr.innerHTML = `
    <td><select class="form-select form-select-sm oc-art" required>${buildArticulosOptions(artId, fallback)}</select></td>
    <td><input type="number" class="form-control form-control-sm oc-cant" min="1" step="1" value="${escHtml(cant)}" required></td>
    <td><input type="number" class="form-control form-control-sm oc-costo" min="0" step="0.01" value="${escHtml(costo)}" required></td>
    <td class="text-end fw-semibold oc-sub">RD$ 0.00</td>
    <td class="text-center"><button type="button" class="btn btn-sm text-danger" onclick="this.closest('tr').remove();recalcOcTotals();" title="Quitar"><i class="bi bi-x-lg"></i></button></td>
  `;
  tr.querySelector('.oc-cant').addEventListener('input', recalcOcTotals);
  tr.querySelector('.oc-costo').addEventListener('input', recalcOcTotals);
  tbody.appendChild(tr);
  recalcOcTotals();
}

async function loadSolicitudItemsIntoOc(solId) {
  if (!solId) return;
  const r = await (await fetch(apiCompras('solicitudes', 'get', '&id=' + solId))).json();
  if (!r.ok) { document.getElementById('ocErr').textContent = r.msg; return; }
  const d = r.data;
  document.getElementById('ocItemsBody').innerHTML = '';
  for (const it of (d.items || [])) {
    addOcItemRow({ articulo_id: it.articulo_id, codigo: it.codigo, nombre: it.nombre, cantidad: it.cantidad, costo_unitario: 0 });
  }
  if (!ocForm.observaciones.value && d.observaciones) {
    ocForm.observaciones.value = `Desde ${d.numero}: ${d.observaciones}`.slice(0, 255);
  }
}

async function openOcForm(id = 0, prefillSolId = 0) {
  if (!ocForm || !ocModal) return;
  ocForm.querySelectorAll('option[data-inactive="1"]').forEach(o => o.remove());
  ocForm.reset();
  document.getElementById('ocErr').textContent = '';
  document.getElementById('ocItemsBody').innerHTML = '';
  ocForm.id.value = id || '';
  ocForm.fecha.value = todayISO();
  ocForm.estado.value = 'Pendiente';
  document.getElementById('ocModalTitle').textContent = id ? 'Editar orden de compra' : 'Nueva orden de compra';

  if (id) {
    const r = await (await fetch(apiCompras('ordenes', 'get', '&id=' + id))).json();
    if (!r.ok) { alert(r.msg); return; }
    const d = r.data;
    ocForm.fecha.value = d.fecha || todayISO();
    ocForm.estado.value = d.estado === 'Borrador' ? 'Borrador' : 'Pendiente';
    ensureSelectOption(ocForm.proveedor_id, d.proveedor_id, `${d.proveedor_txt} (Inactivo)`);
    if (d.solicitud_id) ensureSelectOption(ocForm.solicitud_id, d.solicitud_id, d.solicitud_numero || ('Solicitud #' + d.solicitud_id));
    else ocForm.solicitud_id.value = '';
    ocForm.observaciones.value = d.observaciones ?? '';
    for (const it of (d.items || [])) addOcItemRow(it);
  } else if (prefillSolId) {
    ocForm.solicitud_id.value = String(prefillSolId);
    await loadSolicitudItemsIntoOc(prefillSolId);
  } else {
    addOcItemRow();
  }
  recalcOcTotals();
  ocModal.show();
}

if (ocForm) {
  const solSel = document.getElementById('ocSolSelect');
  if (solSel) {
    solSel.addEventListener('change', async e => {
      if (!ocForm.id.value && e.target.value) {
        await loadSolicitudItemsIntoOc(e.target.value);
      }
    });
  }

  ocForm.addEventListener('submit', async e => {
    e.preventDefault();
    const errEl = document.getElementById('ocErr');
    errEl.textContent = '';
    const rows = [...document.querySelectorAll('#ocItemsBody tr')];
    if (!rows.length) { errEl.textContent = 'Debe agregar al menos un artículo.'; return; }

    const items = rows.map(tr => ({
      articulo_id: tr.querySelector('.oc-art').value,
      cantidad: tr.querySelector('.oc-cant').value,
      costo_unitario: tr.querySelector('.oc-costo').value,
    }));

    const fd = new FormData(ocForm);
    fd.append('items', JSON.stringify(items));
    const r = await (await fetch(apiCompras('ordenes', 'save'), { method: 'POST', body: fd })).json();
    if (r.ok) location.href = '?m=ordenes'; else errEl.textContent = r.msg;
  });
}

async function openRecModal(ordenId) {
  if (!recForm || !recModal) return;
  recForm.reset();
  document.getElementById('recErr').textContent = '';
  const btn = document.getElementById('recSubmitBtn');
  btn.disabled = false;

  const r = await (await fetch(apiCompras('ordenes', 'get', '&id=' + ordenId))).json();
  if (!r.ok) { alert(r.msg); return; }
  const d = r.data;

  recForm.orden_id.value = d.id;
  recForm.idempotency_key.value = genToken();
  document.getElementById('recModalTitle').textContent = `Recepción de mercancía — ${d.numero}`;
  document.getElementById('recOrderInfo').textContent = `Proveedor: ${d.proveedor_txt} | Estado actual: ${d.estado}`;

  const tbody = document.getElementById('recItemsBody');
  tbody.innerHTML = '';
  for (const it of (d.items || [])) {
    const pend = Number(it.pendiente);
    const tr = document.createElement('tr');
    tr.innerHTML = `
      <td>${escHtml(it.codigo)} - ${escHtml(it.nombre)} (${escHtml(it.unidad)})</td>
      <td class="text-end">${it.cantidad}</td>
      <td class="text-end">${it.cantidad_recibida}</td>
      <td class="text-end fw-semibold">${pend}</td>
      <td><input type="number" class="form-control form-control-sm rec-cant" data-det="${it.id}" data-pend="${pend}" min="0" max="${pend}" step="1" value="0" ${pend <= 0 ? 'disabled' : ''}></td>
    `;
    tbody.appendChild(tr);
  }
  recModal.show();
}

function fillAllPendingRec() {
  document.querySelectorAll('#recItemsBody .rec-cant').forEach(inp => {
    if (!inp.disabled) inp.value = inp.dataset.pend;
  });
}

if (recForm) {
  recForm.addEventListener('submit', async e => {
    e.preventDefault();
    const errEl = document.getElementById('recErr');
    const btn = document.getElementById('recSubmitBtn');
    errEl.textContent = '';

    const items = [...document.querySelectorAll('#recItemsBody .rec-cant')].map(inp => ({
      orden_detalle_id: inp.dataset.det,
      cantidad_recibir: inp.value || '0',
    }));

    btn.disabled = true;
    try {
      const fd = new FormData(recForm);
      fd.append('items', JSON.stringify(items));
      const r = await (await fetch(apiCompras('ordenes', 'receive'), { method: 'POST', body: fd })).json();
      if (r.ok) {
        location.reload();
      } else {
        errEl.textContent = r.msg;
        btn.disabled = false;
      }
    } catch (ex) {
      errEl.textContent = 'Error de conexión al procesar la recepción.';
      btn.disabled = false;
    }
  });
}

async function viewOc(id) {
  const r = await (await fetch(apiCompras('ordenes', 'get', '&id=' + id))).json();
  if (!r.ok) { alert(r.msg); return; }
  const d = r.data;
  document.getElementById('ocDetailTitle').textContent = `Orden ${d.numero} — ${d.estado}`;

  const itemRows = (d.items || []).map(it => `
    <tr>
      <td>${escHtml(it.codigo)}</td>
      <td>${escHtml(it.nombre)}</td>
      <td>${escHtml(it.unidad)}</td>
      <td class="text-end">${it.cantidad}</td>
      <td class="text-end">${it.cantidad_recibida}</td>
      <td class="text-end">${it.pendiente}</td>
      <td class="text-end">${fmtMoney(it.costo_unitario)}</td>
      <td class="text-end">${fmtMoney(it.subtotal)}</td>
    </tr>
  `).join('');

  let recHtml = '<p class="text-muted small mb-0">Aún no hay recepciones registradas para esta orden.</p>';
  if ((d.recepciones || []).length) {
    recHtml = d.recepciones.map(rec => {
      const rLines = (rec.items || []).map(ri => `<li>${escHtml(ri.codigo)} - ${escHtml(ri.nombre)}: <strong>+${ri.cantidad_recibida}</strong> ${escHtml(ri.unidad)}</li>`).join('');
      return `
        <div class="border rounded p-2 mb-2 small bg-light">
          <div class="d-flex justify-content-between">
            <strong>Recepción #${rec.id}</strong>
            <span class="text-muted">${escHtml(rec.fecha)}</span>
          </div>
          ${rec.observaciones ? `<div class="text-muted">Obs: ${escHtml(rec.observaciones)}</div>` : ''}
          <ul class="mb-0 mt-1">${rLines}</ul>
        </div>
      `;
    }).join('');
  }

  document.getElementById('ocDetailBody').innerHTML = `
    <div class="row g-2 mb-3 small">
      <div class="col-md-3"><strong>Número:</strong> ${escHtml(d.numero)}</div>
      <div class="col-md-3"><strong>Fecha:</strong> ${escHtml(d.fecha)}</div>
      <div class="col-md-3"><strong>Origen:</strong> ${escHtml(d.solicitud_numero || 'Directa')}</div>
      <div class="col-md-3"><strong>Estado:</strong> ${escHtml(d.estado)}</div>
      <div class="col-md-6"><strong>Proveedor:</strong> ${escHtml(d.proveedor_txt)} (RNC: ${escHtml(d.proveedor_rnc)})</div>
      <div class="col-md-6"><strong>Observaciones:</strong> ${escHtml(d.observaciones || '—')}</div>
    </div>
    <table class="table table-sm table-bordered items-table mb-3">
      <thead class="table-light"><tr>
        <th>Código</th><th>Artículo</th><th>Unidad</th><th class="text-end">Ordenado</th><th class="text-end">Recibido</th><th class="text-end">Pendiente</th><th class="text-end">Costo unit.</th><th class="text-end">Subtotal</th>
      </tr></thead>
      <tbody>${itemRows}</tbody>
      <tfoot>
        <tr><th colspan="7" class="text-end">Subtotal</th><th class="text-end">${fmtMoney(d.subtotal)}</th></tr>
        <tr><th colspan="7" class="text-end">Total</th><th class="text-end">${fmtMoney(d.total)}</th></tr>
      </tfoot>
    </table>
    <h6 class="fw-bold mb-2">Historial de recepciones</h6>
    ${recHtml}
  `;
  ocDetailModal.show();
}

async function changeOcEstado(id, estado) {
  const msg = estado === 'Pendiente'
    ? '¿Confirmar este borrador y pasarlo a estado Pendiente?'
    : '¿Seguro que desea cancelar esta orden de compra?';
  if (!confirm(msg)) return;
  const fd = new FormData();
  fd.append('id', id);
  fd.append('estado', estado);
  const r = await (await fetch(apiCompras('ordenes', 'set_estado'), { method: 'POST', body: fd })).json();
  r.ok ? location.reload() : alert(r.msg);
}

async function delOc(id) {
  if (!confirm('¿Eliminar esta orden de compra?')) return;
  const fd = new FormData();
  fd.append('id', id);
  const r = await (await fetch(apiCompras('ordenes', 'delete'), { method: 'POST', body: fd })).json();
  r.ok ? location.reload() : alert(r.msg);
}

if (typeof MOD !== 'undefined' && MOD === 'ordenes') {
  window.openForm = () => openOcForm();
  if (typeof FROM_SOLICITUD_ID !== 'undefined' && FROM_SOLICITUD_ID > 0) {
    openOcForm(0, FROM_SOLICITUD_ID);
  }
}
