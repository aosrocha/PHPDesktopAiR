/* Gerenciador de Arquivos — frontend (fase 1: acesso local) */
'use strict';

const API = './api/index.php';

// ---------- helpers ----------
const $ = (sel) => document.querySelector(sel);

async function api(action, { method = 'GET', data = null, formData = null } = {}) {
  const opts = { method, credentials: 'same-origin' };
  if (formData) {
    opts.body = formData;
  } else if (data !== null) {
    opts.headers = { 'Content-Type': 'application/json' };
    opts.body = JSON.stringify(data);
  }
  const res = await fetch(`${API}?action=${encodeURIComponent(action)}`, opts);
  let json;
  try { json = await res.json(); }
  catch { throw new Error('Resposta inválida do servidor (HTTP ' + res.status + ')'); }
  if (!json.ok) throw new Error(json.error || ('Erro HTTP ' + res.status));
  return json;
}

function fmtSize(bytes) {
  if (bytes === null || bytes === undefined) return '—';
  if (bytes < 1024) return bytes + ' B';
  const units = ['KB', 'MB', 'GB', 'TB'];
  let v = bytes / 1024, i = 0;
  while (v >= 1024 && i < units.length - 1) { v /= 1024; i++; }
  return v.toFixed(v >= 10 ? 0 : 1) + ' ' + units[i];
}

function fmtDate(ts) {
  if (!ts) return '—';
  return new Date(ts * 1000).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));
}

let toastTimer = null;
function toast(msg, isErr = false) {
  const t = $('#toast');
  t.textContent = msg;
  t.className = 'toast' + (isErr ? ' err' : '');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.add('hidden'), 3500);
}

const folderIcons = new Map([
  ['folder', ['📂', 'Pasta comum']],
  ['documents', ['📁📄', 'Documentos']],
  ['photos', ['📁🖼️', 'Fotos']],
  ['music', ['📁🎵', 'Músicas']],
  ['videos', ['📁🎬', 'Vídeos']],
  ['projects', ['📁🛠️', 'Projetos']],
  ['work', ['📁💼', 'Trabalho']],
  ['archive', ['📁📦', 'Arquivo']],
]);
const defaultFolderIcons = new Map([
  ['Documentos', 'documents'], ['Fotos', 'photos'], ['Músicas', 'music'], ['Vídeos', 'videos'],
]);

function folderIcon(name, selected) {
  return (folderIcons.get(selected) ?? folderIcons.get(defaultFolderIcons.get(name)) ?? folderIcons.get('folder'))[0];
}

function folderIconPicker(selected = null) {
  const options = [...folderIcons].map(([key, [icon, label]]) =>
    `<option value="${key}" ${selected === key ? 'selected' : ''}>${icon} ${label}</option>`).join('');
  return `<label for="folderIconChoice">Ícone da pasta</label>
    <select id="folderIconChoice"><option value="">Automático pelo nome</option>${options}</select>`;
}

function joinV(base, name) {
  return base.replace(/\/+$/, '') + '/' + name;
}

// ---------- modal ----------
function openModal(title, bodyHtml, onOk, okLabel = 'OK') {
  $('#modalTitle').textContent = title;
  $('#modalBody').innerHTML = bodyHtml;
  $('#modalOk').textContent = okLabel;
  $('#modal').classList.remove('hidden');
  $('#modalOk').onclick = async () => {
    try {
      const keepOpen = await onOk();
      if (!keepOpen) closeModal();
    } catch (e) { toast(e.message, true); }
  };
  const first = $('#modalBody').querySelector('input,textarea,select');
  if (first) first.focus();
}
function closeModal() { $('#modal').classList.add('hidden'); $('#modalBody').innerHTML = ''; }

// ---------- estado ----------
const state = {
  path: '/',          // caminho virtual atual
  isAdmin: false,
  locations: [],      // locais visíveis
  expanded: new Set(),// ids da árvore expandidos
};

// ---------- render ----------
function renderBreadcrumbs() {
  const bc = $('#breadcrumbs');
  const parts = state.path.split('/').filter(Boolean);
  let html = `<a data-vpath="/">🏠 Raiz</a>`;
  let acc = '';
  for (const p of parts) {
    acc += '/' + p;
    const name = state.locations.find(l => l.id === p)?.name || decodeURIComponent(p);
    html += ` / <a data-vpath="${esc(acc)}">${esc(name)}</a>`;
  }
  bc.innerHTML = html;
  bc.querySelectorAll('a').forEach(a => a.onclick = () => navigate(a.dataset.vpath));
}

