const fmtMoneyPago = n => 'RD$ ' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const escPagoHtml = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const todayPagoISO = () => new Date().toISOString().slice(0, 10);
const genPagoKey = () => (window.crypto && crypto.randomUUID)
  ? crypto.randomUUID()
  : ('pag-' + Date.now() + '-' + Math.random().toString(16).slice(2));

const pagoModalEl = document.getElementById('pagoModal');
const pagoForm = document.getElementById('pagoForm');
const pagoModal = pagoModalEl ? new bootstrap.Modal(pagoModalEl) : null;

const pagoAnularModalEl = document.getElementById('pagoAnularModal');
const pagoAnularForm = document.getElementById('pagoAnularForm');
const pagoAnularModal = pagoAnularModalEl ? new bootstrap.Modal(pagoAnularModalEl) : null;

const pagoDetailModalEl = document.getElementById('pagoDetailModal');
const pagoDetailModal = pagoDetailModalEl ? new bootstrap.Modal(pagoDetailModalEl) : null;

function updatePagoSummary() {
  if (!pagoForm) return;
  const sel = pagoForm.orden_id;
  const opt = sel ? sel.selectedOptions[0] : null;
  const total = opt && opt.dataset.total ? parseFloat(opt.dataset.total) : 0;
  const pagado = opt && opt.dataset.pagado ? parseFloat(opt.dataset.pagado) : 0;
  const saldo = opt && opt.dataset.saldo ? parseFloat(opt.dataset.saldo) : 0;
  const monto = parseFloat(pagoForm.monto.value) || 0;
  const restante = Math.max(0, Math.round((saldo - monto) * 100) / 100);

  document.getElementById('pagoOrdTotal').textContent = fmtMoneyPago(total);
  document.getElementById('pagoOrdPagado').textContent = fmtMoneyPago(pagado);
  document.getElementById('pagoOrdSaldo').textContent = fmtMoneyPago(saldo);
  const restEl = document.getElementById('pagoOrdRestante');
  restEl.textContent = fmtMoneyPago(restante);
  restEl.className = monto > saldo ? 'text-danger' : 'text-success';

  if (saldo > 0) {
    pagoForm.monto.max = saldo.toFixed(2);
  } else {
    pagoForm.monto.removeAttribute('max');
  }
}

function fillPendingPago() {
  if (!pagoForm) return;
  const sel = pagoForm.orden_id;
  const opt = sel ? sel.selectedOptions[0] : null;
  if (opt && opt.dataset.saldo) {
    pagoForm.monto.value = Number(opt.dataset.saldo).toFixed(2);
    updatePagoSummary();
  }
}

function openPagoForm(preselectOrdenId = 0) {
  if (!pagoForm || !pagoModal) return;
  pagoForm.reset();
  document.getElementById('pagoErr').textContent = '';
  const btn = document.getElementById('pagoSubmitBtn');
  if (btn) btn.disabled = false;
  pagoForm.idempotency_key.value = genPagoKey();
  pagoForm.fecha_pago.value = todayPagoISO();

  if (preselectOrdenId > 0) {
    pagoForm.orden_id.value = String(preselectOrdenId);
    fillPendingPago();
  }
  updatePagoSummary();
  pagoModal.show();
}

if (pagoForm) {
  pagoForm.orden_id.addEventListener('change', () => {
    fillPendingPago();
  });
  pagoForm.monto.addEventListener('input', updatePagoSummary);

  pagoForm.addEventListener('submit', async e => {
    e.preventDefault();
    const errEl = document.getElementById('pagoErr');
    const btn = document.getElementById('pagoSubmitBtn');
    errEl.textContent = '';

    btn.disabled = true;
    try {
      const r = await apiPost('api_pagos.php?a=save', new FormData(pagoForm));
      if (r.ok) {
        location.href = '?m=pagos';
      } else {
        errEl.textContent = r.msg || 'No se pudo registrar el pago.';
        btn.disabled = false;
      }
    } catch (ex) {
      errEl.textContent = 'Error de conexión al registrar el pago.';
      btn.disabled = false;
    }
  });
}

function openAnularPago(id, numero) {
  if (!pagoAnularForm || !pagoAnularModal) return;
  pagoAnularForm.reset();
  document.getElementById('pagoAnularErr').textContent = '';
  document.getElementById('anularPagoNum').textContent = numero || '';
  pagoAnularForm.id.value = id;
  const btn = document.getElementById('pagoAnularBtn');
  if (btn) btn.disabled = false;
  pagoAnularModal.show();
}

