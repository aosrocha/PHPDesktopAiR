/* Gerenciador de Arquivos — frontend (fase 1: acesso local) */
'use strict';

const API = './api/index.php';

// ---------- helpers ----------
const $ = (sel) => document.querySelector(sel);

async function api(action, { method = 'GET', data = null, formData = null } = {}) {
  const opts = { method, credentials: 'same-origin' };
  if (formData) {
    opts.body = formData;
    opts.headers = { 'X-PHPFileMan': 'upload' };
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
  ['folder', [null, 'Pasta comum']],
  ['documents', ['002-doc.png', 'Documentos']],
  ['photos', ['010-imagem.png', 'Fotos']],
  ['music', ['084-nota-musical.png', 'Músicas']],
  ['videos', ['011-video.png', 'Vídeos']],
  ['projects', ['122-prancheta.png', 'Projetos']],
  ['work', ['097-painel-de-controle.png', 'Trabalho']],
  ['archive', ['012-fecho-eclair.png', 'Arquivo']],
  ['movies', [null, 'Filmes', '🎬']],
  ['series', [null, 'Séries', '📺']],
  ['karaoke', [null, 'Karaokê', '🎤']],
  ['music', [null, 'Música', '♫']],
  ['games', [null, 'Games', '🎮']],
]);
const defaultFolderIcons = new Map([
  ['Documentos', 'documents'], ['Fotos', 'photos'], ['Músicas', 'music'], ['Vídeos', 'videos'], ['Filmes', 'movies'], ['Séries', 'series'], ['Karaokê', 'karaoke'], ['Games', 'games'],
]);

function uiIcon(filename, className = 'ui-icon') {
  return `<img class="${className}" src="icones/${filename}" alt="" width="20" height="20">`;
}

const serviceFolderIcons = new Map([
  ['google-drive', 'ui-pasta-google-drive.png'],
  ['gdrive', 'ui-pasta-google-drive.png'],
  ['onedrive', 'ui-pasta-onedrive.png'],
  ['webdav', 'ui-pasta-webdav.png'],
  ['ftp', 'ui-pasta-ftp.png'],
  ['sftp', 'ui-pasta-ftp.png'],
]);

function mountIconFilename(location) {
  if (!location || location.type === 'local') return '028-pasta.png';
  return serviceFolderIcons.get(location.type) ?? '146-computacao-em-nuvem.png';
}

function locationIcon(location) {
  return location.type === 'local'
    ? folderIcon(location.name, location.classification?.icon, location.receivedShare)
    : uiIcon(mountIconFilename(location));
}

function folderIcon(name, selected, received = false) {
  const [badge, , symbol] = folderIcons.get(selected) ?? folderIcons.get(defaultFolderIcons.get(name)) ?? folderIcons.get('folder');
  const decoration = symbol ? '<span class="folder-icon-badge folder-icon-symbol" aria-hidden="true">' + symbol + '</span>' :
    badge ? uiIcon(badge, 'folder-icon-badge') : '';
  return '<span class="folder-icon' + (received ? ' folder-icon-received' : '') + '">' + uiIcon('028-pasta.png') + decoration + '</span>';
}

const fileIcons = new Map([
  ['pdf', '001-pdf.png'],
  ['doc docx odt rtf', '002-doc.png'],
  ['xls xlsx ods csv', '003-xls.png'],
  ['ppt pptx odp', '004-ppt.png'],
  ['txt log md', '006-txt.png'],
  ['png webp bmp avif ico tiff', '010-imagem.png'],
  ['jpg jpeg', '027-arquivo-jpg.png'],
  ['gif', '029-gif.png'],
  ['svg', '026-svg.png'],
  ['mp4 mkv webm mov avi m4v', '011-video.png'],
  ['mp3', '016-mp3.png'],
  ['wav ogg flac m4a aac', '015-musica.png'],
  ['zip rar 7z tar gz bz2 xz', '012-fecho-eclair.png'],
  ['js mjs cjs ts', '005-arquivo-js.png'],
  ['css', '019-css.png'],
  ['html htm', '031-html.png'],
  ['php', '024-php.png'],
  ['sql', '020-sql.png'],
  ['ttf otf woff woff2', '023-ttf.png'],
].flatMap(([extensions, filename]) => extensions.split(' ').map(ext => [ext, filename])));

function fileIcon(name) {
  return uiIcon(fileIcons.get(fileExtension(name)) ?? '129-arquivo.png');
}

function fileExtension(name) {
  return name.includes('.') ? name.split('.').pop().toLowerCase() : '';
}

const audioExtensions = new Set(['mp3', 'wav', 'ogg', 'oga', 'opus', 'flac', 'm4a', 'aac', 'weba']);
const videoExtensions = new Set(['mp4', 'm4v', 'webm', 'ogv', 'mov', 'mkv']);
const trackOrder = new Intl.Collator('pt-BR', { numeric: true, sensitivity: 'base' });

function folderPlaylist(items) {
  return items
    .filter(item => !item.isDir && item.readable !== false)
    .flatMap(item => {
      const extension = fileExtension(item.name);
      if (audioExtensions.has(extension)) return [{ ...item, kind: 'audio' }];
      if (videoExtensions.has(extension)) return [{ ...item, kind: 'video' }];
      return [];
    })
    .sort((a, b) => trackOrder.compare(a.name, b.name));
}

function folderIconPicker(selected = null, name = '') {
  const options = [...folderIcons].map(([key, [, label]]) =>
    `<option value="${key}" ${selected === key ? 'selected' : ''}>${label}</option>`).join('');
  return `<label for="folderIconChoice">Ícone da pasta</label>
    <div class="folder-icon-picker">
      <span id="folderIconPreview" data-name="${esc(name)}">${folderIcon(name, selected)}</span>
      <select id="folderIconChoice"><option value="">Automático pelo nome</option>${options}</select>
    </div>`;
}

function joinV(base, name) {
  return base.replace(/\/+$/, '') + '/' + name;
}

// ---------- modal ----------
let remotePreviewRequest = null;
const modalHome=document.createComment('modal-home');
$('#modal').before(modalHome);

function clearRemotePreview() {
  remotePreviewRequest?.abort();
  remotePreviewRequest = null;
}

function openModal(title, bodyHtml, onOk, okLabel = 'OK') {
  clearRemotePreview();
  const modal=$('#modal');
  const adminMain=activeFileWindow?.key==='app:settings' ? activeFileWindow.panel.querySelector('.admin-main') : null;
  if (adminMain) {
    const host=adminMain.querySelector('[data-admin-editor]') || adminMain;
    if (modal.parentElement!==host) host.append(modal);
    modal.classList.add('admin-inline-editor');
  } else if (modal.classList.contains('admin-inline-editor')) {
    modalHome.after(modal);
    modal.classList.remove('admin-inline-editor');
  }
  $('#modalTitle').textContent = title;
  $('#modalBody').querySelector('audio, video')?.pause();
  $('#modalBody').innerHTML = bodyHtml;
  $('#modalOk').textContent = okLabel;
  $('#modalOk').disabled = false;
  $('#modal').classList.remove('hidden');
  $('#modalOk').onclick = async function commit() {
    try {
      const keepOpen = await onOk();
      if (!keepOpen && $('#modalOk').onclick === commit) closeModal();
    } catch (e) { toast(e.message, true); }
  };
  const iconChoice = $('#folderIconChoice');
  if (iconChoice) {
    const preview = $('#folderIconPreview');
    const name = $('#nfName');
    const updatePreview = () => {
      preview.innerHTML = folderIcon(name?.value.trim() ?? preview.dataset.name, iconChoice.value);
    };
    iconChoice.onchange = updatePreview;
    if (name) name.oninput = updatePreview;
  }
  const first = $('#modalBody').querySelector('input,textarea,select');
  if (first) first.focus();
  else if (adminMain) $('#modalOk').focus();
  return true;
}
function closeModal() {
  clearRemotePreview();
  $('#modalBody').querySelector('audio, video')?.pause();
  const modal=$('#modal');
  modal.classList.add('hidden');
  $('#modalBody').innerHTML = '';
  if (modal.classList.contains('admin-inline-editor')) {
    modalHome.after(modal);
    modal.classList.remove('admin-inline-editor');
  }
}

// ---------- estado ----------
const state = {
  path: '/',          // caminho virtual atual
  isAdmin: false,
  locations: [],      // locais visíveis
  expanded: new Set(),// ids da árvore expandidos
};

// ---------- render ----------
const remoteFolderNames = new Map();

function renderBreadcrumbs() {
  const bc = $('#breadcrumbs');
  const parts = state.path.split('/').filter(Boolean);
  let html = `<a data-vpath="/">${uiIcon('108-casa.png')} Raiz</a>`;
  let acc = '';
  for (const p of parts) {
    acc += '/' + p;
    const name = remoteFolderNames.get(acc) || state.locations.find(l => l.id === p)?.name || decodeURIComponent(p);
    html += ` / <a data-vpath="${esc(acc)}">${esc(name)}</a>`;
  }
  bc.innerHTML = html;
  bc.querySelectorAll('a').forEach(a => a.onclick = () => navigate(a.dataset.vpath));
}

function renderQuota(quota) {
  const bar = $('#quotaBar');
  if (!quota || quota.limitKB === null || quota.limitKB === undefined) { bar.classList.add('hidden'); return; }
  bar.classList.remove('hidden');
  $('#quotaText').textContent = quota.usedKB === null
    ? `Uso indisponível · limite de ${fmtSize(quota.limitKB * 1024)}`
    : `${fmtSize(quota.usedKB * 1024)} usados de ${fmtSize(quota.limitKB * 1024)} (${quota.percent}%)`;
  const fill = $('#quotaFill');
  fill.style.width = Math.min(100, quota.percent ?? 0) + '%';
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
    node.innerHTML = `<span>${locationIcon(loc)}</span>
      <span class="grow">${esc(loc.name)}</span>
      ${badges.map(b => `<span class="badge">${esc(b)}</span>`).join('')}`;
    node.onclick = () => navigate('/' + loc.id);
    bindTreeContext(node, { name: loc.name, vpath: '/' + loc.id, isDir: true, mount: loc,
      writable: loc.access === 'RW', remote: loc.type !== 'local' });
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
          bindTreeContext(sn, it);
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
$('#btnArchiveCreate').onclick = () => saveExplorerZip(selectedPaths()).catch(error => toast(error.message,true));

async function saveExplorerZip(paths) {
  const target = await chooseFileDestination('selecionados.zip','zip','files',true);
  if (!target) return;
  await api('archiveCreate',{method:'POST',data:{...target,paths}});
  toast('ZIP criado na pasta selecionada.');
  await navigate(state.path);
}

async function inspectExplorerZip(item) {
  const {entries,total} = await fetchJson('?' + new URLSearchParams({action:'archiveInspect',path:item.vpath}));
  const rows = entries.map(entry => `<li>${esc(entry.name)} <small>${fmtSize(entry.size)}</small></li>`).join('');
  const canExtract = currentFolderAcceptsTransfer && !currentListing?.remote;
  openModal('Conteúdo do ZIP', `<p>${entries.length} de ${total} entradas</p><ul class="explorer-archive-list">${rows}</ul>`,
    canExtract ? () => { extractExplorerZip(item); return true; } : () => false, canExtract ? 'Extrair…' : 'Fechar');
  $('#modalOk').focus();
}

async function extractExplorerZip(item) {
  const defaultName = item.name.replace(/\.zip$/i,'') || 'Arquivos ZIP';
  const directory = state.path;
  openModal('Extrair ZIP', `<label>Nova pasta <input id="zipDestinationName" value="${esc(defaultName)}" maxlength="160" required></label>`,
    async () => {
      const input = $('#zipDestinationName');
      if (!input.reportValidity()) return true;
      const commit = $('#modalOk');
      commit.disabled = true;
      try {
        await api('archiveExtract',{method:'POST',data:{path:item.vpath,directory,name:input.value.trim()}});
        toast('ZIP extraído.');
        if (state.path === directory) await navigate(directory,true);
      } finally {
        commit.disabled = false;
      }
    },'Extrair');
}


function mediaShareUrl(token) {
  const url = new URL('share.html', location.href);
  url.searchParams.set('key', token);
  return url.href;
}

function showMediaLink(share) {
  const link = mediaShareUrl(share.token);
  const embed = `<iframe src="${link}" title="Mídias compartilhadas" width="640" height="480" allowfullscreen></iframe>`;
  openModal('Link de mídia', `
    <label for="mediaPublicUrl">Link público</label>
    <input type="text" id="mediaPublicUrl" readonly value="${esc(link)}">
    <label for="mediaEmbedCode">Código para incorporar</label>
    <textarea id="mediaEmbedCode" readonly>${esc(embed)}</textarea>
    <p><a href="${esc(link)}" target="_blank" rel="noopener noreferrer">Abrir link público</a></p>
  `, () => false, 'Fechar');
  for (const field of [$('#mediaPublicUrl'), $('#mediaEmbedCode')]) {
    field.onfocus = () => field.select();
  }
  $('#mediaPublicUrl').select();
}

async function openMediaLinks() {
  try {
    const { shares } = await api('listMediaShares');
    const rows = shares.map((share, index) => `
      <li>
        <button class="btn link" data-media-show="${index}">${esc(share.title)}</button>
        <button class="btn link danger" data-media-revoke="${index}">Revogar</button>
      </li>`).join('');
    openModal('Links de mídia', rows ? `<ul>${rows}</ul>` : '<p>Nenhum link publicado.</p>',
      () => false, 'Fechar');
    const body = $('#modalBody');
    for (const button of body.querySelectorAll('[data-media-show]')) {
      button.onclick = () => showMediaLink(shares[Number(button.dataset.mediaShow)]);
    }
    for (const button of body.querySelectorAll('[data-media-revoke]')) {
      const share = shares[Number(button.dataset.mediaRevoke)];
      button.onclick = async () => {
        if (!confirm(`Revogar o link de "${share.title}"?`)) return;
        button.disabled = true;
        try {
          await api('revokeMediaShare', { method: 'POST', data: { token: share.token } });
          toast('Link revogado.');
          if (button.isConnected) await openMediaLinks();
        } catch (error) {
          toast(error.message, true);
        } finally {
          button.disabled = false;
        }
      };
    }
  } catch (error) {
    toast(error.message, true);
  }
}

$('#btnMediaLinks').onclick = openMediaLinks;
$('#btnPublishMedia').onclick = () => {
  const paths = selectedPaths();
  openModal('Publicar mídias', '<p>Qualquer pessoa com o link poderá ver os arquivos selecionados.</p>',
    async () => {
      const button = $('#modalOk');
      button.disabled = true;
      try {
        const { share } = await api('createMediaShare', { method: 'POST', data: { paths } });
        showMediaLink(share);
      } finally {
        button.disabled = false;
      }
      return true;
    }, 'Criar link');
};

const itemContextMenu = $('#itemContextMenu');
let itemContextTrigger = null;

function applicationCanOpen(path, app) {
  const classification = state.locations.find(location => location.id === path.split('/')[1])?.classification;
  return appAvailable(app) && (!classification || classification.apps.includes(app));
}

function contextActions(it, atRoot) {
  const actions = [];
  if (it.isDir) {
    actions.push(['open', 'Abrir', mountIconFilename(it.mount)]);
    if (!it.remote) actions.push(['zip', 'Baixar pasta em ZIP', '012-fecho-eclair.png']);
  } else {
    if (it.canDownload !== false) actions.push(['download', 'Baixar', '119-baixar.png']);
    if (!it.remote && /\.zip$/i.test(it.name) && it.readable !== false) {
      actions.push(['archiveInspect','Ver conteúdo do ZIP','012-fecho-eclair.png']);
      if (currentFolderAcceptsTransfer && !currentListing?.remote) actions.push(['archiveExtract','Extrair em nova pasta…','012-fecho-eclair.png']);
    }
    const app = associatedApp(it);
    if (!app || applicationCanOpen(it.vpath,app)) {
      if (csvFile(it)) {
        actions.push(['view', 'Abrir como tabela', 'ui-propriedades.png']);
        if (applicationCanOpen(it.vpath,'office')) actions.push(['viewOffice', 'Abrir no PHPDesktopAiR Office', 'ui-propriedades.png']);
      } else if (officeFileType(it)) {
        actions.push(['view', 'Abrir documento', '112-lapis.png']);
      } else if (applicationCanOpen(it.vpath,'media') && !canOpenCode(it) && (!it.remote || canRemotePreview(it))) {
        actions.push(['view', 'Visualizar', '120-procurar.png']);
      }
      if (applicationCanOpen(it.vpath,'code') && canOpenCode(it)) actions.push(['viewText', 'Abrir no Bloco de Notas', '112-lapis.png']);
    }
  }
  if (!atRoot && itemCanTransfer(it, 'copy')) actions.push(['copy', 'Copiar', 'ui-copiar.png'], ['copyTo', 'Copiar para…', 'ui-copiar-para.png']);
  if (!atRoot && itemCanTransfer(it, 'move')) actions.push(['cut', 'Recortar', 'ui-recortar.png'], ['moveTo', 'Mover para…', 'ui-mover-para.png']);
  if (fileClipboard && it.isDir && it.writable !== false && it.canReceive !== false && canTransferTo(fileClipboard.paths, it.vpath)) {
    actions.push(['pasteInto', 'Colar nesta pasta', 'ui-colar.png']);
  }
  if (!atRoot && canEditImage(it) && applicationCanOpen(it.vpath,'paint')) actions.push(['editImage', 'Editar imagem', '112-lapis.png']);
  if (it.canShare) actions.push(['share', 'Compartilhar', '103-compartilhar.png']);
  if (it.writable !== false && !atRoot) {
    if (it.isDir && !it.remote) actions.push(['icon', 'Alterar ícone', 'ui-alterar-icone.png']);
    if (it.canRename !== false) actions.push(['rename', 'Renomear', '112-lapis.png']);
    if (it.canDelete !== false) {
      const label = it.vpath.startsWith('/~google-drive/') || isOneDrivePath(it.vpath) ? 'Mover para a lixeira' : 'Excluir';
      actions.push(['delete', label, '095-remover.png']);
    }
  }
  actions.push(['properties', 'Propriedades', 'ui-propriedades.png']);
  return actions;
}

const folderSurface = $('#folderSurface');
const contextPanels = [itemContextMenu];
let submenuTimer = null;
let currentListing = null;

function closeContextLevels(keep) {
  clearTimeout(submenuTimer);
  while (contextPanels.length > keep) {
    const panel = contextPanels.pop();
    panel.anchor.setAttribute('aria-expanded', 'false');
    panel.remove();
  }
}

function closeItemContextMenu(restoreFocus = false) {
  closeContextLevels(1);
  if (itemContextMenu.hidden) return;
  itemContextMenu.hidden = true;
  if (restoreFocus) itemContextTrigger?.focus({ preventScroll: true });
  itemContextTrigger = null;
}

function positionContextPanel(panel, x, y) {
  const margin = 8;
  const { width, height } = panel.getBoundingClientRect();
  if (panel.anchor) {
    const anchor = panel.anchor.getBoundingClientRect();
    const parent = panel.anchor.closest('.item-context-menu').getBoundingClientRect();
    x = parent.right + width <= window.innerWidth - margin ? parent.right
      : parent.left - width >= margin ? parent.left - width : anchor.left;
    y = anchor.top;
  }
  panel.style.left = `${Math.max(margin, Math.min(x, window.innerWidth - width - margin))}px`;
  panel.style.top = `${Math.max(margin, Math.min(y, window.innerHeight - height - margin))}px`;
}

function contextButtons(panel) {
  return [...panel.querySelectorAll('button:not(:disabled)')];
}

function openContextSubmenu(parent, anchor, entry, focus) {
  const level = contextPanels.indexOf(parent);
  if (level < 0 || !anchor.isConnected) return;
  const active = contextPanels[level + 1];
  if (active?.anchor === anchor) {
    if (focus) contextButtons(active)[0]?.focus();
    return;
  }
  closeContextLevels(level + 1);
  const panel = document.createElement('div');
  panel.className = 'item-context-menu';
  panel.setAttribute('role', 'menu');
  panel.setAttribute('aria-label', entry.label);
  panel.anchor = anchor;
  anchor.setAttribute('aria-expanded', 'true');
  itemContextMenu.parentElement.append(panel);
  contextPanels.push(panel);
  const back = {
    label: 'Voltar',
    icon: 'ui-voltar.png',
    run: () => { closeContextLevels(level + 1); anchor.focus(); },
  };
  fillContextPanel(panel, [back, { label: 'Carregando…', disabled: true }]);
  positionContextPanel(panel);
  if (focus) contextButtons(panel)[0]?.focus();
  Promise.resolve().then(entry.children).then(entries => {
    if (!panel.isConnected) return;
    const wasFocused = panel.contains(document.activeElement);
    fillContextPanel(panel, [back, ...entries]);
    positionContextPanel(panel);
    if (wasFocused) (contextButtons(panel)[1] || contextButtons(panel)[0])?.focus();
  }).catch(error => {
    if (!panel.isConnected) return;
    const wasFocused = panel.contains(document.activeElement);
    fillContextPanel(panel, [back, { label: error.message, disabled: true }]);
    positionContextPanel(panel);
    if (wasFocused) contextButtons(panel)[0]?.focus();
  });
}

function fillContextPanel(panel, entries) {
  panel.replaceChildren(...entries.map(entry => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = entry.danger ? 'btn danger' : 'btn';
    button.setAttribute('role', 'menuitem');
    button.tabIndex = -1;
    button.disabled = Boolean(entry.disabled);
    button.innerHTML = `<span class="menu-icon" aria-hidden="true">${entry.icon ? uiIcon(entry.icon) : ''}</span><span>${esc(entry.label)}</span>`;
    if (entry.children) {
      button.setAttribute('aria-haspopup', 'menu');
      button.setAttribute('aria-expanded', 'false');
      const arrow = document.createElement('span');
      arrow.className = 'context-arrow';
      arrow.setAttribute('aria-hidden', 'true');
      arrow.textContent = '›';
      button.append(arrow);
      button.onclick = () => openContextSubmenu(panel, button, entry, true);
    } else {
      button.onclick = entry.run;
    }
    button.addEventListener('pointerenter', event => {
      if (event.pointerType !== 'mouse') return;
      clearTimeout(submenuTimer);
      submenuTimer = setTimeout(() => {
        if (entry.children) openContextSubmenu(panel, button, entry, false);
        else if (contextPanels.includes(panel)) closeContextLevels(contextPanels.indexOf(panel) + 1);
      }, 180);
    });
    return button;
  }));
}