function renderQuota(quota) {
  const bar = $('#quotaBar');
  if (!quota || quota.limitKB === null || quota.limitKB === undefined) { bar.classList.add('hidden'); return; }
  bar.classList.remove('hidden');
  $('#quotaText').textContent =
    `${fmtSize(quota.usedKB * 1024)} usados de ${fmtSize(quota.limitKB * 1024)} (${quota.percent}%)`;
  const fill = $('#quotaFill');
  fill.style.width = Math.min(100, quota.percent) + '%';
  fill.className = 'quota-fill' + (quota.percent >= 100 ? ' full' : quota.percent >= 85 ? ' warn' : '');
}

async function renderTree() {
  const tree = $('#tree');
  tree.innerHTML = '';
  for (const loc of state.locations) {
    const li = document.createElement('li');
    const node = document.createElement('div');
    node.className = 'node' + (state.path === '/' + loc.id || state.path.startsWith('/' + loc.id + '/') ? ' active' : '');
    const badges = [];
    if (loc.access === 'RO') badges.push('RO');
    if (loc.shared) badges.push('shared');
    if (!loc.supported) badges.push(loc.type);
    node.innerHTML = `<span>${loc.type === 'local' ? '📁' : '☁️'}</span>
      <span class="grow">${esc(loc.name)}</span>
      ${badges.map(b => `<span class="badge">${esc(b)}</span>`).join('')}`;
    node.onclick = () => navigate('/' + loc.id);
    li.appendChild(node);

    // expande o local atual mostrando subpastas de nível 1
    if (state.path === '/' + loc.id || state.path.startsWith('/' + loc.id + '/')) {
      const ul = document.createElement('ul');
      li.appendChild(ul);
      try {
        const listing = await fetchJson(`?action=list&path=${encodeURIComponent('/' + loc.id)}`);
        for (const it of listing.items.filter(x => x.isDir).slice(0, 30)) {
          const sub = document.createElement('li');
          const sn = document.createElement('div');
          sn.className = 'node' + (state.path === it.vpath ? ' active' : '');
          sn.innerHTML = `<span>${folderIcon(it.name, it.icon)}</span><span class="grow">${esc(it.name)}</span>`;
          sn.onclick = (ev) => { ev.stopPropagation(); navigate(it.vpath); };
          sub.appendChild(sn);
          ul.appendChild(sub);
        }
      } catch (e) { /* local pode estar inacessível */ }
    }
    tree.appendChild(li);
  }
}

async function fetchJson(url) {
  const res = await fetch(API + url, { credentials: 'same-origin' });
  const json = await res.json();
  if (!json.ok) throw new Error(json.error || 'Erro');
  return json;
}

function downloadZip(paths) {
  const form = document.createElement('form');
  form.method = 'POST';
  form.action = API + '?action=zip';
  form.target = '_blank';
  form.rel = 'noopener';
  for (const path of paths) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'paths[]';
    input.value = path;
    form.appendChild(input);
  }
  document.body.appendChild(form);
  form.submit();
  form.remove();
}

const selectedPaths = () => [...document.querySelectorAll('#listing tbody input:checked')]
  .map(input => input.value);
$('#btnZip').onclick = () => downloadZip(selectedPaths());