if (pagoAnularForm) {
  pagoAnularForm.addEventListener('submit', async e => {
    e.preventDefault();
    const errEl = document.getElementById('pagoAnularErr');
    const btn = document.getElementById('pagoAnularBtn');
    errEl.textContent = '';
    btn.disabled = true;
    try {
      const r = await apiPost('api_pagos.php?a=anular', new FormData(pagoAnularForm));
      if (r.ok) {
        location.reload();
      } else {
        errEl.textContent = r.msg || 'No se pudo anular el pago.';
        btn.disabled = false;
      }
    } catch (ex) {
      errEl.textContent = 'Error de conexión al anular el pago.';
      btn.disabled = false;
    }
  });
}

async function viewPago(id) {
  const r = await apiGetJson('api_pagos.php?a=get&id=' + id);
  if (!r.ok) {
    alert(r.msg || 'No se pudo cargar el detalle del pago.');
    return;
  }
  const d = r.data;
  document.getElementById('pagoDetailTitle').textContent = `Pago ${d.numero} — ${d.estado}`;
  const anuladoBlock = d.estado === 'Anulado'
    ? `<div class="alert alert-danger small py-2 mt-2 mb-0">
         <strong>Pago anulado</strong> el ${escPagoHtml(d.anulado_en || '—')} por ${escPagoHtml(d.anulado_por_txt || 'Administrador')}.<br>
         <strong>Motivo:</strong> ${escPagoHtml(d.motivo_anulacion || '—')}
       </div>`
    : '';
  document.getElementById('pagoDetailBody').innerHTML = `
    <div class="row g-2 small">
      <div class="col-md-4"><strong>Número de pago:</strong> ${escPagoHtml(d.numero)}</div>
      <div class="col-md-4"><strong>Fecha de pago:</strong> ${escPagoHtml(d.fecha_pago)}</div>
      <div class="col-md-4"><strong>Estado:</strong> ${escPagoHtml(d.estado)}</div>
      <div class="col-md-4"><strong>Monto:</strong> ${fmtMoneyPago(d.monto)}</div>
      <div class="col-md-4"><strong>Método:</strong> ${escPagoHtml(d.metodo_pago)}</div>
      <div class="col-md-4"><strong>Registrado por:</strong> ${escPagoHtml(d.registrado_por_txt)}</div>
      <div class="col-md-4"><strong>Orden de compra:</strong> ${escPagoHtml(d.orden_numero)} (${escPagoHtml(d.orden_estado)})</div>
      <div class="col-md-8"><strong>Proveedor:</strong> ${escPagoHtml(d.proveedor_txt)} (RNC: ${escPagoHtml(d.proveedor_rnc)})</div>
      <div class="col-md-4"><strong>No. Factura:</strong> ${escPagoHtml(d.numero_factura || '—')}</div>
      <div class="col-md-4"><strong>Banco:</strong> ${escPagoHtml(d.banco || '—')}</div>
      <div class="col-md-4"><strong>Referencia:</strong> ${escPagoHtml(d.referencia_pago || '—')}</div>
      <div class="col-12"><strong>Observaciones:</strong> ${escPagoHtml(d.observaciones || '—')}</div>
    </div>
    <div class="totals-box d-flex flex-wrap justify-content-between gap-2 mt-3 small">
      <div><span class="text-muted">Total de la orden:</span> <strong>${fmtMoneyPago(d.orden_total)}</strong></div>
      <div><span class="text-muted">Total pagado en la orden:</span> <strong>${fmtMoneyPago(d.orden_pagado)}</strong></div>
      <div><span class="text-muted">Saldo pendiente:</span> <strong>${fmtMoneyPago(d.orden_saldo)}</strong></div>
      <div><span class="text-muted">Estado de pago de la orden:</span> <strong>${escPagoHtml(d.orden_estado_pago)}</strong></div>
    </div>
    ${anuladoBlock}
  `;
  if (pagoDetailModal) pagoDetailModal.show();
}

if (typeof MOD !== 'undefined' && MOD === 'pagos') {
  window.openForm = () => openPagoForm();
  if (typeof FROM_ORDEN_ID !== 'undefined' && FROM_ORDEN_ID > 0) {
    openPagoForm(FROM_ORDEN_ID);
  }
}