function openContextPanel(entries, title, trigger, x, y) {
  closeItemContextMenu();
  if (!entries.length) return;
  itemContextTrigger = trigger;
  itemContextMenu.setAttribute('aria-label', title);
  fillContextPanel(itemContextMenu, entries);
  itemContextMenu.hidden = false;
  positionContextPanel(itemContextMenu, x, y);
  contextButtons(itemContextMenu)[0]?.focus({ preventScroll: true });
}

function itemCanTransfer(item, action) {
  if (item.readable === false || item.transferSupported === false) return false;
  if (action === 'move') return item.writable !== false && item.canMove !== false;
  return item.canCopy !== false || item.canStream === true || Boolean(item.remote && item.isDir);
}

function isOneDrivePath(path) {
  return path === '/~onedrive' || path.startsWith('/~onedrive/');
}

function canTransferTo(paths, destination) {
  return destination.startsWith('/') && destination !== '/' && paths.every(path =>
    destination !== path && !destination.startsWith(path + '/'));
}

function transferRoots(paths) {
  return state.locations.filter(location => location.access === 'RW' &&
    canTransferTo(paths, '/' + location.id));
}

function transferFolders(listing) {
  return listing.items.filter(item => item.isDir && item.readable !== false);
}

function destinationWritable(listing) {
  return listing.remote ? listing.writable === true : listing.loc?.access === 'RW';
}

function transferDestinations(action, source) {
  const verb = action === 'move' ? 'Mover' : 'Copiar';
  const allowed = path => canTransferTo([source], path);
  function folder(name, path, icon = '028-pasta.png') {
    if (!allowed(path)) return { label: name, icon, disabled: true };
    return {
      label: name,
      icon,
      async children() {
        const listing = await fetchJson(`?action=list&path=${encodeURIComponent(path)}`);
        const subfolders = transferFolders(listing);
        return [
          {
            label: `${verb} aqui`,
            icon: action === 'move' ? 'ui-mover-para.png' : 'ui-copiar-para.png',
            disabled: !destinationWritable(listing),
            run: () => { closeItemContextMenu(true); transferFiles(action, [source], path); },
          },
          ...subfolders.map(item => folder(item.name, item.vpath)),
        ];
      },
    };
  }
  const roots = transferRoots([source]);
  return roots.length ? roots.map(location => folder(location.name, '/' + location.id, mountIconFilename(location)))
    : [{ label: 'Nenhum local disponível para gravação.', disabled: true }];
}

function openItemContextMenu(it, trigger, x, y, tree = false) {
  const entries = contextActions(it, Boolean(it.mount)).map(([op, label, icon]) => {
    if (op === 'copyTo' || op === 'moveTo') {
      return { label, icon, children: () => transferDestinations(op === 'moveTo' ? 'move' : 'copy', it.vpath) };
    }
    return { label, icon, danger: op === 'delete', run: () => { closeItemContextMenu(true); itemOp(op, it); } };
  });
  if (tree) {
    entries.push(...folderContextEntries(it).filter(entry => !['Propriedades', 'Colar'].includes(entry.label)));
  }
  openContextPanel(entries, `Ações para ${it.name}`, trigger, x, y);
}

function bindTreeContext(node, item) {
  node.tabIndex = 0;
  node.setAttribute('role', 'button');
  node.setAttribute('aria-haspopup', 'menu');
  node.setAttribute('aria-keyshortcuts', 'Shift+F10 ContextMenu');
  function openAtNode() {
    const { left, bottom } = node.getBoundingClientRect();
    openItemContextMenu(item, node, left, bottom, true);
  }
  node.addEventListener('contextmenu', event => {
    event.preventDefault();
    event.stopPropagation();
    if (event.clientX || event.clientY) openItemContextMenu(item, node, event.clientX, event.clientY, true);
    else openAtNode();
  });
  node.addEventListener('keydown', event => {
    if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
      event.preventDefault();
      openAtNode();
    } else if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      navigate(item.vpath);
    }
  });
}

function contextKeydown(event) {
  const panel = event.target.closest('.item-context-menu');
  if (!panel || !contextPanels.includes(panel)) return;
  const level = contextPanels.indexOf(panel);
  if ((event.key === 'ArrowLeft' || event.key === 'Escape') && level > 0) {
    event.preventDefault();
    const anchor = panel.anchor;
    closeContextLevels(level);
    anchor.focus();
    return;
  }
  if (isPlayerBackKey(event.key) || event.key === 'Tab') {
    if (event.key !== 'Tab') event.preventDefault();
    closeItemContextMenu(true);
    return;
  }
  const buttons = contextButtons(panel);
  const current = buttons.indexOf(document.activeElement);
  const last = buttons.length - 1;
  const positions = {
    ArrowDown: current === last ? 0 : current + 1,
    ArrowUp: current <= 0 ? last : current - 1,
    Home: 0,
    End: last,
  };
  if (['Select','OK','Accept'].includes(event.key)) {
    event.preventDefault();
    if (!event.repeat && current >= 0) buttons[current].click();
  } else if (event.key === 'ArrowRight' && event.target.getAttribute('aria-haspopup') === 'menu') {
    event.preventDefault();
    event.target.click();
  } else if (Object.hasOwn(positions, event.key)) {
    event.preventDefault();
    buttons[positions[event.key]]?.focus();
  }
}

document.addEventListener('keydown', contextKeydown);
document.addEventListener('pointerdown', event => {
  if (!contextPanels.some(panel => panel.contains(event.target))) closeItemContextMenu();
});
window.addEventListener('resize', () => closeItemContextMenu(true));
document.addEventListener('scroll', event => {
  if (!contextPanels.includes(event.target)) closeItemContextMenu(true);
}, true);

let fileClipboard = null;
let currentFolderAcceptsTransfer = false;
let transferRunning = false;

function refreshTransferActions() {
  const selected = [...document.querySelectorAll('#listing tbody input:checked')];
  const canCopy = state.path !== '/' && selected.length > 0 &&
    selected.every(input => input.dataset.copy === 'true');
  const canMove = state.path !== '/' && selected.length > 0 && selected.every(input => input.dataset.move === 'true');
  $('#btnCopyItems').disabled = !canCopy;
  $('#btnCutItems').disabled = !canMove;
  $('#btnCopyTo').disabled = !canCopy;
  $('#btnMoveTo').disabled = !canMove;
  $('#btnPasteItems').disabled = !fileClipboard || !currentFolderAcceptsTransfer || !canTransferTo(fileClipboard.paths, state.path) || transferRunning;
  $('#pasteItemsLabel').textContent = fileClipboard ? `Colar (${fileClipboard.paths.length})` : 'Colar';
}

function setFileClipboard(action, paths) {
  if (!paths.length) return;
  fileClipboard = { action, paths };
  refreshTransferActions();
  toast(action === 'move'
    ? `${paths.length} item(ns) para mover. Abra o destino e clique em Colar.`
    : `${paths.length} item(ns) para copiar. Abra o destino e clique em Colar.`);
}

async function transferFiles(action, paths, destination) {
  if (transferRunning) return paths;
  transferRunning = true;
  refreshTransferActions();
  const failed = [];
  let firstError = '';
  let firstWarning = '';
  try {
    for (const path of paths) {
      try {
        const result = await api(action, { method: 'POST', data: { path, to: destination } });
        if (result.warning && !firstWarning) firstWarning = result.warning;
      } catch (error) {
        failed.push(path);
        if (!firstError) firstError = error.message;
      }
    }
    const completed = paths.length - failed.length;
    if (failed.length) {
      toast(`${completed} de ${paths.length} cópias ou movimentos concluídos. ${firstError}${firstWarning ? ' ' + firstWarning : ''}`, true);
    } else if (firstWarning) {
      toast(firstWarning, true);
    } else {
      toast(action === 'move' ? `${completed} item(ns) movido(s).` : `${completed} item(ns) copiado(s).`);
    }
    await navigate(state.path);
    return failed;
  } finally {
    transferRunning = false;
    refreshTransferActions();
  }
}

async function pasteFiles(destination = state.path) {
  const clipboard = fileClipboard;
  if (!clipboard || transferRunning || !canTransferTo(clipboard.paths, destination)) return;
  const failed = await transferFiles(clipboard.action, clipboard.paths, destination);
  if (clipboard.action === 'move' && fileClipboard === clipboard) {
    fileClipboard = failed.length ? { action: clipboard.action, paths: failed } : null;
  }
  refreshTransferActions();
}

function openTransferDestination(action, paths) {
  if (!paths.length || transferRunning) return;
  const title = action === 'move' ? 'Mover para' : 'Copiar para';
  const roots = transferRoots(paths);
  let destination = null;
  let pending = [...paths];
  openModal(title, `
    <p id="transferDestinationLabel">Expanda um local a partir da raiz e selecione uma pasta.</p>
    <div class="transfer-tree" id="transferTree"></div>
  `, async () => {
    if (!destination || transferRunning) return true;
    const button = $('#modalOk');
    button.disabled = true;
    try {
      pending = await transferFiles(action, pending, destination);
      return pending.length > 0;
    } finally {
      button.disabled = false;
    }
  }, action === 'move' ? 'Mover aqui' : 'Copiar aqui');

  const button = $('#modalOk');
  const tree = $('#transferTree');
  const label = $('#transferDestinationLabel');
  button.disabled = true;

  function folderNode(name, path, displayPath, icon = '028-pasta.png') {
    const details = document.createElement('details');
    const title = document.createElement('summary');
    title.innerHTML = `${uiIcon(icon)} ${esc(name)}`;
    const choose = document.createElement('button');
    choose.type = 'button';
    choose.className = 'btn link';
    choose.innerHTML = `${uiIcon(action === 'move' ? 'ui-mover-para.png' : 'ui-copiar-para.png')} Selecionar esta pasta`;
    choose.disabled = true;
    choose.onclick = () => {
      destination = path;
      label.textContent = `Destino: ${displayPath}`;
      button.disabled = false;
    };
    const children = document.createElement('div');
    let loaded = false;
    details.append(title, choose, children);
    details.addEventListener('toggle', async () => {
      if (!details.open || loaded || !canTransferTo(paths, path)) return;
      loaded = true;
      children.textContent = 'Carregando…';
      try {
        const listing = await fetchJson(`?action=list&path=${encodeURIComponent(path)}`);
        choose.disabled = !destinationWritable(listing);
        const folders = transferFolders(listing);
        children.replaceChildren(...folders.map(item => folderNode(item.name, item.vpath, `${displayPath} / ${item.name}`)));
        if (!folders.length) children.textContent = 'Sem subpastas disponíveis.';
      } catch (error) {
        children.textContent = error.message;
        loaded = false;
      }
    });
    return details;
  }

  const root = document.createElement('details');
  root.open = true;
  const rootLabel = document.createElement('summary');
  rootLabel.innerHTML = `${uiIcon('108-casa.png')} Raiz virtual`;
  root.append(rootLabel, ...roots.map(location => folderNode(location.name, '/' + location.id, location.name, mountIconFilename(location))));
  tree.append(root);
  if (!roots.length) label.textContent = 'Nenhum local disponível para gravação.';
}

