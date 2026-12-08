const modal = new bootstrap.Modal('#modal');
const form = document.getElementById('form');
const api = (a, extra = '') => `api.php?m=${MOD}&a=${a}${extra}`;

async function openForm(id = 0) {
  form.querySelectorAll('option[data-inactive="1"]').forEach(o => o.remove());
  form.reset(); document.getElementById('err').textContent = '';
  form.id.value = id || '';
  document.getElementById('mtitle').textContent = (id ? 'Editar ' : 'Nuevo registro: ') + TITLE;
  if (id) {
    const r = await (await fetch(api('get', '&id=' + id))).json();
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
  const r = await (await fetch(api('save'), { method: 'POST', body: new FormData(form) })).json();
  if (r.ok) location.reload(); else document.getElementById('err').textContent = r.msg;
});

async function del(id) {
  if (!confirm('¿Eliminar este registro?')) return;
  const fd = new FormData(); fd.append('id', id);
  const r = await (await fetch(api('delete'), { method: 'POST', body: fd })).json();
  r.ok ? location.reload() : alert(r.msg);
}

document.getElementById('all').addEventListener('change', e =>
  document.querySelectorAll('.row-check').forEach(c => c.checked = e.target.checked));
