const officeFileTypes = new Set(['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp']);

function officeFileType(item) {
  const extension = /\.([^.]+)$/.exec(item.name)?.[1].toLowerCase();
  return !item.isDir && item.canDownload !== false && officeFileTypes.has(extension) ? extension : null;
}

let officeOpenRequest = 0;

async function openOfficeDocument(item, separator) {
  const key = 'office:' + item.vpath;
  const existing = fileWindows.get(key);
  if (existing) {
    showFileWindow(existing);
    return;
  }
  checkFileWindowLimit();
  const request = ++officeOpenRequest;
  const table = csvFile(item);
  const [{ editorPath, hash }, csv] = await Promise.all([
    fetchJson(`?action=officeSettings&path=${encodeURIComponent(item.vpath)}`),
    table ? officeCsvBlob(item, separator) : null
  ]);
  if (request !== officeOpenRequest) return;
  checkFileWindowLimit();
  if (!editorPath) throw new Error('Instale o pacote do editor em public/vendor/office para abrir documentos.');

  const editor = new URL(editorPath, document.baseURI);
  if (editor.origin !== location.origin) throw new Error('O editor deve estar na mesma origem do PHPFileMan.');

  const author = account.profile.full_name?.trim() || account.username || 'Minha conta';
  const download = new URL(API, document.baseURI);
  download.search = new URLSearchParams({ action: 'download', path: item.vpath });
  const url = csv ? URL.createObjectURL(csv) : download.href;
  const writable = Boolean(hash) && !table;
  const params = new URLSearchParams({
    pfm: '1', url, fileType: table ? 'csv' : officeFileType(item), fileName: item.name,
    pfmAuthor: author
  });
  if (writable) {
    const save = new URL(API, document.baseURI);
    save.search = 'action=writeOffice';
    params.set('pfmSave', save.href);
    params.set('pfmPath', item.vpath);
    params.set('pfmHash', hash);
  }
  editor.hash = params.toString();

  const mode = writable ? 'Leitura e escrita' : 'Somente leitura';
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
        ${uiIcon(writable ? '112-lapis.png' : 'ui-seguranca.png')}
      </span>
      <button class="btn office-window-button office-save" type="button" data-office-save disabled
        title="${writable ? 'Salvar (Ctrl+S)' : 'Salvar indisponível em modo somente leitura'}" aria-label="Salvar documento">
        <span aria-hidden="true"></span>
      </button>
      <button class="btn office-window-button" type="button" data-window-minimize title="Minimizar" aria-label="Minimizar">−</button>
      <button class="btn office-window-button office-expand" type="button" data-window-fullscreen title="Tela cheia" aria-label="Tela cheia" aria-pressed="false"><span aria-hidden="true"></span></button>
      <button class="btn office-window-button office-close" type="button" data-window-close title="Fechar documento" aria-label="Fechar documento">×</button>
    </header>
    <iframe title="Editor de documentos" referrerpolicy="no-referrer" allowfullscreen></iframe>
    <p class="office-note" role="status">Carregando documento…</p>`;
  const image = account.google?.usePicture ? account.google.picture || account.avatar : account.avatar;
  renderAvatar(panel.querySelector('.account-avatar'), image);

  const frame = panel.querySelector('iframe');
  const status = panel.querySelector('.office-note');
  const saveButton = panel.querySelector('[data-office-save]');
  let ready = false;
  let supportsCopy = false;
  let pending = null;
  const windowState = registerFileWindow(key, item, panel);
  const { task } = windowState;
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
    if (action === 'ready') {
      ready = true;
      supportsCopy = event.data.message === 'save-copy';
    }
    if (action === 'saving') windowState.saving = true;
    if (['saved', 'error', 'saved-dirty'].includes(action)) windowState.saving = false;
    if (['dirty', 'saved-dirty'].includes(action)) windowState.dirty = true;
    if (action === 'saved') windowState.dirty = false;
    if (pending && ['saved', 'saved-dirty', 'error'].includes(action)) {
      const request = pending;
      pending = null;
      clearTimeout(request.timeout);
      windowState.pendingSave = false;
      if (action === 'error' || (request.copy && !event.data.message)) {
        request.reject(new Error(event.data.message || 'O editor não confirmou a gravação da cópia.'));
      } else request.resolve();
    }
    saveButton.disabled = !writable || !ready || windowState.saving || windowState.pendingSave;
    task.classList.toggle('office-task-dirty', windowState.dirty);
    task.title = `Restaurar ${item.name}${windowState.dirty ? ' · Alterações pendentes' : ''}`;
    if (action === 'error') message(String(event.data.message || 'Falha no editor.'));
    else if (action === 'saving') message('Salvando…');
    else {
      message('');
      if (action === 'saved' || action === 'saved-dirty') {
        const saved = event.data.message ? `Cópia salva: ${event.data.message}` : 'Documento salvo.';
        toast(action === 'saved-dirty' ? saved + ' Há novas alterações.' : saved);
        if (event.data.message && typeof refreshAll === 'function') refreshAll();
      }
    }
  };
  window.addEventListener('message', windowState.onMessage);
  function saveOriginal() {
    const engine = frame.contentDocument?.querySelector('iframe[name="frameEditor"]')?.contentWindow;
    const documentEditor = engine?.Asc?.editor ?? engine?.editor;
    if (typeof documentEditor?.asc_Save !== 'function') {
      throw new Error('O comando de gravação ainda está indisponível.');
    }
    documentEditor.asc_Save();
  }
  saveButton.onclick = () => {
    if (!writable || !ready || windowState.saving || windowState.pendingSave) return;
    try { saveOriginal(); }
    catch (error) { message(error.message); }
  };
  windowState.save = async copy => {
    if (!writable || !ready || windowState.saving || pending) {
      throw new Error('O editor ainda não está disponível para salvar.');
    }
    if (copy && !supportsCopy) {
      throw new Error('Atualize o pacote Office para usar Salvar cópia.');
    }
    windowState.pendingSave = true;
    saveButton.disabled = true;
    try {
      await new Promise((resolve, reject) => {
        const timeout = setTimeout(() => {
          pending = null;
          if (copy) frame.contentWindow.postMessage({ app: 'phpfileman-office', command: 'cancel-copy' }, location.origin);
          reject(new Error('O editor não confirmou o salvamento. O documento permanece aberto.'));
        }, 45000);
        pending = { resolve, reject, timeout, copy };
        try {
          if (copy) {
            frame.contentWindow.postMessage({ app: 'phpfileman-office', command: 'save-copy' }, location.origin);
          } else saveOriginal();
        } catch (error) {
          clearTimeout(timeout);
          pending = null;
          reject(error);
        }
      });
    } finally {
      windowState.pendingSave = false;
      saveButton.disabled = windowState.saving;
    }
  };
  windowState.onClose = () => {
    window.removeEventListener('message', windowState.onMessage);
    clearTimeout(windowState.timer);
    if (csv) URL.revokeObjectURL(url);
  };
  frame.src = editor.href;
}