$('#btnCopyItems').onclick = () => setFileClipboard('copy', selectedPaths());
$('#btnCutItems').onclick = () => setFileClipboard('move', selectedPaths());
$('#btnCopyTo').onclick = () => openTransferDestination('copy', selectedPaths());
$('#btnMoveTo').onclick = () => openTransferDestination('move', selectedPaths());
$('#btnPasteItems').onclick = () => pasteFiles();

function describeCurrentFolder() {
  const path = state.path;
  const listing = currentListing?.vpath === path ? currentListing : null;
  const id = path.split('/')[1];
  const location = listing?.loc || state.locations.find(entry => entry.id === id);
  const items = listing?.items;
  return {
    name: path === '/' ? 'Raiz virtual' : remoteFolderNames.get(path) || (path === '/' + id ? location?.name : null) || path.split('/').at(-1),
    vpath: path,
    isDir: true,
    mount: location,
    mtime: listing?.directory?.mtime,
    writable: path !== '/' && (listing?.remote ? Boolean(listing.writable) : location?.access === 'RW'),
    visibleFiles: items?.filter(item => !item.isDir).length,
    visibleFolders: items?.filter(item => item.isDir).length,
  };
}

function showProperties(item) {
  const location = item.mount || state.locations.find(entry => entry.id === item.vpath.split('/')[1]);
  const extension = !item.isDir && item.name.includes('.') ? item.name.split('.').at(-1).toUpperCase() : '';
  const type = item.vpath === '/' ? 'Raiz virtual' : item.isDir ? 'Pasta' : extension ? `Arquivo ${extension}` : 'Arquivo';
  const access = item.vpath === '/' ? null : item.writable === false ? 'Somente leitura (RO)'
    : item.writable === true ? 'Leitura e gravação (RW)' : location?.access;
  const fields = [
    ['Nome', item.name],
    ['Tipo', type],
    ['Caminho virtual', item.vpath],
    ['Local', location?.name],
    ['Acesso', access],
    ['Tamanho', item.isDir || item.size == null ? null : fmtSize(item.size)],
    ['Modificado', item.mtime ? fmtDate(item.mtime) : null],
    ['Pastas visíveis', item.visibleFolders],
    ['Arquivos visíveis', item.vpath === '/' ? null : item.visibleFiles],
  ];
  openModal('Propriedades', `<dl class="file-properties">${fields.filter(([, value]) => value != null)
    .map(([label, value]) => `<dt>${esc(label)}</dt><dd>${esc(value)}</dd>`).join('')}</dl>`,
  () => false, 'Fechar');
}

function folderContextEntries(folder) {
  const fromAction = (label, icon, run, disabled = false) => ({
    label, icon, disabled,
    run: () => { closeItemContextMenu(true); run(); },
  });
  const entries = [];
  if (folder.writable && folder.canReceive !== false) {
    entries.push(
      fromAction('Nova pasta', '101-mais.png', () => newFolderAt(folder.vpath)),
      fromAction('Enviar arquivos', '088-transferir.png', () => chooseUploadFolder(folder.vpath)),
    );
  }
  if (folder.writable && folder.canReceive !== false && folder.vpath !== '/') {
    entries.push(fromAction('Colar', 'ui-colar.png', () => pasteFiles(folder.vpath),
      !fileClipboard || !canTransferTo(fileClipboard.paths, folder.vpath) || transferRunning));
  }
  entries.push(
    fromAction('Atualizar', 'ui-atualizar.png', () => navigate(folder.vpath)),
    fromAction('Propriedades', 'ui-propriedades.png', () => showProperties(folder)),
  );
  return entries;
}

function openFolderContextMenu(x, y) {
  const folder = describeCurrentFolder();
  openContextPanel(folderContextEntries(folder), `Ações da pasta ${folder.name}`, folderSurface, x, y);
}

