const modal = new bootstrap.Modal('#modal');
const form = document.getElementById('form');
const api = (a, extra = '') => `api.php?m=${MOD}&a=${a}${extra}`;

async function openForm(id = 0) {
  form.querySelectorAll('option[data-inactive="1"]').forEach(o => o.remove());
  form.reset(); document.getElementById('err').textContent = '';
  form.id.value = id || '';
  document.getElementById('mtitle').textContent = (id ? 'Editar ' : 'Nuevo registro: ') + TITLE;
  if (id) {
    const r = await apiGetJson(api('get', '&id=' + id));
    const data = r.data || {};
    for (const [k, v] of Object.entries(data)) {
      const el = form.elements[k];
      if (!el || k === 'id') continue;
      if (el.tagName === 'SELECT' && v !== null && v !== '' && ![...el.options].some(o => o.value === String(v))) {
        const opt = document.createElement('option');
        opt.value = String(v);
        opt.textContent = (data[k + '_txt'] || ('ID ' + v)) + ' (Inactivo)';
        opt.dataset.inactive = '1';
        el.appendChild(opt);
      }
      el.value = v ?? '';
    }
  }
  modal.show();
}

form.addEventListener('submit', async e => {
  e.preventDefault();
  const r = await apiPost(api('save'), new FormData(form));
  if (r.ok) location.reload(); else document.getElementById('err').textContent = r.msg;
});

async function del(id) {
  if (!confirm('¿Eliminar este registro?')) return;
  const fd = new FormData(); fd.append('id', id);
  const r = await apiPost(api('delete'), fd);
  r.ok ? location.reload() : alert(r.msg);
}

function getSelectedIds() {
  return [...document.querySelectorAll('.row-check:checked')].map(c => c.value).filter(Boolean);
}

function updateBulkBar() {
  const bar = document.getElementById('bulkBar');
  const cnt = document.getElementById('bulkCount');
  const all = document.getElementById('all');
  const checks = [...document.querySelectorAll('.row-check')];
  const checked = checks.filter(c => c.checked).length;
  if (cnt) cnt.textContent = String(checked);
  if (bar) bar.classList.toggle('d-none', checked === 0);
  if (all) {
    all.checked = checks.length > 0 && checked === checks.length;
    all.indeterminate = checked > 0 && checked < checks.length;
  }
}

document.getElementById('all').addEventListener('change', e => {
  document.querySelectorAll('.row-check').forEach(c => { c.checked = e.target.checked; });
  updateBulkBar();
});

document.querySelectorAll('.row-check').forEach(c => c.addEventListener('change', updateBulkBar));

async function runBulk(op) {
  const ids = getSelectedIds();
  if (!ids.length) return;
  const labels = {
    activate: `¿Activar los ${ids.length} registro(s) seleccionados?`,
    deactivate: `¿Inactivar los ${ids.length} registro(s) seleccionados?`,
    delete: `¿Eliminar permanentemente los ${ids.length} registro(s) seleccionados? Esta acción no se puede deshacer.`,
  };
  if (!confirm(labels[op] || '¿Confirmar acción masiva?')) return;

  const fd = new FormData();
  fd.append('op', op);
  fd.append('ids', JSON.stringify(ids));
  const r = await apiPost(api('bulk'), fd);
  if (r.ok) location.reload();
  else alert(r.msg || 'No se pudo completar la acción masiva.');
}
