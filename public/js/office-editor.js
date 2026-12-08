const officeFileTypes = new Set(['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp']);

function officeFileType(item) {
  const extension = /\.([^.]+)$/.exec(item.name)?.[1].toLowerCase();
  return !item.isDir && item.canDownload !== false && officeFileTypes.has(extension) ? extension : null;
}

const officeWindows = new Map();
const officeWindowLimit = 8;
const officeTasks = document.getElementById('officeTasks');
const officeLayer = document.getElementById('officeWindowLayer');
let activeOfficeWindow = null;
let officeOpenRequest = 0;
let officeBackground = [];

function hideOfficeWindow(windowState) {
  if (activeOfficeWindow !== windowState) return;
  if (document.fullscreenElement === windowState.panel) {
    document.exitFullscreen().catch(() => {});
  }
  windowState.panel.hidden = true;
  activeOfficeWindow = null;
  for (const element of officeBackground) element.inert = false;
  officeBackground = [];
}

function showOfficeWindow(windowState) {
  if (!$('#modal').classList.contains('hidden')) {
    toast('Feche a janela atual antes de restaurar o documento.', true);
    return;
  }
  if (activeOfficeWindow === windowState) return;
  if (activeOfficeWindow) hideOfficeWindow(activeOfficeWindow);
  windowState.previousFocus = document.activeElement;
  activeOfficeWindow = windowState;
  officeBackground = [...officeLayer.parentElement.children].filter(element =>
    element !== officeLayer && element.id !== 'toast' && !element.inert);
  for (const element of officeBackground) element.inert = true;
  windowState.panel.hidden = false;
  windowState.panel.querySelector('[data-office-minimize]').focus();
}

function closeOfficeWindow(windowState) {
  if (windowState.saving) {
    toast('Aguarde o salvamento antes de fechar o documento.');
    return;
  }
  if (windowState.dirty && !confirm('Descartar as alterações neste documento?')) return;
  hideOfficeWindow(windowState);
  window.removeEventListener('message', windowState.onMessage);
  clearTimeout(windowState.timer);
  windowState.panel.remove();
  windowState.task.remove();
  officeWindows.delete(windowState.path);
  officeTasks.hidden = officeWindows.size === 0;
  if (windowState.previousFocus?.isConnected) windowState.previousFocus.focus({ preventScroll: true });
}

function confirmOfficeLogout() {
  if ([...officeWindows.values()].some(entry => entry.saving)) {
    toast('Aguarde o salvamento dos documentos antes de sair.');
    return false;
  }
  return ![...officeWindows.values()].some(entry => entry.dirty) ||
    confirm('Sair e descartar as alterações nos documentos Office abertos?');
}

function syncOfficeFullscreen() {
  for (const entry of officeWindows.values()) {
    const button = entry.panel.querySelector('[data-office-fullscreen]');
    const full = document.fullscreenElement === entry.panel;
    button.setAttribute('aria-pressed', String(full));
    button.title = full ? 'Sair da tela cheia' : 'Tela cheia';
    button.setAttribute('aria-label', button.title);
  }
}
document.addEventListener('fullscreenchange', syncOfficeFullscreen);