folderSurface.addEventListener('contextmenu', event => {
  event.preventDefault();
  openFolderContextMenu(event.clientX, event.clientY);
});
folderSurface.addEventListener('keydown', event => {
  if (event.target !== folderSurface || (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10'))) return;
  event.preventDefault();
  const { left, top } = folderSurface.getBoundingClientRect();
  openFolderContextMenu(left + 12, top + 12);
});

const explorerView = $('#explorerView');
try {
  const savedView = localStorage.getItem('explorer-view');
  if (['details','icons','thumbs'].includes(savedView)) explorerView.value = savedView;
} catch {}
folderSurface.dataset.explorerView = explorerView.value;
explorerView.onchange = () => {
  folderSurface.dataset.explorerView = explorerView.value;
  try { localStorage.setItem('explorer-view',explorerView.value); } catch {}
  if (explorerView.value === 'thumbs') {
    for (const item of $('#listing').querySelectorAll('[data-thumbnail-url]')) addExplorerThumbnail(item);
  }
};

function addExplorerThumbnail(item) {
  if (item.querySelector('.explorer-thumbnail')) return;
  const image = document.createElement('img');
  image.className = 'explorer-thumbnail';
  image.alt = '';
  image.loading = 'lazy';
  image.decoding = 'async';
  image.onload = () => item.classList.add('has-thumbnail');
  image.onerror = () => image.remove();
  image.src = item.dataset.thumbnailUrl;
  item.prepend(image);
}

function focusExplorerListing() {
  ($('#listing .item-name') || folderSurface).focus({preventScroll:true});
}

function renderListing(items) {
  closeItemContextMenu();
  const tbody = $('#listing tbody');
  tbody.innerHTML = '';
  $('#btnZip').disabled = true;
  $('#btnArchiveCreate').disabled = true;
  $('#btnPublishMedia').disabled = true;
  $('#emptyMsg').classList.toggle('hidden', items.length > 0);
  for (const it of items) {
    const tr = document.createElement('tr');
    const roFlag = (it.mount && it.mount.access === 'RO') || it.writable === false;
    tr.innerHTML = `
      <td><input type="checkbox" aria-label="Selecionar ${esc(it.name)}"></td>
      <td><button type="button" class="item-name" aria-haspopup="menu" aria-keyshortcuts="Shift+F10 ContextMenu">
        <span class="explorer-item-art" aria-hidden="true">${it.isDir ? (it.mount ? locationIcon({ ...it.mount, receivedShare:it.receivedShare }) : folderIcon(it.name, it.icon, it.receivedShare)) : fileIcon(it.name)}</span>
        <span class="explorer-item-label">${esc(it.name)}</span>
      </button> ${roFlag ? '<span class="ro-flag">RO</span>' : it.mount?.access === 'RW' && it.remote ? '<span class="ro-flag">RW</span>' : ''}</td>
      <td class="num">${it.isDir ? '—' : fmtSize(it.size)}</td>
      <td>${fmtDate(it.mtime)}</td>`;
    const checkbox = tr.querySelector('input');
    checkbox.value = it.vpath;
    checkbox.dataset.file = String(!it.isDir);
    checkbox.dataset.copy = String(itemCanTransfer(it, 'copy'));
    checkbox.dataset.move = String(itemCanTransfer(it, 'move'));
    checkbox.dataset.remote = String(Boolean(it.remote));
    checkbox.disabled = Boolean(it.remote && !itemCanTransfer(it, 'copy') && !itemCanTransfer(it, 'move'));
    checkbox.onchange = () => {
      const selected = [...tbody.querySelectorAll('input:checked')];
      refreshTransferActions();
      const allLocal = selected.length > 0 && selected.every(input => input.dataset.remote === 'false');
      $('#btnZip').disabled = !allLocal;
      $('#btnArchiveCreate').disabled = !allLocal;
      $('#btnPublishMedia').disabled = !allLocal || selected.some(input => input.dataset.file !== 'true');
    };
    const name = tr.querySelector('.item-name');
    if (!it.isDir && !it.remote && it.readable !== false && it.size > 0 && it.size <= 8*1024*1024 &&
        /\.(?:jpe?g|png|webp|avif|gif|bmp)$/i.test(it.name) && applicationCanOpen(it.vpath,'media')) {
      const art = name.querySelector('.explorer-item-art');
      art.dataset.thumbnailUrl = API + '?' + new URLSearchParams({action:'preview',path:it.vpath});
      if (explorerView.value === 'thumbs') addExplorerThumbnail(art);
    }
    name.onclick = () => {
      if (!it.isDir && it.canDownload === false) {
        toast('Este item não está disponível para download no PHPDesktopAiR.', true);
        return;
      }
      itemOp(it.isDir ? 'open' : it.remote && !canRemotePreview(it) && !canOpenCode(it) && !officeFileType(it) ? 'download' : 'view', it);
    };
    tr.addEventListener('contextmenu', event => {
      event.preventDefault();
      event.stopPropagation();
      if (event.clientX || event.clientY) {
        openItemContextMenu(it, name, event.clientX, event.clientY);
      } else {
        const { left, bottom } = name.getBoundingClientRect();
        openItemContextMenu(it, name, left, bottom);
      }
    });
    name.addEventListener('keydown', event => {
      if (event.key !== 'ContextMenu' && !(event.shiftKey && event.key === 'F10')) return;
      event.preventDefault();
      const { left, bottom } = name.getBoundingClientRect();
      openItemContextMenu(it, name, left, bottom);
    });
    tbody.appendChild(tr);
  }
  refreshTransferActions();
}

// ---------- navegação ----------
let navigationRequest = 0;

async function navigate(vpath, focusListing = false) {
  remotePreviewRequest?.abort();
  remotePreviewRequest = null;
  closeItemContextMenu();
  const request = ++navigationRequest;
  try {
    const data = await fetchJson(`?action=list&path=${encodeURIComponent(vpath)}`);
    if (request !== navigationRequest) return;
    closeItemContextMenu();
    state.path = vpath;
    currentListing = data;
    $('#fileInput').accept = (data.loc?.classification?.extensions || []).map(ext => '.' + ext).join(',');
    currentFolderAcceptsTransfer = destinationWritable(data);
    const playlistButton = $('#btnPlaylist');
    playlistButton.classList.add('hidden');
    playlistButton.onclick = null;
    if (/^\/(?:~google-drive|~onedrive)(?:\/|$)/.test(vpath)) {
      for (const item of data.items) {
        if (item.isDir) remoteFolderNames.set(item.vpath, item.name);
      }
    }
    renderBreadcrumbs();
    renderListing(data.items);
    if (focusListing === true && activeFileWindow?.key === 'app:files') focusExplorerListing();
    renderQuota(data.quota);
    const canWriteFolder = vpath !== '/' && (data.remote ? Boolean(data.writable) : data.loc?.access === 'RW');
    $('#btnNewFolder').disabled = !canWriteFolder;
    $('#btnUpload').disabled = !canWriteFolder;
    const playlist = data.remote ? [] : folderPlaylist(data.items);
    if (applicationCanOpen(vpath,'media') && playlist.length > 0) {
      playlistButton.classList.remove('hidden');
      playlistButton.onclick = () => openPlaylist(playlist);
    }
    const rootId = vpath.split('/')[1];
    if (rootId) { state.expanded.add(rootId); }
    await renderTree();
  } catch (e) {
    if (request === navigationRequest) toast(e.message, true);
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
  const { users, selected, groups, selectedGroups } = await fetchJson('?' + params);
  const options = users.map(user => `
    <label><input type="checkbox" data-share-user value="${user.id}" ${selected.includes(user.id) ? 'checked' : ''}>
      ${esc(user.username)}</label>`).join('');
  const groupOptions = groups.map(group => `
    <label><input type="checkbox" data-share-group value="${group.id}" ${selectedGroups.includes(group.id) ? 'checked' : ''}>
      ${esc(group.name)}</label>`).join('');
  openModal('Compartilhar pasta', `
    <p>Escolha quem pode abrir e baixar arquivos de <strong>${esc(item.name)}</strong>.</p>
    <h4>Usuários</h4>
    ${options || '<p>Nenhum outro usuário cadastrado.</p>'}
    <h4>Grupos</h4>
    ${groupOptions || '<p>Nenhum grupo cadastrado.</p>'}
  `, async () => {
    const checked = selector => [...$('#modalBody').querySelectorAll(selector)]
      .map(input => Number(input.value));
    await api('saveFolderShare', { method: 'POST', data: {
      path: item.vpath, recipients: checked('[data-share-user]:checked'),
      groups: checked('[data-share-group]:checked'),
    } });
    toast('Compartilhamento atualizado.');
    return false;
  }, 'Salvar');
}

async function itemOp(op, it) {
  try {
    switch (op) {
      case 'open': navigate(it.vpath,true); break;
      case 'copy': setFileClipboard('copy', [it.vpath]); break;
      case 'cut': setFileClipboard('move', [it.vpath]); break;
      case 'copyTo': openTransferDestination('copy', [it.vpath]); break;
      case 'moveTo': openTransferDestination('move', [it.vpath]); break;
      case 'pasteInto': await pasteFiles(it.vpath); break;
      case 'properties': showProperties(it); break;
      case 'icon':
        openModal('Alterar ícone', folderIconPicker(it.icon, it.name), async () => {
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
      case 'view': await viewFile(it); break;
      case 'viewText': await openCodeEditor(it,true); break;
      case 'archiveInspect': await inspectExplorerZip(it); break;
      case 'archiveExtract': await extractExplorerZip(it); break;
      case 'viewOffice': await openOfficeDocument(it); break;
      case 'editImage': await editImage(it); break;
      case 'rename': {
        const newName = prompt('Novo nome:', it.name);
        if (!newName || newName === it.name) break;
        await api('rename', { method: 'POST', data: { path: it.vpath, name: newName } });
        toast('Renomeado.');
        navigate(state.path);
        break;
      }
      case 'delete': {
        const message = it.vpath.startsWith('/~google-drive/')
          ? `Mover "${it.name}" para a lixeira do Google Drive?`
          : isOneDrivePath(it.vpath) ? `Mover "${it.name}" para a lixeira do OneDrive?`
            : it.remote ? `Excluir "${it.name}" no servidor WebDAV? Se for uma pasta, seu conteúdo também poderá ser excluído.`
            : `Excluir "${it.name}"?`;
        if (!confirm(message)) break;
        await api('delete', { method: 'POST', data: { path: it.vpath } });
        toast('Excluído.');
        navigate(state.path);
        break;
      }
    }
  } catch (e) { toast(e.message, true); }
}

function playbackElement(kind, url) {
  const src = esc(url);
  return kind === 'audio'
    ? `<audio src="${src}" controls preload="metadata"></audio>`
    : `<video src="${src}" controls playsinline preload="metadata"></video>`;
}

function openPlaylist(tracks) {
  if (!appAvailable('media')) return;
  openModal('Playlist da pasta', `
    <div class="media-preview folder-playlist">
      <div id="playlistPlayer" class="playlist-player"></div>
      <p id="playlistError" class="hidden" role="status">O navegador não conseguiu reproduzir este arquivo. Escolha outra faixa ou baixe o arquivo.</p>
      <div class="playlist-controls">
        <button type="button" class="btn" id="playlistPrevious">Anterior</button>
        <button type="button" class="btn" id="playlistNext">Próximo</button>
        <a class="btn link" id="playlistDownload">Baixar faixa</a>
      </div>
      <label for="playlistTrack">Faixa</label>
      <select id="playlistTrack">
        ${tracks.map((track, index) => `<option value="${index}">${index + 1}. ${esc(track.name)}</option>`).join('')}
      </select>
    </div>`, () => false, 'Fechar');

  const host = $('#playlistPlayer');
  const select = $('#playlistTrack');
  const previous = $('#playlistPrevious');
  const next = $('#playlistNext');
  const error = $('#playlistError');
  const download = $('#playlistDownload');
  let current = 0;

  function load(index) {
    if (index < 0 || index >= tracks.length) return;
    host.querySelector('audio, video')?.pause();
    current = index;
    const track = tracks[index];
    select.value = String(index);
    previous.disabled = index === 0;
    next.disabled = index === tracks.length - 1;
    const path = encodeURIComponent(track.vpath);
    download.href = `${API}?action=download&path=${path}`;
    error.classList.add('hidden');
    host.innerHTML = playbackElement(track.kind, `${API}?action=preview&path=${path}`);
    const player = host.firstElementChild;
    player.onerror = () => {
      if (player.isConnected) error.classList.remove('hidden');
    };
    player.onended = () => {
      if (player.isConnected) load(index + 1);
    };
    // Se a reprodução automática for bloqueada, os controles nativos continuam disponíveis.
    player.play().catch(() => {});
  }

  previous.onclick = () => load(current - 1);
  next.onclick = () => load(current + 1);
  select.onchange = () => load(Number(select.value));
  load(0);
}

function canRemotePreview(item) {
  return item.remote && !item.isDir && item.canDownload !== false &&
    (item.nativeDocument || /\.(?:pdf|jpe?g|png|gif|webp|avif|bmp)$/i.test(item.name));
}

async function previewMedia(item) {
  const key = 'preview:' + item.vpath;
  const existing = fileWindows.get(key);
  if (existing) {
    showFileWindow(existing);
    return true;
  }
  const path = encodeURIComponent(item.vpath);
  const url = `${API}?action=preview&path=${path}`;
  let previewUrl = url;
  let blob = null;
  let response;
  if (item.remote) {
    remotePreviewRequest?.abort();
    const controller = new AbortController();
    remotePreviewRequest = controller;
    try {
      response = await fetch(url, { credentials: 'same-origin', signal: controller.signal });
      if (!response.ok) {
        const error = await response.json().catch(() => ({}));
        throw new Error(error?.error || 'Não foi possível abrir a prévia remota.');
      }
      blob = await response.blob();
      if (controller.signal.aborted) return true;
    } catch (error) {
      if (controller.signal.aborted) return true;
      throw error;
    } finally {
      if (remotePreviewRequest === controller) remotePreviewRequest = null;
    }
  } else {
    response = await fetch(url, { method: 'HEAD', credentials: 'same-origin' });
    if (response.status === 415) return false;
    if (!response.ok) throw new Error('Não foi possível abrir o arquivo.');
  }
  const mime = response.headers.get('Content-Type') || '';
  if (blob) {
    if (!mime.startsWith('image/') && mime !== 'application/pdf') {
      throw new Error('O formato da prévia remota não é compatível.');
    }
    previewUrl = URL.createObjectURL(blob);
  }
  const src = esc(previewUrl);
  let player;
  if (mime.startsWith('image/')) {
    player = `<img src="${src}" alt="${esc(item.name)}">`;
  } else if (mime.startsWith('audio/') || mime.startsWith('video/')) {
    player = playbackElement(mime.split('/')[0], url);
  } else if (mime === 'application/pdf') {
    player = `<iframe src="${src}" title="${esc(item.name)}"></iframe>`;
  } else {
    return false;
  }

  const download = esc(`${API}?action=download&path=${path}`);
  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document media-window';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-modal', 'true');
  panel.setAttribute('aria-label', item.name);
  panel.innerHTML = `
    <header class="office-titlebar">
      <span class="office-brand">${fileIcon(item.name)}</span>
      <strong class="office-filename" title="${esc(item.name)}">${esc(item.name)}</strong>
      <a class="btn office-window-button" href="${download}" title="Baixar" aria-label="Baixar arquivo">${uiIcon('119-baixar.png')}</a>
      ${mime.startsWith('image/') && canEditImage(item) && applicationCanOpen(item.vpath,'paint') ?
        `<button type="button" class="btn office-window-button" data-media-edit title="Editar imagem" aria-label="Editar imagem">${uiIcon('112-lapis.png')}</button>` : ''}
      <button class="btn office-window-button" type="button" data-window-minimize title="Minimizar" aria-label="Minimizar">−</button>
      <button class="btn office-window-button office-expand" type="button" data-window-fullscreen title="Tela cheia" aria-label="Tela cheia" aria-pressed="false"><span aria-hidden="true"></span></button>
      <button class="btn office-window-button office-close" type="button" data-window-close title="Fechar prévia" aria-label="Fechar prévia">×</button>
    </header>
    <div class="media-window-content">
      ${player}
      <p class="office-note" role="status" hidden>O navegador não conseguiu abrir este arquivo.</p>
    </div>`;
  let windowState;
  try {
    const current = fileWindows.get(key);
    if (current) {
      if (blob) URL.revokeObjectURL(previewUrl);
      showFileWindow(current);
      return true;
    }
    windowState = registerFileWindow(key, item, panel);
  } catch (error) {
    if (blob) URL.revokeObjectURL(previewUrl);
    throw error;
  }
  const playback = panel.querySelector('audio, video');
  windowState.onHide = () => playback?.pause();
  windowState.onClose = () => {
    if (blob) URL.revokeObjectURL(previewUrl);
  };
  panel.querySelector('[data-media-edit]')?.addEventListener('click', () => {
    hideFileWindow(windowState);
    itemOp('editImage', item);
  });
  const media = panel.querySelector('img, audio, video');
  if (media) media.onerror = () => { panel.querySelector('.office-note').hidden = false; };
  return true;
}

function canOpenCode(item) {
  return !item.isDir && item.canDownload !== false && Boolean(codeLanguage(item.name, item.mime || item.mimeType));
}

async function viewFile(it) {
  if (!it.remote && /\.zip$/i.test(it.name)) { await inspectExplorerZip(it); return; }
  const app = associatedApp(it);
  if (app && !applicationCanOpen(it.vpath,app)) return itemOp('download', it);
  if (csvFile(it)) {
    try { await openCsvTable(it); } catch (error) { toast(error.message, true); }
    return;
  }
  if (officeFileType(it)) {
    try { await openOfficeDocument(it); } catch (error) { toast(error.message, true); }
    return;
  }
  if (canOpenCode(it)) {
    try { await openCodeEditor(it); } catch (error) { toast(error.message, true); }
    return;
  }
  try {
    if (applicationCanOpen(it.vpath,'media') && await previewMedia(it)) return;
  } catch (e) {
    toast(e.message, true);
    return;
  }
  if (!applicationCanOpen(it.vpath,'code')) return itemOp('download', it);
  try {
    await openCodeEditor(it,true);
  } catch (e) {
    // não legível como texto → download
    window.open(`${API}?action=download&path=${encodeURIComponent(it.vpath)}`, '_blank');
  }
}

// ---------- upload ----------
async function doUpload(files, path = state.path) {
  if (path === '/') { toast('Entre em um local antes de enviar.', true); return; }
  if (path === state.path && $('#btnUpload').disabled) { toast('Este local é somente leitura.', true); return; }
  for (const file of files) {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('path', path);
    try {
      const r = await api('upload', { method: 'POST', formData: fd });
      toast(`Enviado: ${r.name}`);
    } catch (e) { toast(`${file.name}: ${e.message}`, true); }
  }
  if (state.path === path) navigate(path);
}

// ---------- gestão de locais (admin) ----------
function openLocationsManager() {
  closeModal();
  openControlPanel('locations');
}

async function renderAdminLocations(host) {
  host.textContent = 'Carregando locais…';
  try {
    const { locations, users, types, typeApps } = await api('locationSettings');
    if (!host.isConnected) return;
    host.innerHTML = '<section class="admin-card"><header class="admin-card-head"><div><h2>Locais da raiz virtual</h2>' +
      '<p data-location-count aria-live="polite"></p></div><button type="button" class="btn primary" data-new-location>＋ Novo local</button></header>' +
      '<div class="admin-filters"><label>Buscar local<input type="search" data-location-search placeholder="Nome, ID ou caminho"></label>' +
      '<label>Classificação<select data-location-filter><option value="">Todas</option><option value="general">Geral</option></select></label></div>' +
      '<div class="location-admin-list" data-location-rows></div></section>' +
      '<section class="admin-card location-types-card"><header class="admin-card-head"><h2>Tipos de local</h2>' +
      '<button type="button" class="btn" data-new-location-type>＋ Novo tipo</button></header><div class="location-admin-list" data-location-types></div></section>';
    const get = selector => host.querySelector(selector);
    const filter = get('[data-location-filter]');
    filter.append(...types.map(type => new Option(type.name,type.id)));
    function paintLocations() {
      const term = get('[data-location-search]').value.trim().toLocaleLowerCase('pt-BR');
      const rows = locations.filter(loc => (!filter.value || (loc.classification?.id || 'general') === filter.value) &&
        [loc.name,loc.id,loc.path].some(value => value?.toLocaleLowerCase('pt-BR').includes(term)));
      get('[data-location-count]').textContent = rows.length === 1 ? '1 local exibido' : rows.length + ' locais exibidos';
      get('[data-location-rows]').innerHTML = rows.map(loc =>
        '<article class="location-admin-row"><div class="location-admin-identity">' + locationIcon(loc) +
        '<div><strong>' + esc(loc.name) + '</strong><small>/' + esc(loc.id) + ' · ' + esc(loc.path) + '</small></div></div>' +
        '<div class="location-admin-tags"><span class="admin-status ' + (loc.disabled ? 'is-deleted' : 'is-active') + '">' +
        (loc.disabled ? 'Removido' : esc(loc.access)) + '</span><span class="admin-status">' +
        esc(loc.classification?.name || 'Geral') + '</span></div><div class="location-admin-actions">' +
        '<button type="button" class="btn" data-location-action="classify" data-id="' + esc(loc.id) + '">Classificar</button>' +
        (loc.source === 'database' ? '<button type="button" class="btn" data-location-action="edit" data-id="' + esc(loc.id) + '">' +
          (loc.disabled ? 'Editar e reativar' : 'Editar') + '</button>' +
          (loc.disabled ? '' : '<button type="button" class="btn danger" data-location-action="remove" data-id="' +
          esc(loc.id) + '">Remover</button>') : '<span class="small muted">locations.json</span>') +
        '</div></article>').join('') || '<p>Nenhum local encontrado.</p>';
    }
    get('[data-location-types]').innerHTML = '<div class="location-admin-row"><div class="location-admin-identity">' +
      folderIcon('Geral','folder') + '<div><strong>Geral</strong><small>Todos os aplicativos e extensões</small></div></div></div>' +
      types.map(type => {
        const assigned = locations.filter(loc => loc.classification?.id === type.id).length;
        const appLabels = type.apps.map(app => typeApps[app]).filter(Boolean).join(', ') || 'Nenhum aplicativo';
        return '<article class="location-admin-row"><div class="location-admin-identity">' + folderIcon(type.name,type.icon) +
          '<div><strong>' + esc(type.name) + '</strong><small>' + esc(appLabels) + '</small><small>' +
          esc(type.extensions.join(', ') || 'Todas as extensões') + '</small></div></div>' +
          '<div class="location-admin-tags"><span class="admin-status">' + assigned + (assigned === 1 ? ' local' : ' locais') +
          '</span></div><div class="location-admin-actions"><button type="button" class="btn" data-type-action="edit" data-id="' +
          esc(type.id) + '">Editar</button><button type="button" class="btn danger" data-type-action="remove" data-id="' +
          esc(type.id) + '" ' + (assigned ? 'disabled' : '') + '>Excluir</button></div></article>';
      }).join('');
    get('[data-location-search]').oninput = paintLocations;
    filter.onchange = paintLocations;
    get('[data-new-location]').onclick = () => openLocationEditor(null,users);
    get('[data-new-location-type]').onclick = () => openLocationTypeEditor(null,typeApps);
    host.onclick = async event => {
      const button = event.target.closest('[data-location-action],[data-type-action]');
      if (!button) return;
      const { id, locationAction, typeAction } = button.dataset;
      try {
        if (typeAction) {
          const type = types.find(item => item.id === id);
          if (typeAction === 'edit') return openLocationTypeEditor(type,typeApps);
          if (!confirm('Excluir o tipo "' + type.name + '"?')) return;
          await api('deleteLocationType',{method:'POST',data:{id}});
          toast('Tipo excluído.');
        } else {
          const loc = locations.find(item => item.id === id);
          if (locationAction === 'edit') return openLocationEditor(loc,users);
          if (locationAction === 'classify') return openLocationClassification(loc,types,typeApps);
          if (!confirm('Retirar "' + loc.name + '" da raiz virtual? Os arquivos serão preservados.')) return;
          await api('removeLocation',{method:'POST',data:{id}});
          if (state.path.split('/')[1] === id) state.path = '/';
          if (appAvailable('files')) await refreshAll();
          toast('Local retirado da raiz virtual.');
        }
        if (host.isConnected) renderAdminLocations(host);
      } catch (error) {
        toast(error.message,true);
      }
    };
    paintLocations();
  } catch (error) {
    if (host.isConnected) host.textContent = error.message;
  }
}

function openLocationClassification(loc, types, typeApps) {
  const options = '<option value="">Geral</option>' + types.map(type =>
    '<option value="' + esc(type.id) + '">' + esc(type.name) + '</option>').join('');
  openModal('Classificar ' + loc.name,
    '<label for="locationType">Tipo de local</label><select id="locationType">' + options + '</select>' +
    '<button type="button" class="btn link" id="editSelectedLocationType">Editar extensões, ícone e aplicativos do tipo</button>' +
    '<p class="small muted">As regras do tipo valem para todos os locais classificados com ele.</p>',
    async () => {
      const type = $('#locationType').value || null;
      await api('assignLocationType',{method:'POST',data:{id:loc.id,type}});
      if (state.path.split('/')[1] === loc.id && type && !types.find(item => item.id === type)?.apps.includes('files')) state.path = '/';
      if (appAvailable('files')) await refreshAll();
      toast('Classificação atualizada.');
      openLocationsManager();
      return true;
    },'Salvar classificação');
  const selector = $('#locationType');
  selector.value = loc.classification?.id || '';
  const edit = $('#editSelectedLocationType');
  const updateEdit = () => { edit.disabled = !selector.value; };
  selector.onchange = updateEdit;
  edit.onclick = () => {
    const selected = types.find(type => type.id === selector.value);
    if (selected) openLocationTypeEditor(selected,typeApps);
  };
  updateEdit();
}

function openLocationTypeEditor(type, typeApps) {
  const icons = [...folderIcons].map(([id,[,label]]) =>
    '<option value="' + esc(id) + '">' + esc(label) + '</option>').join('');
  const enabled = type?.apps ?? ['files'];
  const apps = Object.entries(typeApps).map(([id,label]) =>
    '<label><input type="checkbox" data-location-app value="' + esc(id) + '"' +
    (enabled.includes(id) ? ' checked' : '') + '> ' + esc(label) + '</label>').join('');
  openModal(type ? 'Editar tipo de local' : 'Novo tipo de local',
    '<label for="locationTypeName">Nome</label><input type="text" id="locationTypeName" required maxlength="120" value="' +
    esc(type?.name || '') + '"><label for="locationTypeIcon">Ícone</label><div class="location-type-icon">' +
    '<span data-location-icon-preview></span><select id="locationTypeIcon">' + icons + '</select></div>' +
    '<label for="locationTypeExtensions">Extensões permitidas</label><textarea id="locationTypeExtensions" rows="3" maxlength="1600" ' +
    'spellcheck="false" aria-describedby="locationTypeExtensionsHelp" placeholder="mp3, flac, ogg">' +
    esc(type?.extensions.join(', ') || '') + '</textarea>' +
    '<p class="small muted" id="locationTypeExtensionsHelp">Separe por vírgulas. Deixe vazio para aceitar todas.</p>' +
    '<fieldset class="location-app-options"><legend>Aplicativos com acesso</legend>' + apps + '</fieldset>',
    async () => {
      if (!$('#locationTypeName').reportValidity()) return true;
      const data = { id:type?.id || '',name:$('#locationTypeName').value,icon:$('#locationTypeIcon').value,
        extensions:$('#locationTypeExtensions').value,
        apps:[...document.querySelectorAll('[data-location-app]:checked')].map(input => input.value) };
      await api('saveLocationType',{method:'POST',data});
      if (type && !data.apps.includes('files') && state.locations.some(loc => loc.classification?.id === type.id &&
        state.path.split('/')[1] === loc.id)) state.path = '/';
      if (appAvailable('files')) await refreshAll();
      toast('Tipo de local salvo.');
      openLocationsManager();
      return true;
    },'Salvar tipo');
  const select = $('#locationTypeIcon');
  select.value = type?.icon || 'folder';
  const preview = $('#modalBody [data-location-icon-preview]');
  select.onchange = () => { preview.innerHTML = folderIcon('',select.value); };
  select.onchange();
}

function openLocationEditor(loc, users) {
  const selected = loc?.selectedUsers;
  const options = users.map(user => `
    <label><input type="checkbox" data-allowed-user value="${user.id}"
      ${selected?.includes(user.id) ? 'checked' : ''}> ${esc(user.username)}</label>`).join('');
  openModal(loc ? 'Editar local' : 'Adicionar local', `
    <label for="locId">ID na raiz virtual</label>
    <input type="text" id="locId" pattern="[A-Za-z0-9_\-]+" required value="${esc(loc?.id ?? '')}" ${loc ? 'readonly' : ''}>
    <label for="locName">Nome</label>
    <input type="text" id="locName" value="${esc(loc?.name ?? '')}">
    <label for="locPath">Caminho padrão</label>
    <input type="text" id="locPath" value="${esc(loc?.configuredPath ?? '')}">
    <label for="locWindows">Caminho no Windows</label>
    <input type="text" id="locWindows" value="${esc(loc?.pathWindows ?? '')}">
    <label for="locUnix">Caminho no Linux ou FreeBSD</label>
    <input type="text" id="locUnix" value="${esc(loc?.pathUnix ?? '')}">
    <label for="locAccess">Permissão</label>
    <select id="locAccess">
      <option value="RO" ${loc?.access === 'RO' ? 'selected' : ''}>RO · Somente leitura</option>
      <option value="RW" ${loc?.access !== 'RO' ? 'selected' : ''}>RW · Leitura e escrita</option>
    </select>
    <label for="locLimit">Limite (KiB, vazio para ilimitado)</label>
    <input type="number" id="locLimit" min="0" value="${loc?.limitKB ?? ''}">
    <label><input type="checkbox" id="locShared" ${loc?.shared ? 'checked' : ''}> Acesso geral para local com proprietário</label>
    <label><input type="checkbox" id="locGroupOnly" ${loc?.groupOnly ? 'checked' : ''}> Restringir a grupos</label>
    <label><input type="checkbox" id="locUserOnly" ${selected ? 'checked' : ''}> Restringir aos usuários selecionados</label>
    <div id="locAllowedUsers" class="${selected ? '' : 'hidden'}">${options}</div>
    <label for="locUser">ID do proprietário (opcional)</label>
    <input type="number" id="locUser" min="1" value="${loc?.userID ?? ''}">
  `, async () => {
    if (!$('#locId').reportValidity() || !$('#locUser').reportValidity() || !$('#locLimit').reportValidity()) return true;
    const optionalNumber = field => $(field).value === '' ? null : Number($(field).value);
    if (loc?.groupOnly && !$('#locGroupOnly').checked &&
        !confirm('Trocar o tipo de acesso e retirar as permissões dos grupos deste local?')) return true;
    const selectedUsers = $('#locUserOnly').checked
      ? [...$('#modalBody').querySelectorAll('[data-allowed-user]:checked')].map(field => Number(field.value))
      : null;
    await api('addLocation', { method: 'POST', data: {
      id: $('#locId').value.trim(), name: $('#locName').value.trim() || $('#locId').value.trim(),
      type: loc?.type ?? 'local',
      path: $('#locPath').value.trim(), pathWindows: $('#locWindows').value.trim(),
      pathUnix: $('#locUnix').value.trim(), access: $('#locAccess').value,
      limitKB: optionalNumber('#locLimit'), shared: $('#locShared').checked,
      groupOnly: $('#locGroupOnly').checked, selectedUsers,
      userID: optionalNumber('#locUser'), ownerUserID: loc?.ownerUserID ?? null,
      sharedWith: loc?.sharedWith ?? [],
    } });
    toast('Local salvo.');
    await refreshAll();
    await openLocationsManager();
    return true;
  }, 'Salvar');
  $('#locUserOnly').onchange = () => $('#locAllowedUsers').classList.toggle('hidden', !$('#locUserOnly').checked);
}

function openUsersManager() {
  closeModal();
  openControlPanel('users');
}

async function renderAdminUsers(host) {
  host.textContent = 'Carregando usuários…';
  try {
    const { users, groups } = await api('listUsers');
    if (!host.isConnected) return;
    const active = users.filter(user => !user.deleted);
    const metrics = [
      ['Usuários ativos',active.length,'active'],
      ['Administradores',active.filter(user => user.isAdmin).length,'role'],
      ['Contas excluídas',users.length-active.length,'inactive']
    ];
    host.innerHTML = '<div class="admin-metrics">' + metrics.map(([label,value,style]) =>
      '<div class="admin-metric admin-' + style + '"><span>' + label + '</span><strong>' + value + '</strong></div>').join('') +
      '</div><section class="admin-card"><header class="admin-card-head"><div><h2>Usuários locais</h2>' +
      '<p data-admin-user-count aria-live="polite"></p></div><button type="button" class="btn primary" data-admin-create>＋ Novo usuário</button></header>' +
      '<div class="admin-filters"><label>Buscar usuário<input type="search" data-admin-search placeholder="Nome, usuário ou e-mail"></label>' +
      '<label>Status<select data-admin-status><option value="all">Todos</option><option value="active">Ativos</option><option value="deleted">Excluídos</option></select></label></div>' +
      '<div class="admin-table-wrap" tabindex="0" aria-label="Tabela de usuários"><table class="admin-table" role="table"><thead role="rowgroup"><tr role="row">' +
      '<th scope="col" role="columnheader">Usuário</th><th scope="col" role="columnheader">Perfil</th><th scope="col" role="columnheader">Status</th><th scope="col" role="columnheader">Cota</th><th scope="col" role="columnheader">Ações</th>' +
      '</tr></thead><tbody role="rowgroup"></tbody></table></div></section>';

    const search = host.querySelector('[data-admin-search]');
    const status = host.querySelector('[data-admin-status]');
    const tbody = host.querySelector('tbody');
    const normalize = value => String(value || '').normalize('NFD').replace(/\p{M}/gu,'').toLocaleLowerCase('pt-BR');
    function paintRows() {
      const query = normalize(search.value.trim());
      const rows = users.filter(user =>
        (status.value === 'all' || user.deleted === (status.value === 'deleted')) &&
        [user.username,user.full_name,user.email].some(value => normalize(value).includes(query)));
      host.querySelector('[data-admin-user-count]').textContent = rows.length + (rows.length === 1 ? ' conta exibida' : ' contas exibidas');
      tbody.innerHTML = rows.map(user => {
        const role = user.isAdmin ? 'Administrador' : 'Usuário';
        const identity = user.full_name || user.username;
        const self = user.username === account.username;
        const actions = user.deleted
          ? [['Reativar','state'],['Apagar pasta pessoal','purge','danger']]
          : [['Editar cadastro','profile'],['Permissões','apps'],['Redefinir senha','reset'],['Alterar cota','quota'],
            ...(self ? [] : [['Marcar como excluído','state','danger']])];
        return '<tr role="row"><td role="cell"><div class="admin-user"><span class="admin-avatar" aria-hidden="true">' +
          esc(accountInitials(identity,user.username)) + '</span><div><strong>' + esc(identity) + '</strong><small>' +
          esc(['ID ' + user.id,user.full_name ? user.username : '',user.email].filter(Boolean).join(' · ')) + '</small></div></div></td><td role="cell" data-column="Perfil">' + role +
          '</td><td role="cell" data-column="Status"><span class="admin-status ' + (user.deleted?'is-deleted':'is-active') + '">' + (user.deleted?'Excluído':'Ativo') +
          '</span></td><td role="cell" data-column="Cota">' + (user.quotaKB === null ? 'Ilimitada' : fmtSize(user.quotaKB*1024)) +
          '</td><td role="cell"><details class="admin-row-menu"><summary class="btn" aria-label="Ações de ' + esc(user.username) + '">Ações</summary><div>' +
          actions.map(([label,action,style]) => '<button type="button" class="btn ' + (style || 'link') +
            '" data-admin-action="' + action + '" data-admin-user="' + user.id + '">' + label + '</button>').join('') +
          '</div></details></td></tr>';
      }).join('') || '<tr role="row"><td role="cell" colspan="5">Nenhuma conta encontrada.</td></tr>';
    }
    search.oninput = paintRows;
    status.onchange = paintRows;
    host.querySelector('[data-admin-create]').onclick = () => openCreateUser(groups);
    tbody.onclick = event => {
      const toggle = event.target.closest('summary');
      if (toggle) {
        for (const menu of tbody.querySelectorAll('details[open]')) {
          if (menu !== toggle.parentElement) menu.open = false;
        }
        return;
      }
      const button = event.target.closest('[data-admin-action]');
      if (!button) return;
      button.closest('details').open = false;
      const user = users.find(item => item.id === Number(button.dataset.adminUser));
      const actions = { state:openUserState,purge:openPurgeDialog,apps:openDesktopPermissions,reset:openPasswordReset,
        quota:openQuotaEditor,profile:current => openUserProfile(current,groups) };
      actions[button.dataset.adminAction](user);
    };
    paintRows();
  } catch (error) {
    if (host.isConnected) host.textContent = error.message;
  }
}

function openCreateUser(groups) {
  openModal('Novo usuário',
    '<label for="newUsername">Nome de usuário</label><input id="newUsername" type="text" maxlength="64" autocomplete="off" required>' +
    '<label for="newPassword">Senha temporária</label><input id="newPassword" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>' +
    '<label for="newRole">Perfil</label><select id="newRole"><option value="user">Usuário</option><option value="admin">Administrador</option></select>',
    async () => {
      const username = $('#newUsername');
      const password = $('#newPassword');
      if (!username.reportValidity() || !password.reportValidity()) return true;
      const submit = $('#modalOk');
      submit.disabled = true;
      try {
        const { user } = await api('createUser', { method:'POST', data:{
          username:username.value.trim(),password:password.value,isAdmin:$('#newRole').value==='admin'
        } });
        toast('Usuário cadastrado.');
        if (username.isConnected) openUserProfile({ ...user, groupIds:[] },groups);
      } finally {
        submit.disabled = false;
      }
      return true;
    },'Cadastrar');
}

function openPasswordReset(user) {
  openModal('Redefinir senha de ' + user.username,
    '<p>A senha temporária será <strong>123456!</strong>. A conta precisará trocar a senha para voltar a acessar o sistema.</p>' +
    '<label for="adminResetPassword">Confirme sua senha de administrador</label>' +
    '<input id="adminResetPassword" type="password" autocomplete="current-password" required>',
    async () => {
      const input = $('#adminResetPassword');
      if (!input.reportValidity()) return true;
      const submit = $('#modalOk');
      submit.disabled = true;
      try {
        const result = await api('resetUserPassword', { method:'POST', data:{ id:user.id,password:input.value } });
        if (result.own) {
          location.reload();
          return true;
        }
        toast('Senha temporária definida. A troca será exigida no próximo acesso.');
      } finally {
        submit.disabled = false;
      }
    }, 'Redefinir senha');
}

function openUserState(user) {
  openModal(user.deleted ? 'Reativar conta' : 'Marcar conta como excluída', `
    <p><strong>${esc(user.username)}</strong> ${user.deleted
      ? 'voltará a ter acesso ao sistema com suas permissões.'
      : 'perderá o acesso ao sistema. Sua pasta pessoal será preservada.'}</p>
  `, async () => {
    await api('setUserDeleted', { method: 'POST', data: { id: user.id, deleted: !user.deleted } });
    toast(user.deleted ? 'Conta reativada.' : 'Conta marcada como excluída.');
    await refreshAll();
    await openUsersManager();
    return true;
  }, user.deleted ? 'Reativar' : 'Marcar como excluído');
}

function openPurgeDialog(user) {
  openModal('Apagar pasta pessoal', `
    <p>Esta ação apaga definitivamente os arquivos dentro de <strong>data/user/${user.id}/</strong>.</p>
    <label for="purgeUsername">Digite ${esc(user.username)} para confirmar</label>
    <input type="text" id="purgeUsername" autocomplete="off" required>
    <label for="purgePassword">Sua senha de administrador</label>
    <input type="password" id="purgePassword" autocomplete="current-password" required>
  `, async () => {
    const name = $('#purgeUsername').value;
    const password = $('#purgePassword').value;
    if (name !== user.username || !password) throw new Error('Confira o nome da conta e sua senha.');
    const button = $('#modalOk');
    button.disabled = true;
    try {
      const { removed } = await api('purgeUserHome', {
        method: 'POST', data: { id: user.id, confirmation: name, password },
      });
      toast(removed ? 'Pasta pessoal apagada.' : 'A pasta pessoal já está ausente.');
      await openUsersManager();
      return true;
    } finally {
      button.disabled = false;
    }
  }, 'Apagar pasta');
}

function openUserProfile(user, groups) {
  const fields = [
    ['full_name', 'Nome completo', 'text', 160],
    ['email', 'E-mail', 'email', 254],
    ['mobile', 'Celular', 'tel', 40],
    ['whatsapp', 'WhatsApp', 'tel', 40],
  ];
  const inputs = fields.map(([key, label, type, max]) => `
    <label for="profile-${key}">${label}</label>
    <input type="${type}" id="profile-${key}" maxlength="${max}" value="${esc(user[key] ?? '')}">
  `).join('');
  const options = groups.map(group => `
    <label><input type="checkbox" data-profile-group value="${group.id}"
      ${user.groupIds.includes(group.id) ? 'checked' : ''}> ${esc(group.name)}</label>
  `).join('');

  openModal(`Cadastro de ${user.username}`, `
    ${inputs}
    <h4>Grupos de acesso</h4>
    ${options || '<p>Nenhum grupo cadastrado.</p>'}
  `, async () => {
    const data = { id: user.id };
    for (const [key] of fields) {
      const field = $('#profile-' + key);
      if (!field.reportValidity()) return true;
      data[key] = field.value;
    }
    data.groupIds = [...$('#modalBody').querySelectorAll('[data-profile-group]:checked')]
      .map(field => Number(field.value));
    await api('saveUserProfile', { method: 'POST', data });
    toast('Cadastro atualizado.');
    await openUsersManager();
    await refreshAll();
    return true;
  }, 'Salvar');
}

function openGroupsManager() {
  openControlPanel('groups');
}

function permissionGrid(data) {
  const rows = (type, items) => items.map(([id,label]) => {
    const decision=data.rules[type][id];
    const box=(value,title)=>'<label><input type="checkbox" data-decision="'+value+'"'+
      (decision===value?' checked':'')+' aria-label="'+esc(title+' — '+label)+'"></label>';
    return '<tr data-rule="'+type+'" data-resource="'+esc(id)+'"><th scope="row">'+esc(label)+'</th><td>'+
      box('allow','Permitir')+'</td><td>'+box('deny','Bloquear')+'</td></tr>';
  }).join('');
  const table=(title,body)=>'<section class="admin-rule-table"><h3>'+title+'</h3><div class="admin-table-wrap">'+
    '<table class="admin-table"><thead><tr><th scope="col">Recurso</th><th scope="col">Permitir</th>'+
    '<th scope="col">Bloquear</th></tr></thead><tbody>'+(body || '<tr><td colspan="3">Nenhum recurso cadastrado.</td></tr>')+
    '</tbody></table></div></section>';
  return '<p class="muted">Um bloqueio prevalece sobre qualquer permissão. Sem marcação, valem as regras herdadas ou o acesso padrão do recurso.</p>'+
    '<div class="admin-rules">'+table('Aplicativos',rows('app',Object.entries(data.apps)))+
    table('Locais',rows('location',data.locations.map(item=>[item.id,item.name+' · '+item.access])))+'</div>';
}

function bindPermissionGrid(host) {
  host.onchange=event=>{
    const box=event.target.closest('[data-decision]');
    if (!box?.checked) return;
    for (const other of box.closest('tr').querySelectorAll('[data-decision]')) {
      if (other!==box) other.checked=false;
    }
  };
  return ()=>{
    const rules={app:Object.create(null),location:Object.create(null)};
    for (const row of host.querySelectorAll('[data-rule]')) {
      const box=row.querySelector('[data-decision]:checked');
      if (box) rules[row.dataset.rule][row.dataset.resource]=box.dataset.decision;
    }
    return rules;
  };
}

async function renderAdminGroups(host, selected = null) {
  host.textContent='Carregando grupos…';
  try {
    const {groups}=await api('accessGroups');
    if (!host.isConnected) return;
    host.innerHTML='<section class="admin-card"><header class="admin-card-head"><div><h2>Grupos de acesso</h2><p>'+
      groups.length+' grupo(s)</p></div><button class="btn primary" type="button" data-new>＋ Novo grupo</button></header>'+
      '<div class="admin-filters"><label>Buscar grupo<input type="search"></label></div>'+
      '<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th scope="col">Grupo</th>'+
      '<th scope="col">Ações</th></tr></thead><tbody></tbody></table></div></section><div data-group-editor></div>';
    const tbody=host.querySelector('tbody'), search=host.querySelector('input'), editor=host.querySelector('[data-group-editor]');
    let sequence=0;
    function draw() {
      const filter=search.value.trim().toLocaleLowerCase('pt-BR');
      tbody.innerHTML=groups.filter(group=>group.name.toLocaleLowerCase('pt-BR').includes(filter)).map(group=>
        '<tr><th scope="row">'+esc(group.name)+'</th><td><button type="button" class="btn" data-edit="'+group.id+
        '">Editar grupo</button></td></tr>').join('') || '<tr><td colspan="2">Nenhum grupo encontrado.</td></tr>';
    }
    async function edit(group) {
      const ticket=++sequence;
      editor.innerHTML='<section class="admin-card admin-group-editor"><h2>'+(group?'Editar grupo':'Novo grupo')+
        '</h2><form><label>Nome<input required name="name" maxlength="100"></label><div data-rules></div>'+
        '<div class="admin-group-actions"><button class="btn primary" type="submit">Salvar</button>'+
        '<button type="button" class="btn" data-cancel>Cancelar</button></div></form></section>';
      const form=editor.querySelector('form'), name=form.elements.name, btn=form.querySelector('[type=submit]');
      const matrix=form.querySelector('[data-rules]');
      name.value=group?.name || '';
      editor.querySelector('[data-cancel]').onclick=()=>{ sequence++; editor.replaceChildren(); };
      let collect;
      if (group) {
        btn.disabled=true;
        matrix.textContent='Carregando permissões…';
        try {
          const data=await fetchJson('?action=accessRules&subject=group&id='+group.id);
          if (!host.isConnected || ticket!==sequence) return;
          matrix.innerHTML=permissionGrid(data);
          collect=bindPermissionGrid(matrix);
          btn.disabled=false;
        } catch (error) { matrix.textContent=error.message; }
      }
      form.onsubmit=async event=>{
        event.preventDefault();
        if (btn.disabled) return;
        btn.disabled=true;
        try {
          const value=name.value.trim();
          if (!group || value!==group.name) await api('saveAccessGroup',{method:'POST',data:{id:group?.id || null,name:value}});
          if (group) {
            const {blocked}=await api('accessRules',{method:'POST',data:{subject:'group',id:group.id,rules:collect()}});
            setDesktopPermissions(blocked);
            if (appAvailable('files')) await refreshAll();
          }
          toast('Grupo salvo.');
          if (host.isConnected) await renderAdminGroups(host,group?.id);
        } catch (error) { toast(error.message,true); }
        finally { btn.disabled=false; }
      };
      name.focus();
    }
    search.oninput=draw;
    host.querySelector('[data-new]').onclick=()=>edit(null);
    tbody.onclick=event=>{
      const button=event.target.closest('[data-edit]');
      if (button) edit(groups.find(group=>group.id===Number(button.dataset.edit)));
    };
    draw();
    if (selected) {
      const group=groups.find(item=>item.id===selected);
      if (group) edit(group);
    }
  } catch (error) { if (host.isConnected) host.textContent=error.message; }
}

function openQuotaEditor(user) {
  openModal(`Cota de ${user.username}`, `
    <label for="userQuota">Limite de Minha pasta (KiB)</label>
    <input type="number" id="userQuota" min="1" step="1" value="${user.quotaKB ?? ''}">
    <p class="muted small">Deixe em branco para armazenamento ilimitado.</p>
  `, async () => {
    const input = $('#userQuota');
    if (!input.reportValidity()) return true;
    const quotaKB = input.value === '' ? null : Number(input.value);
    if (quotaKB !== null && !Number.isSafeInteger(quotaKB)) {
      throw new Error('Informe um número inteiro em KiB.');
    }
    await api('setUserQuota', { method: 'POST', data: { id: user.id, quotaKB } });
    toast('Cota atualizada.');
    await openUsersManager();
    await refreshAll();
    return true;
  }, 'Salvar');
}

// ---------- sessão / boot ----------
function showLogin() {
  CalendarApp.stopReminders();
  MailAppUI.stop();
  desktopAppearance=null;
  delete document.documentElement.dataset.colorTheme;
  $('#loginView').classList.remove('hidden');
  $('#appView').classList.add('hidden');
}
function showApp() { $('#loginView').classList.add('hidden'); $('#appView').classList.remove('hidden'); }

function renderGoogleLogin(enabled, status) {
  const messages = new Map([
    ['missing_config', 'Crie config/google.local.php a partir de config/google.example.php.'],
    ['missing_curl', 'Habilite a extensão cURL no PHP do LampRabit.'],
    ['invalid_config', 'Confira o ID e o segredo do cliente OAuth em config/google.local.php.'],
    ['invalid_redirect', 'Confira o endereço de retorno (redirect_uri) em config/google.local.php.'],
  ]);
  $('#googleLogin').classList.toggle('hidden', !enabled);
  $('#googleLoginDisabled').classList.toggle('hidden', enabled);
  const hint = $('#googleLoginStatus');
  hint.classList.toggle('hidden', enabled);
  hint.textContent = enabled ? '' : messages.get(status) || 'O servidor não informou se o login com Google está disponível.';
}

let microsoftAvailability = 'unknown';

function microsoftSetupHint(status) {
  const hints = new Map([
    ['missing_config', 'Crie config/microsoft.local.php a partir de config/microsoft.example.php.'],
    ['missing_curl', 'Habilite a extensão cURL no PHP do LampRabit.'],
    ['invalid_php', 'Confira a sintaxe de config/microsoft.local.php, especialmente as aspas e a vírgula após cada campo.'],
    ['invalid_client_id', 'Em client_id, informe o ID do aplicativo (cliente) do Microsoft Entra.'],
    ['missing_secret', 'Preencha client_secret com o Valor do segredo criado no Microsoft Entra.'],
    ['invalid_redirect', 'Confira redirect_uri. Use o caminho /api/microsoft-callback.php sem parâmetros. Em HTTP, use localhost.'],
    ['invalid_authority', 'Em authority, use consumers para conta pessoal ou common se o aplicativo também aceita contas organizacionais.'],
  ]);
  return hints.get(status) || 'O servidor não informou a disponibilidade do login Microsoft.';
}

function renderMicrosoftLogin(enabled, status) {
  $('#microsoftLogin').classList.toggle('hidden', !enabled);
  $('#microsoftLoginDisabled').classList.toggle('hidden', enabled);
  const hint = $('#microsoftLoginStatus');
  hint.classList.toggle('hidden', enabled);
  hint.textContent = enabled ? '' : microsoftSetupHint(status);
}

function showLoginFactor(active, change = false) {
  const alternative = active || change;
  $('#googleLoginOptions').classList.toggle('hidden', alternative);
  $('#microsoftLoginOptions').classList.toggle('hidden', alternative);
  $('#loginPasswordFields').classList.toggle('hidden', alternative);
  $('#loginFactorFields').classList.toggle('hidden', !active);
  $('#loginChangeFields').classList.toggle('hidden', !change);
  $('#loginFactorCancel').classList.toggle('hidden', !alternative);
  $('#loginUser').disabled = alternative;
  $('#loginPass').disabled = alternative;
  $('#loginFactorCode').disabled = !active;
  $('#loginNewPassword').disabled = !change;
  $('#loginConfirmPassword').disabled = !change;
  $('#loginSubmit').textContent = change ? 'Salvar nova senha' : active ? 'Confirmar código' : 'Entrar';
  if (active) $('#loginFactorCode').focus();
  if (change) $('#loginNewPassword').focus();
}

$('#loginFactorCancel').onclick = async () => {
  try {
    await api('logout', { method:'POST' });
    showLoginFactor(false);
    $('#loginError').classList.add('hidden');
    for (const id of ['loginFactorCode','loginPass','loginNewPassword','loginConfirmPassword']) document.getElementById(id).value = '';
    $('#loginPass').focus();
  } catch (error) {
    $('#loginError').textContent = error.message;
    $('#loginError').classList.remove('hidden');
  }
};

$('#loginForm').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const err = $('#loginError');
  err.classList.add('hidden');
  const button = $('#loginSubmit');
  button.disabled = true;
  try {
    const code = $('#loginFactorCode');
    const replacement = $('#loginNewPassword');
    const confirmation = $('#loginConfirmPassword');
    let result;
    if (!replacement.disabled) {
      if (replacement.value !== confirmation.value) throw new Error('As duas senhas precisam coincidir.');
      result = await api('completePasswordChange', { method:'POST', data:{ password:replacement.value } });
    } else if (!code.disabled) {
      result = await api('loginSecondFactor', { method:'POST', data:{ code:code.value.trim() } });
    } else {
      result = await api('login', { method:'POST', data:{ username:$('#loginUser').value,password:$('#loginPass').value } });
    }
    for (const input of [code,replacement,confirmation,$('#loginPass')]) input.value = '';
    if (result.requiresSecondFactor || result.requiresPasswordChange) {
      showLoginFactor(Boolean(result.requiresSecondFactor), Boolean(result.requiresPasswordChange));
      return;
    }
    showLoginFactor(false);
    await bootApp();
  } catch (e) {
    err.textContent = e.message;
    err.classList.remove('hidden');
  } finally {
    button.disabled = false;
  }
});

function showFactorEnrollment(enrollment) {
  const qr = qrcode(0, 'M');
  qr.addData(enrollment.uri);
  qr.make();
  openModal('Vincular autenticador', `
    <p>Leia o QR Code com seu aplicativo autenticador ou use a chave manual.</p>
    <img src="${qr.createDataURL(5, 20)}" alt="QR Code para cadastrar o autenticador">
    <label for="totpManualKey">Chave manual</label>
    <input type="text" id="totpManualKey" value="${esc(enrollment.secret)}" readonly>
    <label for="setupTotpCode">Código de seis dígitos</label>
    <input type="text" id="setupTotpCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6">
  `, async () => {
    const result = await api('confirmTwoFactor', { method: 'POST', data: { code: $('#setupTotpCode').value.trim() } });
    openModal('Guarde seus códigos de recuperação', `
      <p>Cada código pode substituir o autenticador uma única vez. Copie e guarde os códigos agora.</p>
      <textarea readonly aria-label="Códigos de recuperação">${esc(result.recoveryCodes.join('\n'))}</textarea>
    `, () => false, 'Fechar');
    return true;
  }, 'Ativar');
}

async function openRemoteServerManager(ftp = false) {
  const label = ftp ? 'FTP/SFTP' : 'WebDAV';
  const endpoints = ftp
    ? { list: 'remoteFtpMounts', add: 'addRemoteFtp', remove: 'removeRemoteFtp' }
    : { list: 'remoteDavMounts', add: 'addRemoteDav', remove: 'removeRemoteDav' };

  try {
    const { servers, mounts } = await api(endpoints.list);
    const rows = mounts.map((mount, index) => `
      <li>${esc(mount.name)} · ${esc(mount.access)}${mount.supported === false ? ' · indisponível' : ''} <button type="button" class="btn link danger"
        data-remove-dav="${index}">Remover conexão</button></li>`).join('');
    const options = servers.map(server => `<option value="${esc(server.id)}">${esc(server.name)} · ${esc(ftp ? server.protocol.toUpperCase() : server.access)}</option>`).join('');
    const form = options ? `
      <label for="remoteDavServer">Servidor</label>
      <select id="remoteDavServer">${options}</select>
      <label for="remoteDavName">Nome na raiz virtual</label>
      <input type="text" id="remoteDavName" maxlength="100" required>
      <label for="remoteDavUser">Usuário do servidor</label>
      <input type="text" id="remoteDavUser" autocomplete="off">
      <label for="remoteDavPassword">Senha do servidor</label>
      <input type="password" id="remoteDavPassword" autocomplete="new-password">
    ` : `<p>Nenhum servidor ${label} foi autorizado pelo administrador.</p>`;
    openModal(`Conexões ${label}`, `${rows ? `<ul>${rows}</ul>` : ''}${form}`, async () => {
      if (!options) return false;
      const name = $('#remoteDavName');
      if (!name.reportValidity()) return true;
      const button = $('#modalOk');
      button.disabled = true;
      try {
        await api(endpoints.add, { method: 'POST', data: {
          server: $('#remoteDavServer').value, name: name.value.trim(),
          username: $('#remoteDavUser').value, password: $('#remoteDavPassword').value,
        } });
        toast('Conexão adicionada à raiz virtual.');
        await refreshAll();
        if (name.isConnected) await openRemoteServerManager(ftp);
      } finally {
        button.disabled = false;
      }
      return true;
    }, options ? 'Adicionar conexão' : 'Fechar');
    for (const button of $('#modalBody').querySelectorAll('[data-remove-dav]')) {
      const mount = mounts[Number(button.dataset.removeDav)];
      button.onclick = async () => {
        if (!confirm(`Remover a conexão "${mount.name}" da raiz virtual?`)) return;
        try {
          await api(endpoints.remove, { method: 'POST', data: { id: mount.id } });
          if (state.path.split('/')[1] === mount.id) state.path = '/';
          await refreshAll();
          if (button.isConnected) await openRemoteServerManager(ftp);
        } catch (error) {
          toast(error.message, true);
        }
      };
    }
  } catch (error) {
    toast(error.message, true);
  }
}

$('#btnRemoteDav').onclick = () => openRemoteServerManager();
$('#btnRemoteFtp').onclick = () => openRemoteServerManager(true);

async function openWebDavSettings() {
  try {
    const { tokens } = await api('listDavTokens');
    const url = new URL('webdav.php/', location.href).href;
    const rows = tokens.map(token => `<li>${esc(token.label)}
      <button type="button" class="btn link danger" data-dav-token="${Number(token.id)}">Revogar</button></li>`).join('');
    openModal('Acesso WebDAV', `
      <label for="davUrl">Endereço WebDAV · Minha pasta, somente leitura</label>
      <input type="text" id="davUrl" readonly value="${esc(url)}">
      <p><a href="webdav-check.html" target="_blank" rel="noopener">Testar autenticação WebDAV</a></p>
      ${rows ? `<ul>${rows}</ul>` : '<p>Nenhuma senha de aplicativo criada.</p>'}
      <label for="davLabel">Nome do aplicativo ou dispositivo</label>
      <input type="text" id="davLabel" maxlength="100" required>
      <label for="davPassword">Senha atual do PHPDesktopAiR</label>
      <input type="password" id="davPassword" autocomplete="current-password" required>
    `, async () => {
      if (!$('#davLabel').reportValidity() || !$('#davPassword').reportValidity()) return true;
      const submit = $('#modalOk');
      submit.disabled = true;
      try {
        const { secret, username } = await api('createDavToken', {
          method: 'POST', data: { label: $('#davLabel').value.trim(), password: $('#davPassword').value },
        });
        openModal('Senha de aplicativo WebDAV', `
          <p>Use o usuário <strong>${esc(username)}</strong> no cliente WebDAV. Copie a senha agora.</p>
          <label for="davSecret">Senha de aplicativo</label>
          <input type="text" id="davSecret" readonly value="${esc(secret)}">
        `, () => false, 'Fechar');
        $('#davSecret').select();
        return true;
      } finally {
        submit.disabled = false;
      }
    }, 'Gerar senha');
    for (const button of $('#modalBody').querySelectorAll('[data-dav-token]')) {
      button.onclick = async () => {
        try {
          await api('revokeDavToken', { method: 'POST', data: { id: Number(button.dataset.davToken) } });
          toast('Senha de aplicativo revogada.');
          if (button.isConnected) await openWebDavSettings();
        } catch (error) {
          toast(error.message, true);
        }
      };
    }
  } catch (error) {
    toast(error.message, true);
  }
}

const toolbarMenus = [...document.querySelectorAll('.toolbar-menu')];
for (const menu of toolbarMenus) {
  menu.addEventListener('toggle', () => {
    if (!menu.open) return;
    for (const other of toolbarMenus) {
      if (other !== menu) other.open = false;
    }
    const panel = menu.querySelector('.toolbar-menu-items');
    panel.style.translate = '';
    const { left, right } = panel.getBoundingClientRect();
    const offset = left < 8 ? 8 - left : Math.min(0, document.documentElement.clientWidth - right - 8);
    panel.style.translate = `${offset}px`;
  });
  menu.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || !menu.open) return;
    event.preventDefault();
    menu.open = false;
    menu.querySelector('summary').focus();
  });
  menu.addEventListener('click', event => {
    if (!event.target.closest('.toolbar-menu-items button')) return;
    menu.open = false;
    if ($('#modal').classList.contains('hidden')) menu.querySelector('summary').focus();
  });
}
document.addEventListener('pointerdown', event => {
  for (const menu of toolbarMenus) {
    if (!menu.contains(event.target)) menu.open = false;
  }
});
window.addEventListener('resize', () => {
  for (const menu of toolbarMenus) menu.open = false;
});