function renderListing(items) {
  const tbody = $('#listing tbody');
  tbody.innerHTML = '';
  $('#btnZip').disabled = true;
  $('#emptyMsg').classList.toggle('hidden', items.length > 0);
  for (const it of items) {
    const tr = document.createElement('tr');
    const roFlag = (it.mount && it.mount.access === 'RO') || it.writable === false;
    let ops = '';
    if (it.isDir) {
      ops = `<button class="btn link" data-op="open">Abrir</button>
             <button class="btn link" data-op="zip">ZIP</button>`;
    } else {
      ops = `<button class="btn link" data-op="download">⬇</button>
             <button class="btn link" data-op="view">👁</button>`;
    }
    if (it.canShare) {
      ops += '<button class="btn link" data-op="share">Compartilhar</button>';
    }
    if (it.writable !== false && state.path !== '/') {
      if (it.isDir) ops += '<button class="btn link" data-op="icon">Alterar ícone</button>';
      ops += `<button class="btn link" data-op="rename">✏️</button>
              <button class="btn link danger" data-op="delete">🗑</button>`;
    }
    tr.innerHTML = `
      <td><input type="checkbox" aria-label="Selecionar ${esc(it.name)}"></td>
      <td class="name-cell">${it.isDir ? folderIcon(it.name, it.icon) : '📄'} ${esc(it.name)}
        ${roFlag ? '<span class="ro-flag">RO</span>' : ''}</td>
      <td class="num">${it.isDir ? '—' : fmtSize(it.size)}</td>
      <td>${fmtDate(it.mtime)}</td>
      <td>${ops}</td>`;
    const checkbox = tr.querySelector('input');
    checkbox.value = it.vpath;
    checkbox.onchange = () => { $('#btnZip').disabled = selectedPaths().length === 0; };
    tr.querySelector('.name-cell').onclick = () => it.isDir ? navigate(it.vpath) : viewFile(it);
    tr.querySelectorAll('[data-op]').forEach(btn => {
      btn.onclick = () => itemOp(btn.dataset.op, it);
    });
    tbody.appendChild(tr);
  }
}

// ---------- navegação ----------
async function navigate(vpath) {
  state.path = vpath;
  renderBreadcrumbs();
  try {
    const data = await fetchJson(`?action=list&path=${encodeURIComponent(vpath)}`);
    renderListing(data.items);
    renderQuota(data.quota);
    const rootId = vpath.split('/')[1];
    if (rootId) { state.expanded.add(rootId); }
    await renderTree();
  } catch (e) {
    toast(e.message, true);
  }
}

async function refreshAll() {
  try {
    const r = await api('locations');
    state.locations = r.locations;
  } catch (e) { toast(e.message, true); return; }
  await navigate(state.path);
}

// ---------- operações em itens ----------
async function openFolderShare(item) {
  const params = new URLSearchParams({ action: 'folderShare', path: item.vpath });
  const { users, selected } = await fetchJson('?' + params);
  const options = users.map(user => `
    <label>
      <input type="checkbox" value="${user.id}" ${selected.includes(user.id) ? 'checked' : ''}>
      ${esc(user.username)}
    </label>`).join('');
  openModal('Compartilhar pasta', `
    <p>Escolha quem pode abrir e baixar arquivos de <strong>${esc(item.name)}</strong>.</p>
    ${options || '<p>Nenhum outro usuário cadastrado.</p>'}
  `, async () => {
    const recipients = [...$('#modalBody').querySelectorAll('input:checked')]
      .map(input => Number(input.value));
    await api('saveFolderShare', { method: 'POST', data: { path: item.vpath, recipients } });
    toast('Compartilhamento atualizado.');
    return false;
  }, 'Salvar');
}

async function itemOp(op, it) {
  try {
    switch (op) {
      case 'open': navigate(it.vpath); break;
      case 'icon':
        openModal('Alterar ícone', folderIconPicker(it.icon), async () => {
          await api('setFolderIcon', {
            method: 'POST',
            data: { path: it.vpath, icon: $('#folderIconChoice').value || null },
          });
          toast('Ícone atualizado.');
          navigate(state.path);
          return false;
        }, 'Salvar');
        break;
      case 'share': await openFolderShare(it); break;
      case 'zip': downloadZip([it.vpath]); break;
      case 'download': window.open(`${API}?action=download&path=${encodeURIComponent(it.vpath)}`, '_blank'); break;
      case 'view': viewFile(it); break;
      case 'rename': {
        const newName = prompt('Novo nome:', it.name);
        if (!newName || newName === it.name) break;
        await api('rename', { method: 'POST', data: { path: it.vpath, name: newName } });
        toast('Renomeado.');
        navigate(state.path);
        break;
      }
      case 'delete': {
        if (!confirm(`Excluir "${it.name}"?`)) break;
        await api('delete', { method: 'POST', data: { path: it.vpath } });
        toast('Excluído.');
        navigate(state.path);
        break;
      }
    }
  } catch (e) { toast(e.message, true); }
}

