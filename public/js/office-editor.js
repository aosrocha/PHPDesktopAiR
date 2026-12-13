const officeFileTypes = new Set(['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp']);

function officeFileType(item) {
  const extension = /\.([^.]+)$/.exec(item.name)?.[1].toLowerCase();
  return !item.isDir && item.canDownload !== false && officeFileTypes.has(extension) ? extension : null;
}

let officeOpenRequest = 0;

const officeTemplates = {
  docx: 'Novo documento', xlsx: 'Nova planilha', pptx: 'Nova apresentação'
};
let officeDraft = 0;

async function chooseFileDestination(filename, format, app = 'office', localOnly = false) {
  const dialog = $('#officeDestinationDialog');
  if (dialog.open) return null;
  const {locations} = await fetchJson('?action=locations&app='+app);
  if (dialog.open) return null;
  const form = dialog.querySelector('form');
  const name = form.elements.name;
  const submit = form.querySelector('[type=submit]');
  const tree = dialog.querySelector('.transfer-tree');
  const label = dialog.querySelector('.office-destination-label');
  name.value = filename || `${officeTemplates[format] || 'Novo arquivo'}.${format}`;
  name.setCustomValidity('');
  let destination = null;
  label.textContent = 'Selecione uma pasta de destino.';
  submit.disabled = true;
  const roots = locations.filter(location => (!localOnly || location.type === 'local') && location.access === 'RW' && !/^(?:ftp|sftp)-/.test(location.id) &&
    (!location.classification?.extensions?.length || location.classification.extensions.includes(format.toLowerCase())));
  const root = document.createElement('details');
  root.open = true;
  const summary = document.createElement('summary');
  summary.textContent = 'Raiz virtual';
  root.append(summary);
  tree.replaceChildren(root);

  function select(path, display) {
    destination = path;
    label.textContent = `Destino: ${display}`;
    submit.disabled = false;
  }

  function folderNode(title, path, display) {
    const node = document.createElement('details');
    const caption = document.createElement('summary');
    caption.textContent = title;
    const choose = document.createElement('button');
    choose.type = 'button';
    choose.className = 'btn link';
    choose.textContent = 'Selecionar esta pasta';
    choose.disabled = true;
    choose.onclick = () => select(path, display);
    const children = document.createElement('div');
    node.append(caption, choose, children);
    let loaded = false;
    node.addEventListener('toggle', async () => {
      if (!node.open || loaded) return;
      loaded = true;
      children.textContent = 'Carregando…';
      try {
        const listing = await fetchJson(`?action=list&app=${app}&path=${encodeURIComponent(path)}`);
        choose.disabled = !destinationWritable(listing);
        const folders = transferFolders(listing);
        children.replaceChildren(...folders.map(item =>
          folderNode(item.name, item.vpath, `${display} / ${item.name}`)));
        if (!folders.length) children.textContent = 'Sem subpastas.';
      } catch (error) {
        children.textContent = error.message;
        loaded = false;
      }
    });
    return node;
  }
  root.append(...roots.map(location => folderNode(location.name, '/' + location.id, location.name)));
  if (!roots.length) label.textContent = 'Nenhum local disponível para gravação.';
  const currentRoot = roots.find(location => state.path === '/' + location.id || state.path.startsWith('/' + location.id + '/'));
  if (currentRoot && currentListing && destinationWritable(currentListing)) select(state.path, state.path);

  return new Promise(resolve => {
    const finish = result => {
      dialog.close();
      resolve(result);
    };
    name.oninput = () => name.setCustomValidity('');
    dialog.oncancel = event => {
      event.preventDefault();
      finish(null);
    };
    dialog.querySelector('[data-destination-cancel]').onclick = () => finish(null);
    form.onsubmit = event => {
      event.preventDefault();
      if (!destination) return;
      const typed = name.value.trim();
      if (!typed || /[/\\\x00-\x1F]/.test(typed)) {
        name.setCustomValidity('Informe apenas o nome do arquivo.');
        name.reportValidity();
        return;
      }
      const destinationName = typed.toLowerCase().endsWith('.' + format) ? typed : typed + '.' + format;
      finish({ directory: destination, name: destinationName });
    };
    dialog.showModal();
    name.focus();
    name.select();
  });
}