let account = { username: '', profile: {}, avatar: null, google: null };

function accountInitials(name, username) {
  const parts = (name?.trim() || username || '').split(/\s+/u).filter(Boolean);
  const first = part => [...part][0] || '';
  if (!parts.length) return '?';
  return (first(parts[0]) + (parts.length > 1 ? first(parts.at(-1)) : '')).toLocaleUpperCase('pt-BR');
}

function renderAvatar(target, image) {
  const initials = accountInitials(account.profile.full_name, account.username);
  target.textContent = initials;
  if (!image) return;
  const img = document.createElement('img');
  img.alt = '';
  img.referrerPolicy = 'no-referrer';
  img.onerror = () => { target.textContent = initials; };
  img.src = image;
  target.replaceChildren(img);
}

function renderAccount() {
  $('#whoami').textContent = account.profile.full_name || account.username || 'Minha conta';
  renderAvatar($('#accountAvatar'), account.google?.usePicture ? account.google.picture || account.avatar : account.avatar);
}

$('#btnProfile').onclick = async () => {
  try {
    const { profile } = await api('ownProfile');
    const fields = [
      ['full_name', 'Nome completo', 'text', 160, 'name'],
      ['email', 'E-mail', 'email', 254, 'email'],
      ['mobile', 'Celular', 'tel', 40, 'tel'],
      ['whatsapp', 'WhatsApp', 'tel', 40, 'off'],
    ];
    openModal('Meu perfil', fields.map(([key, label, type, limit, autocomplete]) => `
      <label for="own_${key}">${label}</label>
      <input id="own_${key}" type="${type}" maxlength="${limit}" autocomplete="${autocomplete}" value="${esc(profile[key])}">
    `).join(''), async () => {
      const inputs = fields.map(([key]) => [key, $(`#own_${key}`)]);
      if (!inputs.every(([, input]) => input.reportValidity())) return true;
      const data = Object.fromEntries(inputs.map(([key, input]) => [key, input.value.trim()]));
      await api('saveOwnProfile', { method: 'POST', data });
      account.profile = data;
      renderAccount();
      toast('Perfil atualizado.');
      return false;
    }, 'Salvar');
  } catch (error) {
    toast(error.message, true);
  }
};