async function viewFile(it) {
  try {
    const f = await fetchJson(`?action=read&path=${encodeURIComponent(it.vpath)}`);
    if (f.isText) {
      openModal(`Editar: ${f.name}`, `
        <textarea id="editArea" ${f.writable ? '' : 'readonly'}>${esc(f.content)}</textarea>`,
        async () => {
          if (!f.writable) return false;
          await api('write', { method: 'POST', data: { path: f.vpath, content: $('#editArea').value } });
          toast('Salvo.');
          return false;
        }, f.writable ? 'Salvar' : 'Fechar');
    } else {
      window.open(`${API}?action=download&path=${encodeURIComponent(it.vpath)}`, '_blank');
    }
  } catch (e) {
    // não legível como texto → download
    window.open(`${API}?action=download&path=${encodeURIComponent(it.vpath)}`, '_blank');
  }
}

// ---------- upload ----------
async function doUpload(files) {
  if (state.path === '/') { toast('Entre em um local antes de enviar.', true); return; }
  for (const file of files) {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('path', state.path);
    try {
      const r = await api('upload', { method: 'POST', formData: fd });
      toast(`Enviado: ${r.name}`);
    } catch (e) { toast(`${file.name}: ${e.message}`, true); }
  }
  navigate(state.path);
}

// ---------- gestão de locais (admin) ----------
function openLocationsManager() {
  const rows = state.locations.map(l => `
    <div class="loc-row">
      <span class="grow"><b>${esc(l.name)}</b> <span class="muted">/${esc(l.id)} · ${esc(l.type)} · ${esc(l.access)}${l.shared ? ' · shared' : ''}</span><br>
      <span class="muted small">${esc(l.path || '')}</span></span>
      <span class="muted small">${l.limitKB ? fmtSize(l.limitKB * 1024) : 'livre'}</span>
      <button class="btn link danger" data-del="${esc(l.id)}">remover</button>
    </div>`).join('');

  openModal('Locais (montagens da raiz virtual)', `
    <div>${rows || '<p class="muted">Nenhum local.</p>'}</div>
    <hr style="border:none;border-top:1px solid var(--border);margin:1rem 0">
    <h4 style="margin:.2rem 0">Adicionar local (salva no banco)</h4>
    <label>ID (ex.: fotos)</label><input type="text" id="locId" pattern="[A-Za-z0-9_-]+">
    <label>Nome</label><input type="text" id="locName">
    <label>Tipo</label>
    <select id="locType"><option value="local">local</option>
      <option value="webdav" disabled>webdav (em breve)</option>
      <option value="gdrive" disabled>google drive (em breve)</option></select>
    <label>Path real (absoluto ou relativo a config/)</label><input type="text" id="locPath">
    <label>Acesso</label><select id="locAccess"><option>RW</option><option>RO</option></select>
    <label>Limite (KB — vazio = livre)</label><input type="number" id="locLimit" min="0">
    <label><input type="checkbox" id="locShared" style="width:auto"> Compartilhada (shared)</label>
    <label>userID dono (vazio = sistema)</label><input type="number" id="locUser" min="0">
    <label>ownerUserID (se pasta compartilhada de outro usuário)</label><input type="number" id="locOwner" min="0">
  `, async () => {
    const numOrNull = (id) => { const v = $('#' + id).value.trim(); return v === '' ? null : parseInt(v, 10); };
    await api('addLocation', {
      method: 'POST',
      data: {
        id: $('#locId').value.trim(),
        name: $('#locName').value.trim() || $('#locId').value.trim(),
        type: $('#locType').value,
        path: $('#locPath').value.trim(),
        access: $('#locAccess').value,
        limitKB: numOrNull('locLimit'),
        shared: $('#locShared').checked,
        userID: numOrNull('locUser'),
        ownerUserID: numOrNull('locOwner'),
      }
    });
    toast('Local adicionado ao banco.');
    await refreshAll();
    return false;
  }, 'Adicionar');

  $('#modalBody').querySelectorAll('[data-del]').forEach(b => {
    b.onclick = async () => {
      if (!confirm(`Remover local "${b.dataset.del}" do banco? (JSON não é afetado)`)) return;
      try {
        await api('removeLocation', { method: 'POST', data: { id: b.dataset.del } });
        toast('Local removido.');
        closeModal();
        await refreshAll();
      } catch (e) { toast(e.message, true); }
    };
  });
}

