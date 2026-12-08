const officeFileTypes = new Set(['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp']);

function officeFileType(item) {
  const extension = /\.([^.]+)$/.exec(item.name)?.[1].toLowerCase();
  return !item.isDir && item.canDownload !== false && officeFileTypes.has(extension) ? extension : null;
}

let officeOpenRequest = 0;

async function openOfficeDocument(item) {
  const request = ++officeOpenRequest;
  const { editorPath, hash } = await fetchJson(`?action=officeSettings&path=${encodeURIComponent(item.vpath)}`);
  if (request !== officeOpenRequest) return;
  if (!editorPath) throw new Error('Instale o pacote do editor em public/vendor/office para abrir documentos.');

  const editor = new URL(editorPath, document.baseURI);
  if (editor.origin !== location.origin) throw new Error('O ZIZIYI deve estar na mesma origem do PHPFileMan.');

  const download = new URL(API, document.baseURI);
  download.search = new URLSearchParams({ action: 'download', path: item.vpath });
  const params = new URLSearchParams({
    pfm: '1', url: download.href, fileType: officeFileType(item), fileName: item.name
  });
  if (hash) {
    const save = new URL(API, document.baseURI);
    save.search = 'action=writeOffice';
    params.set('pfmSave', save.href);
    params.set('pfmPath', item.vpath);
    params.set('pfmHash', hash);
  }
  editor.hash = params.toString();

  const opened = openModal(item.name, `
    <section class="office-document" role="dialog" aria-modal="true" aria-labelledby="officeFilename">
      <header class="code-tools">
        <button type="button" class="btn" data-office-close title="Voltar aos arquivos" aria-label="Voltar aos arquivos">
          ${uiIcon('ui-voltar.png')}
        </button>
        <h2 class="code-filename" id="officeFilename">${fileIcon(item.name)}<span>${esc(item.name)}</span></h2>
        <span class="office-mode">${hash ? 'Edição' : 'Somente leitura'}</span>
      </header>
      <p class="office-note" role="status">Carregando documento…</p>
      <iframe title="ZIZIYI Office" referrerpolicy="no-referrer" allowfullscreen></iframe>
    </section>`, () => false, 'Fechar');
  if (!opened) return;
  const panel = $('#modalBody').querySelector('.office-document');
  const frame = panel.querySelector('iframe');
  const status = panel.querySelector('.office-note');
  const modal = $('#modal');
  const background = [...modal.parentElement.children].filter(element =>
    element !== modal && element.id !== 'toast' && !element.inert);
  for (const element of background) element.inert = true;
  let dirty = false;
  let saving = false;
  const timer = setTimeout(() => {
    status.textContent = 'O editor ainda não respondeu. Confira o pacote instalado e as requisições do editor no navegador.';
  }, 25000);
  const onMessage = event => {
    if (event.origin !== location.origin || event.source !== frame.contentWindow ||
        event.data?.app !== 'phpfileman-office') return;
    clearTimeout(timer);
    const action = event.data.status;
    if (action === 'saving') saving = true;
    if (['saved', 'error', 'saved-dirty'].includes(action)) saving = false;
    if (['dirty', 'saved-dirty'].includes(action)) dirty = true;
    if (action === 'saved') dirty = false;
    const messages = {
      ready: hash ? 'Use Salvar no editor ou Ctrl+S.' : 'Documento aberto para leitura.',
      dirty: 'Alterações pendentes.', saving: 'Salvando…', saved: 'Documento salvo.',
      'saved-dirty': 'Documento salvo. Há novas alterações.'
    };
    status.textContent = action === 'error' ? String(event.data.message || 'Falha no editor.') :
      (Object.hasOwn(messages, action) ? messages[action] : status.textContent);
  };
  window.addEventListener('message', onMessage);
  activeFileEditor = {
    close() {
      if (saving) return false;
      if (dirty && !confirm('Descartar as alterações no documento?')) return false;
      window.removeEventListener('message', onMessage);
      clearTimeout(timer);
      for (const element of background) element.inert = false;
      return true;
    }
  };
  const close = panel.querySelector('[data-office-close]');
  close.onclick = closeModal;
  close.focus();
  frame.src = editor.href;
}