function readAvatar(file) {
  if (file.size > 256 * 1024 || !['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
    return Promise.reject(new Error('Escolha uma imagem PNG, JPEG ou WebP de até 256 KiB.'));
  }
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = () => reject(new Error('Não foi possível ler a imagem.'));
    reader.readAsDataURL(file);
  });
}

$('#btnMicrosoftAccount').onclick = async () => {
  if (microsoftAvailability !== 'ready') {
    openModal('Conta Microsoft', `<p>${esc(microsoftSetupHint(microsoftAvailability))}</p>`, () => false, 'Fechar');
    return;
  }
  try {
    const { linked } = await api('microsoftAccount');
    openModal('Conta Microsoft', `
      <p>${linked ? 'Esta conta está vinculada à Microsoft.' : 'Vincule sua conta Outlook.com ou Hotmail para entrar com Microsoft.'}</p>
      <label for="microsoftPassword">Senha atual do PHPDesktopAiR</label>
      <input id="microsoftPassword" type="password" autocomplete="current-password" required>
    `, async () => {
      const input = $('#microsoftPassword');
      if (!input.reportValidity()) return true;
      const { url } = await api('microsoftAccount', {
        method: 'POST', data: { operation: linked ? 'unlink' : 'link', password: input.value },
      });
      if (!linked) {
        location.assign(url);
        return true;
      }
      await refreshOneDriveLocations();
      toast('Conta Microsoft desvinculada.');
      return false;
    }, linked ? 'Desvincular' : 'Vincular');
  } catch (error) {
    toast(error.message, true);
  }
};