async function openUsersManager() {
  try {
    const { users } = await api('listUsers');
    const rows = users.map(user => `
      <li><strong>${esc(user.username)}</strong>
        <span class="muted">ID ${user.id} · ${user.isAdmin ? 'Administrador' : 'Usuário'}</span>
      </li>`).join('');
    openModal('Usuários locais', `
      <ul>${rows}</ul>
      <h4>Cadastrar usuário</h4>
      <label for="newUsername">Nome de usuário</label>
      <input id="newUsername" maxlength="64" autocomplete="off" required>
      <label for="newPassword">Senha</label>
      <input id="newPassword" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
      <label for="newRole">Perfil</label>
      <select id="newRole">
        <option value="user">Usuário</option>
        <option value="admin">Administrador</option>
      </select>
    `, async () => {
      const username = $('#newUsername');
      const password = $('#newPassword');
      if (!username.reportValidity() || !password.reportValidity()) return true;

      const submit = $('#modalOk');
      submit.disabled = true;
      try {
        await api('createUser', {
          method: 'POST',
          data: {
            username: username.value.trim(),
            password: password.value,
            isAdmin: $('#newRole').value === 'admin',
          },
        });
        toast('Usuário cadastrado.');
        if (username.isConnected) closeModal();
      } finally {
        submit.disabled = false;
      }
      return true;
    }, 'Cadastrar');
  } catch (e) {
    toast(e.message, true);
  }
}

// ---------- sessão / boot ----------
function showLogin() { $('#loginView').classList.remove('hidden'); $('#appView').classList.add('hidden'); }
function showApp() { $('#loginView').classList.add('hidden'); $('#appView').classList.remove('hidden'); }

$('#loginForm').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const err = $('#loginError'); err.classList.add('hidden');
  try {
    const r = await api('login', { method: 'POST', data: { username: $('#loginUser').value, password: $('#loginPass').value } });
    state.isAdmin = r.isAdmin;
    await bootApp();
  } catch (e) { err.textContent = e.message; err.classList.remove('hidden'); }
});

$('#btnLogout').onclick = async () => { try { await api('logout', { method: 'POST' }); } catch {} location.reload(); };
$('#btnNewFolder').onclick = () => {
  if (state.path === '/') { toast('Escolha um local primeiro.', true); return; }
  openModal('Nova pasta', `<label for="nfName">Nome</label><input type="text" id="nfName">${folderIconPicker()}`, async () => {
    const name = $('#nfName').value.trim();
    if (!name) return true;
    await api('mkdir', {
      method: 'POST',
      data: { path: joinV(state.path, name), icon: $('#folderIconChoice').value || null },
    });
    toast('Pasta criada.');
    navigate(state.path);
    return false;
  }, 'Criar');
};
$('#btnUpload').onclick = () => $('#fileInput').click();
$('#fileInput').onchange = (e) => { doUpload([...e.target.files]); e.target.value = ''; };
$('#btnLocations').onclick = openLocationsManager;
$('#btnUsers').onclick = openUsersManager;
$('#modalCancel').onclick = closeModal;

// drag & drop
document.addEventListener('dragover', e => e.preventDefault());
document.addEventListener('drop', e => {
  e.preventDefault();
  if (e.dataTransfer?.files?.length && !$('#appView').classList.contains('hidden')) {
    doUpload([...e.dataTransfer.files]);
  }
});

async function bootApp() {
  showApp();
  $('#whoami').textContent = '';
  try {
    const me = await api('me');
    state.isAdmin = me.isAdmin;
    $('#whoami').textContent = me.user || '';
    $('#btnLocations').classList.toggle('hidden', !me.isAdmin);
    $('#btnUsers').classList.toggle('hidden', !me.isAdmin);
  } catch (e) { showLogin(); return; }
  await refreshAll();
}

// boot: se já logado entra direto, senão mostra login
(async () => {
  try {
    const me = await api('me');
    if (me.user) { state.isAdmin = me.isAdmin; await bootApp(); }
    else showLogin();
  } catch { showLogin(); }
})();
