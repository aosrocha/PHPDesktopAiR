const paintMimeTypes = new Map([
  ['png', 'image/png'], ['jpg', 'image/jpeg'], ['jpeg', 'image/jpeg'], ['webp', 'image/webp']
]);
let paintDraft = 0;
let paintOpenRequest = 0;

function canEditImage(item) {
  if (!appAvailable('paint')) return false;
  return !item.isDir && item.readable !== false && item.canDownload !== false &&
    paintMimeTypes.has(fileExtension(item.name));
}

async function editImage(item) {
  if (!appAvailable('paint')) return;
  const key = 'paint:' + (item?.vpath || `draft-${++paintDraft}`);
  const existing = fileWindows.get(key);
  if (existing) {
    showFileWindow(existing);
    return;
  }
  checkFileWindowLimit();
  const request = ++paintOpenRequest;
  const { editorPath, hash: originalHash } = await fetchJson(`?action=imageSettings&path=${encodeURIComponent(item?.vpath || '')}`);
  if (request !== paintOpenRequest) return;
  if (!editorPath) throw new Error('Instale o pacote do miniPaint em public/vendor/minipaint para editar imagens.');
  const editor = new URL(editorPath, document.baseURI);
  if (editor.origin !== location.origin) throw new Error('O miniPaint deve estar na mesma origem do PHPDesktopAiR.');
  editor.searchParams.set('lang', 'pt');
  const format = item ? fileExtension(item.name) : 'png';
  const mime = paintMimeTypes.get(format);
  let hash = originalHash;
  let path = item?.vpath;
  let revision = 0;
  let editsInFlight = 0;
  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document paint-window';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-modal', 'true');
  const filename = item?.name || 'Nova imagem.png';
  panel.setAttribute('aria-label', filename);
  panel.innerHTML = `
    <header class="office-titlebar">
      <span class="office-brand">${uiIcon('010-imagem.png')}<strong>PHPDesktopAiR Paint</strong></span>
      <span class="office-filename" title="${esc(filename)}">${esc(filename)}</span>
      <button class="btn office-window-button office-save" type="button" data-paint-save disabled title="Salvar (Ctrl+S)" aria-label="Salvar imagem"><span aria-hidden="true"></span></button>
      <button class="btn office-window-button office-save office-save-as" type="button" data-paint-save-as disabled title="Salvar como…" aria-label="Salvar como"><span aria-hidden="true">AS</span></button>
      <button class="btn office-window-button" type="button" data-window-minimize title="Minimizar" aria-label="Minimizar">−</button>
      <button class="btn office-window-button office-expand" type="button" data-window-fullscreen title="Tela cheia" aria-label="Tela cheia" aria-pressed="false"><span aria-hidden="true"></span></button>
      <button class="btn office-window-button office-close" type="button" data-window-close title="Fechar editor de imagens" aria-label="Fechar editor de imagens">×</button>
    </header>
    <iframe title="PHPDesktopAiR Paint" referrerpolicy="no-referrer" allowfullscreen></iframe>
    <p class="office-note" role="status">Carregando editor de imagens…</p>`;
  const frame = panel.querySelector('iframe');
  const status = panel.querySelector('.office-note');
  const save = panel.querySelector('[data-paint-save]');
  const saveAs = panel.querySelector('[data-paint-save-as]');
  const windowState = registerFileWindow(key, { name: filename }, panel);
  const { task } = windowState;
  let paint;
  let ready = false;
  const say = text => {
    status.textContent = text;
    status.hidden = !text;
  };
  function updateDirty(dirty) {
    windowState.dirty = dirty;
    task.classList.toggle('office-task-dirty', dirty);
    task.title = `Restaurar ${windowState.name}${dirty ? ' · Alterações pendentes' : ''}`;
  }
  function canContinue() {
    return panel.isConnected;
  }
  windowState.onClose = () => { frame.onload = null; };
  windowState.onShow = () => frame.focus();

  async function encodeImage() {
    const { width, height } = paint.Layers.get_dimensions();
    if (width < 1 || height < 1 || width > 8192 || height > 8192 || width * height > 32000000) {
      throw new Error('A imagem excede 8192 px por lado ou 32 milhões de pixels.');
    }
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d');
    if (!context) throw new Error('O navegador não conseguiu preparar a imagem.');
    if (mime === 'image/jpeg') {
      context.fillStyle = '#fff';
      context.fillRect(0, 0, width, height);
    }
    paint.Layers.convert_layers_to_canvas(context, null, false);
    const blob = await new Promise(resolve => canvas.toBlob(resolve, mime, 0.95));
    if (!blob || blob.type !== mime) throw new Error('O navegador não conseguiu exportar a imagem nesse formato.');
    return blob;
  }

  async function saveImage(copy = false, saveAsRequested = false) {
    if (!ready || windowState.saving || windowState.pendingSave) return;
    let destination = null;
    if (saveAsRequested || !hash) {
      windowState.pendingSave = true;
      try { destination = await chooseFileDestination(windowState.name, format, 'paint'); }
      finally { windowState.pendingSave = false; }
      if (!destination) return false;
    }
    if (editsInFlight) throw new Error('Aguarde a conclusão da ferramenta antes de salvar.');
    windowState.saving = save.disabled = saveAs.disabled = true;
    const savedRevision = revision;
    try {
      say('Salvando imagem…');
      const blob = await encodeImage();
      const form = new FormData();
      let action;
      if (destination) {
        action = 'writeImageAs';
        form.append('directory', destination.directory);
        form.append('name', destination.name);
        form.append('format', format);
      } else {
        action = copy ? 'writeImageCopy' : 'writeImage';
        form.append('path', path);
        form.append('hash', hash);
      }
      form.append('document', blob, windowState.name);
      const response = await fetch(`${API}?action=${action}`, {
        method: 'POST', credentials: 'same-origin', headers: { 'X-PHPFileMan': 'image-save' }, body: form
      });
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.error || 'Não foi possível salvar a imagem.');
      if (destination) {
        windowState.name = result.name;
        panel.setAttribute('aria-label', result.name);
        task.querySelector('span').textContent = result.name;
        const title = panel.querySelector('.office-filename');
        title.textContent = title.title = result.name;
        fileWindows.delete(windowState.key);
        path = result.remote ? null : result.vpath;
        hash = path ? result.hash : null;
        save.title = hash ? 'Salvar (Ctrl+S)' : 'Salvar em outra pasta (Ctrl+S)';
        windowState.key = path ? 'paint:' + path : 'paint:draft-' + (++paintDraft);
        fileWindows.set(windowState.key, windowState);
      } else if (!copy) hash = result.hash;
      updateDirty(revision !== savedRevision);
      say(windowState.dirty ? 'Há alterações posteriores ao salvamento.' : '');
      toast(destination || copy ? `Imagem salva: ${result.name || result.copyName}` : 'Imagem salva.');
      if (destination || copy) refreshAll();
      return true;
    } catch (error) {
      say(error.message);
      throw error;
    } finally {
      windowState.saving = save.disabled = saveAs.disabled = false;
    }
  }
  windowState.save = async copy => {
    if (!await saveImage(copy)) throw new Error('Salvamento cancelado.');
  };
  save.onclick = () => saveImage().catch(error => toast(error.message, true));
  saveAs.onclick = () => saveImage(false, true).catch(error => toast(error.message, true));

  frame.onload = async () => {
    try {
      paint = frame.contentWindow;
      const paintDocument = frame.contentDocument;
      paintDocument.title = 'PHPDesktopAiR Paint';
      const brand = paintDocument.querySelector('.logo');
      if (brand) brand.textContent = 'PHPDesktopAiR Paint';
      if (!paint.Layers || !paint.State) throw new Error('Não foi possível carregar o miniPaint.');
      if (item) {
        const image = new paint.Image();
        // Image URLs are resolved against the iframe, so use the parent base.
        image.src = new URL(`${API}?action=preview&app=paint&path=${encodeURIComponent(item.vpath)}`, document.baseURI).href;
        await image.decode();
        if (!canContinue()) return;
        if (image.naturalWidth > 8192 || image.naturalHeight > 8192 ||
            image.naturalWidth * image.naturalHeight > 32000000) {
          throw new Error('A imagem excede 8192 px por lado ou 32 milhões de pixels.');
        }
        const result = await paint.Layers.insert({
          name: filename, type: 'image', data: image,
          width: image.naturalWidth, height: image.naturalHeight,
          width_original: image.naturalWidth, height_original: image.naturalHeight,
        });
        if (result?.status === 'aborted') throw new Error('Não foi possível abrir a imagem no miniPaint.');
      }
      if (!canContinue()) return;
      for (const method of ['do_action', 'undo_action', 'redo_action']) {
        const original = paint.State[method];
        paint.State[method] = async function (...args) {
          const action = method === 'do_action' ? args[0] :
            this.action_history[this.action_history_index - (method === 'undo_action' ? 1 : 0)];
          // Advance before asynchronous edits so a save in flight cannot mark them clean.
          const changes = action && action.action_id !== 'select_layer';
          if (!changes) return original.apply(this, args);
          revision++;
          editsInFlight++;
          if (canContinue()) updateDirty(true);
          try {
            return await original.apply(this, args);
          } finally {
            editsInFlight--;
          }
        };
      }
      paint.document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
          event.preventDefault();
          event.stopImmediatePropagation();
          save.click();
        }
      }, true);
      ready = true;
      save.disabled = saveAs.disabled = false;
      if (!hash) save.title = 'Salvar em outra pasta (Ctrl+S)';
      updateDirty(!item);
      say('');
    } catch (error) {
      if (canContinue()) say(error.message || 'Não foi possível abrir a imagem.');
    }
  };
  frame.src = editor.href;
}

document.querySelector('[data-new-image]').onclick = () => editImage().catch(error => toast(error.message, true));