async function refreshOneDriveLocations() {
  for (const path of remoteFolderNames.keys()) {
    if (path.startsWith('/~onedrive/')) remoteFolderNames.delete(path);
  }
  if (state.path === '/~onedrive' || state.path.startsWith('/~onedrive/')) state.path = '/';
  await refreshAll();
}

$('#btnOneDrive').onclick = async () => {
  try {
    const { linked, connected, access } = await api('oneDriveAccess');
    if (!linked) {
      openModal('OneDrive', '<p>Vincule sua conta em <strong>Conta Microsoft</strong> para autorizar o OneDrive.</p>',
        () => false, 'Fechar');
      return;
    }
    openModal('OneDrive', `
      <p>${connected ? `OneDrive conectado (${esc(access)}).` : 'Autorize o OneDrive da conta Microsoft vinculada.'}</p>
      <label for="oneDriveMode">Permissão do OneDrive</label>
      <select id="oneDriveMode">
        <option value="RO">Somente leitura (RO)</option>
        <option value="RW" ${access === 'RW' ? 'selected' : ''}>Leitura e gravação (RW)</option>
      </select>
      ${connected ? '<button type="button" class="btn" id="disconnectOneDrive">Desconectar</button>' : ''}
    `, async () => {
      const { url } = await api('oneDriveAccess', {
        method: 'POST', data: { operation: 'connect', access: $('#oneDriveMode').value },
      });
      location.assign(url);
      return true;
    }, connected ? 'Autorizar novamente' : 'Autorizar');
    if (connected) {
      $('#disconnectOneDrive').onclick = async () => {
        try {
          await api('oneDriveAccess', { method: 'POST', data: { operation: 'disconnect' } });
          closeModal();
          await refreshOneDriveLocations();
          toast('Conexão OneDrive removida.');
        } catch (error) {
          toast(error.message, true);
        }
      };
    }
  } catch (error) {
    toast(error.message, true);
  }
};

$('#btnGoogleDrive').onclick = async () => {
  try {
    const { linked, connected, access } = await api('googleDriveAccess');
    if (!linked) {
      openModal('Google Drive', '<p>Vincule sua conta em <strong>Conta Google</strong> para autorizar o Drive.</p>',
        () => false, 'Fechar');
      return;
    }
    openModal('Google Drive', `
      <p>${connected ? `Pasta Google conectada (${esc(access)}).` : 'Autorize a conexão com sua pasta Google.'}</p>
      <label for="driveAccess">Permissão da pasta Google</label>
      <select id="driveAccess">
        <option value="RO">Somente leitura (RO)</option>
        <option value="RW" ${access === 'RW' ? 'selected' : ''}>Leitura e gravação (RW)</option>
      </select>
      <p class="small muted">A gravação pede acesso amplo ao Drive e usa as permissões da conta vinculada.</p>
      ${connected ? '<button type="button" class="btn" id="disconnectDrive">Desconectar</button>' : ''}
    `, async () => {
      const { url } = await api('googleDriveAccess', {
        method: 'POST', data: { operation: 'connect', access: $('#driveAccess').value },
      });
      location.assign(url);
      return true;
    }, connected ? 'Autorizar novamente' : 'Autorizar');
    if (connected) {
      $('#disconnectDrive').onclick = async () => {
        try {
          await api('googleDriveAccess', { method: 'POST', data: { operation: 'disconnect' } });
          remoteFolderNames.clear();
          if (state.path === '/~google-drive' || state.path.startsWith('/~google-drive/')) state.path = '/';
          closeModal();
          await refreshAll();
          toast('Conexão Google Drive removida.');
        } catch (error) {
          toast(error.message, true);
        }
      };
    }
  } catch (error) {
    toast(error.message, true);
  }
};

$('#btnGoogleAccount').onclick = async () => {
  try {
    const { linked } = await api('googleAccount');
    openModal('Conta Google', `
      <p>${linked ? 'Esta conta está vinculada ao Google.' : 'Vincule sua conta para entrar com Google e usar a foto do perfil.'}</p>
      <label for="googlePassword">Senha atual do PHPDesktopAiR</label>
      <input id="googlePassword" type="password" autocomplete="current-password" required>
    `, async () => {
      const input = $('#googlePassword');
      if (!input.reportValidity()) return true;
      if (linked) {
        await api('googleAccount', { method: 'POST', data: { password: input.value } });
        account.google = null;
        renderAccount();
        toast('Conta Google desvinculada.');
        return false;
      }
      const { url } = await api('googleStart', { method: 'POST', data: { password: input.value } });
      location.assign(url);
      return true;
    }, linked ? 'Desvincular' : 'Vincular');
  } catch (error) {
    toast(error.message, true);
  }
};

$('#btnAvatar').onclick = () => {
  openModal('Meu avatar', `
    <span id="avatarPreview" class="account-avatar avatar-preview" aria-hidden="true"></span>
    <label for="avatarFile">Imagem PNG, JPEG ou WebP, até 256 KiB e 1024 × 1024 pixels</label>
    <input id="avatarFile" type="file" accept="image/png,image/jpeg,image/webp">
    <label><input id="avatarInitials" type="checkbox" ${account.avatar || account.google?.usePicture ? '' : 'checked'}> Usar minhas iniciais</label>
    ${account.google?.picture ? `<label><input id="avatarGoogle" type="checkbox" ${account.google.usePicture ? 'checked' : ''}> Usar a foto do Google</label>` : ''}
  `, async () => {
    if ($('#avatarGoogle')?.checked) {
      await api('saveOwnAvatar', { method: 'POST', data: { avatar: null, source: 'google' } });
      account.google.usePicture = true;
      renderAccount();
      toast('Avatar atualizado.');
      return false;
    }
    const file = $('#avatarFile').files[0];
    const avatar = $('#avatarInitials').checked ? null : (file ? await readAvatar(file) : account.avatar);
    if (!avatar && !$('#avatarInitials').checked) throw new Error('Escolha uma imagem ou use suas iniciais.');
    const saved = await api('saveOwnAvatar', { method: 'POST', data: { avatar } });
    account.avatar = saved.avatar;
    if (account.google) account.google.usePicture = false;
    renderAccount();
    toast('Avatar atualizado.');
    return false;
  }, 'Salvar');
  const googleChoice = $('#avatarGoogle');
  renderAvatar($('#avatarPreview'), googleChoice?.checked ? account.google.picture : account.avatar);
  if (googleChoice) {
    googleChoice.onchange = () => {
      if (googleChoice.checked) {
        $('#avatarInitials').checked = false;
        $('#avatarFile').value = '';
      }
      renderAvatar($('#avatarPreview'), googleChoice.checked ? account.google.picture : account.avatar);
    };
  }
  $('#avatarInitials').onchange = () => {
    if ($('#avatarInitials').checked) {
      if (googleChoice) googleChoice.checked = false;
      $('#avatarFile').value = '';
      renderAvatar($('#avatarPreview'), null);
    } else {
      renderAvatar($('#avatarPreview'), account.avatar);
    }
  };
  $('#avatarFile').onchange = async event => {
    const file = event.target.files[0];
    if (!file) return;
    try {
      const image = await readAvatar(file);
      if (event.target.files[0] !== file || !event.target.isConnected) return;
      $('#avatarInitials').checked = false;
      if (googleChoice) googleChoice.checked = false;
      renderAvatar($('#avatarPreview'), image);
    } catch (error) {
      event.target.value = '';
      toast(error.message, true);
    }
  };
};

async function openConfigEditor(action, title, help, example) {
  try {
    const { config } = await api(action);
    openModal(title, `
      <p>${esc(help)}</p>
      <label for="settingsJson">Configuração JSON</label>
      <textarea class="settings-editor" id="settingsJson" rows="11" spellcheck="false">${esc(JSON.stringify(config, null, 2))}</textarea>
      <details><summary>Ver exemplo</summary><pre>${esc(JSON.stringify(example, null, 2))}</pre></details>
    `, async () => {
      let parsed;
      try { parsed = JSON.parse($('#settingsJson').value); }
      catch { throw new Error('Corrija a sintaxe do JSON antes de salvar.'); }
      if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
        throw new Error('Informe um objeto JSON entre chaves.');
      }
      await api(action, { method: 'POST', data: { config: parsed } });
      toast('Configuração salva.');
      return false;
    }, 'Salvar');
  } catch (error) {
    toast(error.message, true);
  }
}

$('#btnAdSettings').onclick = () => openConfigEditor('adminAdSettings', 'Configurar anúncios',
  'Informe os arquivos já disponíveis em public/anuncios. Para desativar um anúncio, remova a entrada correspondente.',
  {
    banner: { file: 'patrocinio.webp', link: 'https://exemplo.com/' },
    beforeVideo: { file: 'abertura.mp4' },
    duringVideo: { file: 'intervalo.mp4', atSeconds: 30 },
  });
$('#btnDavSettings').onclick = () => openConfigEditor('adminWebDavSettings', 'Servidores WebDAV permitidos',
  'Use "access": "RW" para permitir gravação. Sem esse campo, o acesso é RO. Preserve o identificador e o endereço para manter as conexões existentes.',
  { koofr: { name: 'Koofr', url: 'https://app.koofr.net/dav/Koofr/', access: 'RW' } });