async function openOfficeDocument(item) {
  const existing = officeWindows.get(item.vpath);
  if (existing) {
    showOfficeWindow(existing);
    return;
  }
  if (officeWindows.size >= officeWindowLimit) {
    throw new Error('Você já tem oito documentos abertos. Feche um deles para abrir outro.');
  }
  const request = ++officeOpenRequest;
  const { editorPath, hash } = await fetchJson(`?action=officeSettings&path=${encodeURIComponent(item.vpath)}`);
  if (request !== officeOpenRequest) return;
  if (!editorPath) throw new Error('Instale o pacote do editor em public/vendor/office para abrir documentos.');

  const editor = new URL(editorPath, document.baseURI);
  if (editor.origin !== location.origin) throw new Error('O editor deve estar na mesma origem do PHPFileMan.');

  const author = account.profile.full_name?.trim() || account.username || 'Minha conta';
  const download = new URL(API, document.baseURI);
  download.search = new URLSearchParams({ action: 'download', path: item.vpath });
  const params = new URLSearchParams({
    pfm: '1', url: download.href, fileType: officeFileType(item), fileName: item.name,
    pfmAuthor: author
  });
  if (hash) {
    const save = new URL(API, document.baseURI);
    save.search = 'action=writeOffice';
    params.set('pfmSave', save.href);
    params.set('pfmPath', item.vpath);
    params.set('pfmHash', hash);
  }
  editor.hash = params.toString();

  const mode = hash ? 'Leitura e escrita' : 'Somente leitura';
  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-modal', 'true');
  panel.setAttribute('aria-label', item.name);
  panel.innerHTML = `
    <header class="office-titlebar">
      <span class="office-brand">${uiIcon('028-pasta.png')}<strong>PHPFileMan Office</strong></span>
      <span class="office-filename" title="${esc(item.name)}">${esc(item.name)}</span>
      <span class="office-author" title="${esc(author)}">
        <span class="account-avatar" aria-hidden="true"></span><span class="office-author-name">${esc(author)}</span>
      </span>
      <span class="office-access" role="img" aria-label="${mode}" title="${mode}">
        ${uiIcon(hash ? '112-lapis.png' : 'ui-seguranca.png')}
      </span>
      <button class="btn office-window-button office-save" type="button" data-office-save disabled
        title="${hash ? 'Salvar (Ctrl+S)' : 'Salvar indisponível em modo somente leitura'}" aria-label="Salvar documento">
        <span aria-hidden="true"></span>
      </button>
      <button class="btn office-window-button" type="button" data-office-minimize title="Minimizar" aria-label="Minimizar">−</button>
      <button class="btn office-window-button office-expand" type="button" data-office-fullscreen title="Tela cheia" aria-label="Tela cheia" aria-pressed="false"><span aria-hidden="true"></span></button>
      <button class="btn office-window-button office-close" type="button" data-office-close title="Fechar documento" aria-label="Fechar documento">×</button>
    </header>
    <iframe title="Editor de documentos" referrerpolicy="no-referrer" allowfullscreen></iframe>
    <p class="office-note" role="status">Carregando documento…</p>`;
  const image = account.google?.usePicture ? account.google.picture || account.avatar : account.avatar;
  renderAvatar(panel.querySelector('.account-avatar'), image);

  const task = document.createElement('button');
  task.type = 'button';
  task.className = 'btn office-task';
  task.title = `Restaurar ${item.name}`;
  task.innerHTML = `${fileIcon(item.name)}<span>${esc(item.name)}</span>`;
  const frame = panel.querySelector('iframe');
  const status = panel.querySelector('.office-note');
  const saveButton = panel.querySelector('[data-office-save]');
  let ready = false;
  const windowState = { path: item.vpath, panel, task, dirty: false, saving: false };
  const message = text => {
    status.textContent = text;
    status.hidden = !text;
  };
  windowState.timer = setTimeout(() => {
    message('O editor ainda não respondeu. Confira o pacote instalado e as requisições no navegador.');
  }, 25000);
  windowState.onMessage = event => {
    if (event.origin !== location.origin || event.source !== frame.contentWindow ||
        event.data?.app !== 'phpfileman-office') return;
    clearTimeout(windowState.timer);
    const action = event.data.status;
    if (action === 'ready') ready = true;
    if (action === 'saving') windowState.saving = true;
    if (['saved', 'error', 'saved-dirty'].includes(action)) windowState.saving = false;
    if (['dirty', 'saved-dirty'].includes(action)) windowState.dirty = true;
    if (action === 'saved') windowState.dirty = false;
    saveButton.disabled = !hash || !ready || windowState.saving;
    task.classList.toggle('office-task-dirty', windowState.dirty);
    task.title = `Restaurar ${item.name}${windowState.dirty ? ' · Alterações pendentes' : ''}`;
    if (action === 'error') message(String(event.data.message || 'Falha no editor.'));
    else if (action === 'saving') message('Salvando…');
    else {
      message('');
      if (action === 'saved') toast('Documento salvo.');
      if (action === 'saved-dirty') toast('Documento salvo. Há novas alterações.');
    }
  };
  window.addEventListener('message', windowState.onMessage);
  saveButton.onclick = () => {
    if (!hash || !ready || windowState.saving) return;
    try {
      const engine = frame.contentDocument.querySelector('iframe[name="frameEditor"]')?.contentWindow;
      const documentEditor = engine?.Asc?.editor ?? engine?.editor;
      if (typeof documentEditor?.asc_Save !== 'function') {
        throw new Error('O comando de gravação ainda está indisponível.');
      }
      documentEditor.asc_Save();
    } catch {
      message('Não foi possível acionar Salvar. Tente Ctrl+S dentro do documento.');
    }
  };
  panel.querySelector('[data-office-minimize]').onclick = () => {
    hideOfficeWindow(windowState);
    task.focus();
  };
  const fullscreen = panel.querySelector('[data-office-fullscreen]');
  fullscreen.disabled = !document.fullscreenEnabled;
  fullscreen.onclick = async () => {
    try {
      if (document.fullscreenElement === panel) await document.exitFullscreen();
      else await panel.requestFullscreen();
    } catch {
      toast('Não foi possível mudar para tela cheia.', true);
    }
  };
  panel.querySelector('[data-office-close]').onclick = () => closeOfficeWindow(windowState);
  task.onclick = () => showOfficeWindow(windowState);
  officeWindows.set(item.vpath, windowState);

  // Keep the iframe in the same DOM position so minimizing never restarts the editor.
  officeLayer.append(panel);
  officeTasks.append(task);
  officeTasks.hidden = false;
  showOfficeWindow(windowState);
  frame.src = editor.href;
}