for (const button of document.querySelectorAll('[data-new-office]')) {
  button.onclick = () => {
    const format = button.dataset.newOffice;
    openOfficeDocument({ name: `${officeTemplates[format]}.${format}`, vpath: `draft-${++officeDraft}` }, undefined, format)
      .catch(error => toast(error.message, true));
  };
}

async function openOfficeDocument(item, separator, creation) {
  if (!appAvailable('office')) return;
  const key = 'office:' + item.vpath;
  const existing = fileWindows.get(key);
  if (existing) {
    showFileWindow(existing);
    return;
  }
  checkFileWindowLimit();
  const request = ++officeOpenRequest;
  const table = csvFile(item);
  const format = creation || (table ? 'csv' : officeFileType(item));
  const [{ editorPath, hash }, csv] = await Promise.all([
    fetchJson(`?action=officeSettings&path=${encodeURIComponent(creation ? '' : item.vpath)}`),
    table ? officeCsvBlob(item, separator) : null
  ]);
  if (request !== officeOpenRequest) return;
  checkFileWindowLimit();
  if (!editorPath) throw new Error('Instale o pacote do editor em public/vendor/office para abrir documentos.');

  const editor = new URL(editorPath, document.baseURI);
  if (editor.origin !== location.origin) throw new Error('O editor deve estar na mesma origem do PHPDesktopAiR.');

  const author = account.profile.full_name?.trim() || account.username || 'Minha conta';
  const download = new URL(API, document.baseURI);
  download.search = new URLSearchParams({ action: 'download', app: 'office', path: item.vpath });
  const url = csv ? URL.createObjectURL(csv) : download.href;
  const writable = (Boolean(hash) || Boolean(creation)) && !table;
  let hasLocation = Boolean(hash);
  const params = new URLSearchParams({
    pfm: '1', fileType: format, fileName: item.name,
    pfmAuthor: author
  });
  if (creation) params.set('new', creation);
  else params.set('url', url);
  if (writable) {
    const save = new URL(API, document.baseURI);
    save.search = 'action=writeOffice';
    params.set('pfmSave', save.href);
    if (hasLocation) {
      params.set('pfmPath', item.vpath);
      params.set('pfmHash', hash);
    }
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
      <span class="office-brand">${uiIcon('028-pasta.png')}<strong>PHPDesktopAiR Office</strong></span>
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
      ${writable ? `<button class="btn office-window-button office-save office-save-as" type="button" data-office-save-as disabled
        title="Salvar como…" aria-label="Salvar como"><span aria-hidden="true">AS</span></button>` : ''}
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
  let supportsSaveAs = false;
  const saveAsButton = panel.querySelector('[data-office-save-as]');
  let pending = null;
  const windowState = registerFileWindow(key, item, panel);
  const { task } = windowState;
  if (creation) windowState.dirty = true;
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
      const capabilities = String(event.data.message || '').split(' ');
      supportsCopy = capabilities.includes('save-copy');
      supportsSaveAs = capabilities.includes('save-as');
      if (creation && !supportsSaveAs) message('Atualize o pacote Office para criar arquivos.');
    }
    if (action === 'choose-destination') {
      chooseFileDestination(windowState.name, format).then(target => {
        frame.contentWindow.postMessage({ app: 'phpfileman-office', command: 'destination', target }, location.origin);
      });
      return;
    }
    if (action === 'saving') windowState.saving = true;
    if (['saved', 'error', 'saved-dirty', 'cancelled'].includes(action)) windowState.saving = false;
    if (['dirty', 'saved-dirty'].includes(action)) windowState.dirty = true;
    if (action === 'saved') windowState.dirty = false;
    if (pending && ['saved', 'saved-dirty', 'error', 'cancelled'].includes(action)) {
      const request = pending;
      pending = null;
      clearTimeout(request.timeout);
      windowState.pendingSave = false;
      if (action === 'error' || action === 'cancelled' || (request.copy && !event.data.message)) {
        request.reject(new Error(event.data.message || 'O salvamento não foi confirmado.'));
      } else request.resolve();
    }
    saveButton.disabled = !writable || !ready || windowState.saving || windowState.pendingSave;
    if (saveAsButton) saveAsButton.disabled = !ready || windowState.saving || windowState.pendingSave;
    const savedLocation = event.data.saved;
    if ((action === 'saved' || action === 'saved-dirty') && typeof savedLocation?.name === 'string') {
      hasLocation = Boolean(savedLocation.path);
      fileWindows.delete(windowState.key);
      windowState.key = hasLocation ? 'office:' + savedLocation.path : 'office:remote-draft:' + (++officeDraft);
      fileWindows.set(windowState.key, windowState);
      windowState.name = savedLocation.name;
      panel.setAttribute('aria-label', savedLocation.name);
      const title = panel.querySelector('.office-filename');
      title.textContent = title.title = savedLocation.name;
      task.querySelector('span').textContent = savedLocation.name;
    }
    task.classList.toggle('office-task-dirty', windowState.dirty);
    task.title = `Restaurar ${windowState.name}${windowState.dirty ? ' · Alterações pendentes' : ''}`;
    if (action === 'error') message(String(event.data.message || 'Falha no editor.'));
    else if (action === 'saving') message('Salvando…');
    else {
      if (!(action === 'ready' && creation && !supportsSaveAs)) message('');
      if (action === 'saved' || action === 'saved-dirty') {
        const saved = event.data.message ? `Cópia salva: ${event.data.message}` :
          savedLocation ? `Arquivo salvo como ${savedLocation.name}.` : 'Documento salvo.';
        toast(action === 'saved-dirty' ? saved + ' Há novas alterações.' : saved);
        if ((event.data.message || savedLocation) && typeof refreshAll === 'function') refreshAll();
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
    if (!hasLocation) {
      saveAsButton?.click();
      return;
    }
    try { saveOriginal(); }
    catch (error) { message(error.message); }
  };
  async function requestSave(copy = false, target = null) {
    if (!writable || !ready || windowState.saving || pending) {
      throw new Error('O editor ainda não está disponível para salvar.');
    }
    if (copy && !supportsCopy) {
      throw new Error('Atualize o pacote Office para usar Salvar cópia.');
    }
    windowState.pendingSave = true;
    saveButton.disabled = true;
    if (saveAsButton) saveAsButton.disabled = true;
    try {
      await new Promise((resolve, reject) => {
        const timeout = setTimeout(() => {
          pending = null;
          if (copy || target) frame.contentWindow.postMessage(
            { app: 'phpfileman-office', command: target ? 'cancel-save-as' : 'cancel-copy' }, location.origin
          );
          reject(new Error('O editor não confirmou o salvamento. O documento permanece aberto.'));
        }, 45000);
        pending = { resolve, reject, timeout, copy };
        try {
          if (target) {
            frame.contentWindow.postMessage({ app: 'phpfileman-office', command: 'save-as', target }, location.origin);
          } else if (copy) {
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
      if (saveAsButton) saveAsButton.disabled = windowState.saving;
    }
  }
  async function saveAs() {
    if (!supportsSaveAs) throw new Error('Atualize o pacote Office para usar Salvar como.');
    const target = await chooseFileDestination(windowState.name, format);
    if (!target) return false;
    await requestSave(false, target);
    return true;
  }
  if (saveAsButton) saveAsButton.onclick = () => saveAs().catch(error => message(error.message));
  windowState.save = async copy => {
    if (!hasLocation) {
      if (!await saveAs()) throw new Error('Salvamento cancelado.');
      return;
    }
    await requestSave(copy);
  };
  windowState.onClose = () => {
    window.removeEventListener('message', windowState.onMessage);
    clearTimeout(windowState.timer);
    if (csv) URL.revokeObjectURL(url);
  };
  frame.src = editor.href;
}
