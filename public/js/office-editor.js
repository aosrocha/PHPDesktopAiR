const officeFileTypes = new Set(['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp']);

function officeFileType(item) {
  const extension = /\.([^.]+)$/.exec(item.name)?.[1].toLowerCase();
  return !item.isDir && item.canDownload !== false && officeFileTypes.has(extension) ? extension : null;
}

async function openOfficeDocument(item) {
  const { editorPath } = await fetchJson('?action=officeSettings');
  const download = new URL(API, document.baseURI);
  download.search = new URLSearchParams({ action: 'download', path: item.vpath });
  const hosted = 'https://o.ziziyi.com/';
  let editor = new URL(hosted);
  let direct = false;
  if (editorPath) {
    editor = new URL(editorPath, location.origin);
    if (editor.origin !== location.origin || !['http:', 'https:'].includes(editor.protocol)) {
      throw new Error('Configure um endereço do ZIZIYI no mesmo site do PHPFileMan.');
    }
    editor.hash = new URLSearchParams({
      url: download.href, fileType: officeFileType(item), fileName: item.name,
      editing: item.writable === true && !item.remote ? '1' : '0'
    }).toString();
    direct = true;
  }
  const opened = openModal(item.name, `
    <section class="office-document" role="dialog" aria-modal="true" aria-labelledby="officeFilename">
      <header class="code-tools">
        <button type="button" class="btn" data-office-close title="Voltar aos arquivos" aria-label="Voltar aos arquivos">
          ${uiIcon('ui-voltar.png')}
        </button>
        <h2 class="code-filename" id="officeFilename">${fileIcon(item.name)}<span>${esc(item.name)}</span></h2>
        <div class="code-actions">
          <a class="btn" href="${esc(download.href)}">${uiIcon('119-baixar.png')} Baixar original</a>
          <a class="btn" href="${esc(editor.href)}" target="_blank" rel="noopener noreferrer">
            ${uiIcon('ui-mover-para.png')} Abrir em nova aba
          </a>
        </div>
      </header>
      ${direct ? '<p class="office-note">As alterações ficam no editor. Exporte uma cópia para enviar ao PHPFileMan.</p>' :
        '<p class="office-note">Baixe o original e selecione a cópia no ZIZIYI. Depois de editar, exporte o documento e envie a cópia pelo PHPFileMan.</p>'}
      <iframe title="ZIZIYI Office" src="${esc(editor.href)}" referrerpolicy="no-referrer" allowfullscreen></iframe>
    </section>`, () => false, 'Fechar');
  if (!opened) return;
  const close = $('#modalBody').querySelector('[data-office-close]');
  close.onclick = closeModal;
  close.focus();
}