$('#btnFtpSettings').onclick = () => openConfigEditor('adminFtpSettings', 'Servidores FTP/SFTP permitidos',
  'Informe a pasta remota na URL. Para FTP com TLS explícito, use tls: true. Para SFTP, informe a impressão SHA256 da chave do servidor obtida por um canal confiável.',
  {
    ftps: { name: 'FTP seguro', url: 'ftp://ftp.exemplo.com/arquivos/', tls: true },
    sftp: { name: 'SFTP', url: 'sftp://sftp.exemplo.com:22/arquivos/', hostKeySha256: 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' },
  });
$('#btnOwnDav').onclick = openWebDavSettings;

$('#btnSecurity').onclick = async () => {
  try {
    const { enabled } = await api('twoFactorStatus');
    openModal('Autenticação em dois fatores', `
      <p>Autenticador ${enabled ? 'ativo' : 'desativado'}.</p>
      <label for="totpPassword">Senha atual</label>
      <input type="password" id="totpPassword" autocomplete="current-password">
      ${enabled ? `<label for="disableTotpCode">Código do autenticador ou de recuperação</label>
        <input type="text" id="disableTotpCode" autocomplete="one-time-code" maxlength="24">` : ''}
    `, async () => {
      const password = $('#totpPassword').value;
      if (enabled) {
        await api('disableTwoFactor', { method: 'POST', data: { password, code: $('#disableTotpCode').value.trim() } });
        toast('Autenticador desativado.');
        return false;
      }
      const enrollment = await api('beginTwoFactor', { method: 'POST', data: { password } });
      showFactorEnrollment(enrollment);
      return true;
    }, enabled ? 'Desativar' : 'Configurar');
  } catch (e) {
    toast(e.message, true);
  }
};

$('#btnLogout').onclick = async () => { if (!confirmFileWindowLogout()) return; try { await api('logout', { method: 'POST' }); } catch {} location.reload(); };
function newFolderAt(path) {
  if (path === '/') { toast('Escolha um local primeiro.', true); return; }
  const remote = state.locations.some(loc => loc.type !== 'local' && path.split('/')[1] === loc.id);
  openModal('Nova pasta', `<label for="nfName">Nome</label><input type="text" id="nfName">${remote ? '' : folderIconPicker()}`, async () => {
    const name = $('#nfName').value.trim();
    if (!name) return true;
    if (remote && /[/\\]/.test(name)) throw new Error('Informe apenas o nome da pasta.');
    await api('mkdir', {
      method: 'POST',
      data: { path: joinV(path, name), icon: $('#folderIconChoice')?.value || null },
    });
    toast('Pasta criada.');
    if (state.path === path) await navigate(path);
    else await renderTree();
    return false;
  }, 'Criar');
}
$('#btnNewFolder').onclick = () => newFolderAt(state.path);
let uploadDestination = null;
function chooseUploadFolder(path) {
  uploadDestination = path;
  $('#fileInput').click();
}
$('#btnUpload').onclick = () => chooseUploadFolder(state.path);
$('#fileInput').onchange = event => {
  doUpload([...event.target.files], uploadDestination || state.path);
  uploadDestination = null;
  event.target.value = '';
};

$('#btnLocations').onclick = openLocationsManager;
$('#btnUsers').onclick = openUsersManager;
$('#btnGroups').onclick = openGroupsManager;
$('#modalCancel').onclick = closeModal;

const fileManagerPanel = $('#fileManagerWindow');
const desktopLaunchFiles = $('[data-open-files]');
const fileManagerKey = 'app:files';

desktopLaunchFiles.onclick = () => {
  if (!appAvailable('files')) return;
  try {
    const existing = fileWindows.get(fileManagerKey);
    if (existing) {
      showFileWindow(existing);
      return;
    }
    const windowState = registerFileWindow(fileManagerKey, { name: 'Gerenciador de Arquivos' }, fileManagerPanel);
    windowState.parking = $('#fileManagerParking');
    windowState.onHide = closeItemContextMenu;
    windowState.remoteHome = true;
    windowState.onShow = focusExplorerListing;
    refreshAll().then(() => { if (activeFileWindow === windowState) focusExplorerListing(); });
  } catch (error) {
    toast(error.message, true);
  }
};

$('[data-open-notepad]').onclick = () => {
  openCodeEditor(null,true).catch(error => toast(error.message,true));
};

fileManagerPanel.addEventListener('keydown',event => {
  if (event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
  if (!$('#modal').classList.contains('hidden') || $('#officeDestinationDialog').open) return;
  const {target,key} = event;
  const editing = target.matches('input:not([type=checkbox]),select,textarea,[contenteditable]');
  if (isPlayerBackKey(key) && !(editing && key === 'Backspace')) {
    event.preventDefault();
    if (event.repeat) return;
    if (state.path === '/') fileManagerPanel.querySelector('[data-window-minimize]').click();
    else navigate(state.path.split('/').slice(0,-1).join('/') || '/',true);
    return;
  }
  if (editing) return;
  const name = target.closest('.item-name');
  if (name && (key === ' ' || key === 'SelectItem')) {
    event.preventDefault();
    if (!event.repeat) name.closest('tr').querySelector('input[type=checkbox]').click();
    return;
  }
  if ((name && ['Info','MediaInfo'].includes(key)) || (target === folderSurface && /^Arrow/.test(key))) {
    event.preventDefault();
    if (name) name.dispatchEvent(new KeyboardEvent('keydown',{key:'ContextMenu',bubbles:true,cancelable:true}));
    else focusExplorerListing();
    return;
  }
  navigatePlayerControls(fileManagerPanel,event);
});

const desktopHomeButton = $('#desktopHomeButton');
let desktopClickTimer;
let desktopClickWindow;

function showDesktopHome() {
  if (!$('#modal').classList.contains('hidden')) return;
  if (activeFileWindow) hideFileWindow(activeFileWindow);
  focusDesktopLauncher();
}

desktopHomeButton.addEventListener('click', event => {
  clearTimeout(desktopClickTimer);
  if (event.detail === 0 || !document.fullscreenEnabled) {
    showDesktopHome();
    return;
  }
  if (event.detail !== 1) return;
  desktopClickWindow = activeFileWindow;
  desktopClickTimer = setTimeout(showDesktopHome, 330);
});
desktopHomeButton.addEventListener('dblclick', () => {
  clearTimeout(desktopClickTimer);
  if (!activeFileWindow && desktopClickWindow && fileWindows.get(desktopClickWindow.key) === desktopClickWindow) {
    showFileWindow(desktopClickWindow);
  }
  desktopClickWindow = null;
  toggleDesktopFullscreen();
});
desktopHomeButton.addEventListener('keydown', event => {
  if (event.key !== 'Enter' || !event.altKey) return;
  event.preventDefault();
  clearTimeout(desktopClickTimer);
  toggleDesktopFullscreen();
});

const desktopClock = $('#desktopClock');
const desktopHour = new Intl.DateTimeFormat('pt-BR', {hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
const desktopDate = new Intl.DateTimeFormat('pt-BR', {dateStyle:'long'});
function updateDesktopClock() {
  const now = new Date();
  const time = desktopHour.format(now);
  if (desktopClock.dateTime === time) return;
  desktopClock.textContent = time;
  desktopClock.dateTime = time;
  desktopClock.title = desktopDate.format(now);
}
updateDesktopClock();
setInterval(updateDesktopClock, 1000);
document.addEventListener('visibilitychange', () => {
  if (!document.hidden) updateDesktopClock();
});

$('#btnDesktopAppearance').onclick = openDesktopAppearance;

function openControlPanel(page = 'overview') {
  const key = 'app:settings';
  try {
    const existing = fileWindows.get(key);
    if (existing) {
      if (showFileWindow(existing)) existing.navigateAdmin(page);
      return;
    }
    const panel = document.createElement('section');
    panel.className = 'office-document admin-window';
    panel.hidden = true;
    panel.setAttribute('role','dialog');
    panel.setAttribute('aria-label','Painel de Controle');
    panel.innerHTML = '<header class="office-titlebar"><strong>Painel de Controle</strong><span class="office-filename"></span>' +
      '<button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>' +
      '<button type="button" class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>' +
      '<button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar">×</button></header>' +
      '<div class="admin-shell"><aside class="admin-nav"><header><strong>PHPDesktopAiR</strong><span>Configurações</span></header>' +
      '<nav aria-label="Seções do Painel de Controle"></nav></aside><main class="admin-main" tabindex="-1"></main></div>';
    const pages = {
      overview:{title:'Visão geral',icon:'▦'},
      appearance:{title:'Aparência',icon:'◐',buttons:['btnDesktopAppearance']},
      appearanceThemes:{title:'Temas de cores',icon:'◈',parent:'appearance'},
      account:{title:'Conta e segurança',icon:'⚿',buttons:['btnProfile','btnAvatar','btnSecurity','btnGoogleAccount','btnMicrosoftAccount']},
      storage:{title:'Armazenamento e conexões',icon:'▤',buttons:['btnGoogleDrive','btnOneDrive','btnRemoteDav','btnRemoteFtp','btnOwnDav']}
    };
    if (state.isAdmin) {
      pages.wallpapers = {title:'Fundos rotativos',icon:'▧',parent:'appearance'};
      pages.users = {title:'Usuários',icon:'♙'};
      pages.locations = {title:'Locais',icon:'▤'};
      pages.groups = {title:'Grupos',icon:'♟'};
      pages.administration = {title:'Administração',icon:'⚙',buttons:['btnAdSettings','btnDavSettings','btnFtpSettings']};
      pages.monitorSettings = {title:'Monitoramento de discos',icon:'▥',parent:'administration'};
      pages.appSettings = {title:'Configuração de aplicativos',icon:'▦'};
      pages.webAppsSettings = {title:'Aplicativos WEB',icon:'◎',parent:'appSettings'};
      pages.videoTvGuideSettings = {title:'Guia de TV (EPG)',icon:'▤',parent:'appSettings'};
      pages.videoVodSettings = {title:'Lista VOD e TV',icon:'▶',parent:'appSettings'};
      pages.videoSettings = {title:'Opções da Central de Vídeos',icon:'▶',parent:'appSettings'};
      pages.gamesSettings = {title:'Opções de Jogos e Emuladores',icon:'🎮',parent:'appSettings'};
      pages.musicSettings = {title:'Opções de Música',icon:'♫',parent:'appSettings'};
      pages.karaokeSettings = {title:'Opções do Karaokê',icon:'♫',parent:'appSettings'};
      pages.karaokeFolders = {title:'Gerenciamento de pastas',icon:'▤',parent:'karaokeSettings'};
      pages.karaokePlayer = {title:'Opções do player',icon:'▶',parent:'karaokeSettings'};
      pages.karaokeMusic = {title:'Gerenciamento de músicas',icon:'♫',parent:'karaokeSettings'};
    }
    for (const [id,item] of Object.entries(pages)) {
      for (const buttonId of item.buttons || []) {
        const source=document.getElementById(buttonId);
        pages['option:'+buttonId]={title:source.textContent.trim(),icon:item.icon,parent:id,source};
      }
    }
    const nav = panel.querySelector('nav');
    const main = panel.querySelector('main');
    function shortcut(title, icon, action) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'admin-shortcut';
      const symbol = document.createElement('span');
      symbol.className = 'admin-shortcut-icon';
      symbol.setAttribute('aria-hidden','true');
      symbol.textContent = icon;
      const text = document.createElement('strong');
      text.textContent = title;
      button.append(symbol,text);
      button.onclick = action;
      return button;
    }
    function navigateAdmin(id) {
      if (!Object.hasOwn(pages,id)) id = 'overview';
      const pageInfo = pages[id];
      if (panel.contains($('#modal'))) closeModal();
      let root=id;
      while (pages[root].parent) root=pages[root].parent;
      for (const button of nav.querySelectorAll('button')) {
        if (button.dataset.adminPage === root) button.setAttribute('aria-current','page');
        else button.removeAttribute('aria-current');
      }
      const title = document.createElement('h1');
      title.textContent = pageInfo.title;
      const body = document.createElement('div');
      main.replaceChildren(title,body);
      main.scrollTop = 0;
      if (pageInfo.parent) {
        const back=document.createElement('button');
        back.type='button';
        back.className='btn admin-back';
        back.textContent='← Voltar';
        back.onclick=()=>navigateAdmin(pageInfo.parent);
        main.insertBefore(back,title);
        back.focus({preventScroll:true});
      }
      if (pageInfo.source) {
        body.dataset.adminEditor='';
        if (!pageInfo.source.disabled && !pageInfo.source.classList.contains('hidden')) pageInfo.source.click();
        return;
      }
      if (id === 'appSettings' || id === 'karaokeSettings') {
        body.className='admin-shortcuts';
        for (const [target,item] of Object.entries(pages)) {
          if (item.parent===id) body.append(shortcut(item.title,item.icon,()=>navigateAdmin(target)));
        }
        return;
      }
      if (id === 'videoTvGuideSettings') {
        renderVideoTvGuideSettings(body);
        return;
      }
      if (id === 'videoVodSettings') {
        renderVideoVodSettings(body);
        return;
      }
      if (id === 'videoSettings') {
        renderVideoSettings(body);
        return;
      }
      if (id === 'gamesSettings') {
        renderGamesSettings(body);
        return;
      }
      if (id === 'musicSettings') {
        renderMusicSettings(body);
        return;
      }
      if (id === 'karaokeFolders' || id === 'karaokePlayer') {
        renderKaraokeSettings(body,id==='karaokeFolders'?'folders':'player');
        return;
      }
      if (id === 'wallpapers') {
        renderWallpaperSettings(body);
        return;
      }
      if (id === 'webAppsSettings') {
        renderWebAppCatalog(body);
        return;
      }
      if (id === 'monitorSettings') {
        renderSystemMonitorSettings(body);
        return;
      }
      if (id === 'appearanceThemes') {
        renderInterfaceThemes(body);
        return;
      }
      if (id === 'karaokeMusic') {
        renderKaraokeMusicAdmin(body);
        return;
      }
      if (id === 'groups') {
        renderAdminGroups(body);
        return;
      }
      if (id === 'users') {
        renderAdminUsers(body);
        return;
      }
      if (id === 'locations') {
        renderAdminLocations(body);
        return;
      }
      body.className = 'admin-shortcuts';
      if (id === 'overview') {
        for (const [target,item] of Object.entries(pages)) {
          if (target !== 'overview' && !item.parent) body.append(shortcut(item.title,item.icon,() => navigateAdmin(target)));
        }
      } else {
        if (id === 'administration') body.append(shortcut(pages.monitorSettings.title,pages.monitorSettings.icon,()=>navigateAdmin('monitorSettings')));
        if (id==='appearance') {
          for (const child of ['appearanceThemes','wallpapers']) {
            if (pages[child]) body.append(shortcut(pages[child].title,pages[child].icon,()=>navigateAdmin(child)));
          }
        }
        for (const buttonId of pageInfo.buttons) {
          const source = document.getElementById(buttonId);
          if (source.classList.contains('hidden') || source.disabled) continue;
          const card = shortcut(source.textContent.trim(),pageInfo.icon,() => navigateAdmin('option:'+buttonId));
          const image = source.querySelector('img');
          if (image) card.firstElementChild.replaceChildren(image.cloneNode(true));
          body.append(card);
        }
      }
    }
    for (const [id,item] of Object.entries(pages)) {
      if (item.parent) continue;
      const button = shortcut(item.title,item.icon,() => navigateAdmin(id));
      button.dataset.adminPage = id;
      nav.append(button);
    }
    const windowState = registerFileWindow(key, { name:'Painel de Controle' }, panel);
    windowState.navigateAdmin = navigateAdmin;
    windowState.onHide=()=>{ if (panel.contains($('#modal'))) closeModal(); };
    navigateAdmin(page);
  } catch (error) {
    toast(error.message,true);
  }
}

$('[data-open-settings]').onclick = () => openControlPanel();
// drag & drop
document.addEventListener('dragover', e => e.preventDefault());
document.addEventListener('drop', e => {
  e.preventDefault();
  if (e.dataTransfer?.files?.length && activeFileWindow?.key === fileManagerKey && fileManagerPanel.contains(e.target)) {
    doUpload([...e.dataTransfer.files]);
  }
});

async function bootApp() {
  $('#whoami').textContent = '';
  try {
    const me = await api('me');
    state.isAdmin = me.isAdmin;
    account.username = me.user || '';
    setDesktopPermissions(me.blockedApps);
    showApp();
    focusDesktopLauncher();
    refreshWebAppDesktop();
    api('desktopAppearance').then(({settings}) => applyDesktopAppearance(settings)).catch(() => {});
    renderAccount();
    $('#adminMenu').classList.toggle('hidden', !me.isAdmin);
    $('#btnGoogleAccount').classList.toggle('hidden', !me.googleEnabled);
    $('#btnGoogleDrive').classList.toggle('hidden', !me.googleEnabled);
    microsoftAvailability = me.microsoftEnabled ? 'ready' : me.microsoftStatus;
    $('#btnMicrosoftAccount').classList.remove('hidden');
    $('#btnOneDrive').classList.toggle('hidden', !me.microsoftEnabled);
    try {
      const { profile, avatar, google } = await api('ownProfile');
      account.profile = profile;
      account.avatar = avatar;
      account.google = google;
      renderAccount();
    } catch (error) {
      toast(error.message, true);
    }
  } catch (e) { showLogin(); return; }
  if (appAvailable('files')) await refreshAll();
}

refreshDesktopWallpapers();

// boot: se já logado entra direto, senão mostra login
(async () => {
  try {
    const me = await api('me');
    renderGoogleLogin(me.googleEnabled === true, me.googleStatus);
    renderMicrosoftLogin(me.microsoftEnabled === true, me.microsoftStatus);
    const notice = me.mailNotice || me.microsoftNotice || me.googleNotice;
    if (me.user) {
      state.isAdmin = me.isAdmin;
      await bootApp();
      if (appAvailable("calendar") && location.hash === "#calendar" && !$('#appView').classList.contains('hidden')) {
        history.replaceState(null, "", location.pathname + location.search);
        CalendarApp.open();
      }
      if (appAvailable("mail") && location.hash === "#mail" && !$('#appView').classList.contains('hidden')) {
        history.replaceState(null, "", location.pathname + location.search);
        MailAppUI.open();
      }
      if (notice) toast(notice.text, notice.error);
    } else {
      showLogin();
      showLoginFactor(Boolean(me.requiresSecondFactor), Boolean(me.requiresPasswordChange));
      if (notice) {
        $('#loginError').textContent = notice.text;
        $('#loginError').classList.remove('hidden');
      }
    }
  } catch {
    renderGoogleLogin(false);
    renderMicrosoftLogin(false);
    showLogin();
  }
})();
