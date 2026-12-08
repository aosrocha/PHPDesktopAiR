const codeLanguages = {
  php: ['php', 'PHP'], phtml: ['php', 'PHP'],
  html: ['html', 'HTML'], htm: ['html', 'HTML'], xml: ['xml', 'XML'], svg: ['xml', 'SVG'],
  css: ['css', 'CSS'], scss: ['scss', 'SCSS'], less: ['less', 'Less'],
  js: ['javascript', 'JavaScript'], mjs: ['javascript', 'JavaScript'], cjs: ['javascript', 'JavaScript'],
  jsx: ['javascript', 'JSX'], ts: ['typescript', 'TypeScript'], tsx: ['typescript', 'TSX'],
  json: ['json', 'JSON'], sql: ['sql', 'SQL'], yml: ['yaml', 'YAML'], yaml: ['yaml', 'YAML'],
  sh: ['shell', 'Shell'], bash: ['shell', 'Shell'], py: ['python', 'Python'],
  md: ['markdown', 'Markdown'], ini: ['ini', 'INI'],
  txt: ['plaintext', 'Texto'], text: ['plaintext', 'Texto'], log: ['plaintext', 'Log'],
  csv: ['plaintext', 'CSV'], tsv: ['plaintext', 'TSV'], conf: ['ini', 'Configuração'],
  cfg: ['ini', 'Configuração'], toml: ['ini', 'TOML'], env: ['ini', 'Variáveis'],
  bat: ['bat', 'Batch'], cmd: ['bat', 'Batch'], ps1: ['powershell', 'PowerShell'],
  srt: ['plaintext', 'Legenda'], vtt: ['plaintext', 'Legenda'], rtf: ['plaintext', 'RTF'],
  jsonc: ['json', 'JSONC'], markdown: ['markdown', 'Markdown'], rst: ['restructuredtext', 'reStructuredText'],
  c: ['cpp', 'C'], h: ['cpp', 'C'], cpp: ['cpp', 'C++'], cs: ['csharp', 'C#'], java: ['java', 'Java'],
  rb: ['ruby', 'Ruby'], go: ['go', 'Go'], rs: ['rust', 'Rust'], lua: ['lua', 'Lua']
};
const monacoPath = new URL('../vendor/monaco-0.55.1/vs/', document.currentScript.src);
let monacoPromise;
let codeOpenRequest = 0;
let activeFileEditor = null;

function loadMonaco() {
  if (!monacoPromise) {
    monacoPromise = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = new URL('loader.js', monacoPath).href;
      script.onerror = () => {
        script.remove();
        reject(new Error('Monaco indisponível. Execute scripts\\instalar-monaco.cmd na pasta do PHPFileMan.'));
      };
      script.onload = () => {
        window.require.config({
          paths: { vs: monacoPath.href.slice(0, -1) },
          waitSeconds: 20
        });
        window.require(['vs/editor/editor.main'], resolve, () => {
          reject(new Error('Não foi possível carregar o Monaco. Confira a instalação em public/vendor.'));
        });
      };
      document.head.append(script);
    }).catch(error => {
      monacoPromise = null;
      throw error;
    });
  }
  return monacoPromise;
}

function codeLanguage(name, mime = '') {
  const extension = /\.([^.]+)$/.exec(name)?.[1].toLowerCase();
  if (Object.hasOwn(codeLanguages, extension)) return codeLanguages[extension];
  if (/^Dockerfile(?:\.|$)/i.test(name)) return ['dockerfile', 'Dockerfile'];
  if (/^(?:Makefile|README|LICENSE|COPYING|CHANGELOG|AUTHORS|NOTICE|\.gitignore|\.gitattributes|\.editorconfig|\.htaccess|\.env(?:\..+)?)$/i.test(name) ||
      (typeof mime === 'string' && mime.startsWith('text/'))) return ['plaintext', 'Texto'];
  return null;
}

function codeTextFormat(content) {
  const bom = content.startsWith('\uFEFF') ? '\uFEFF' : '';
  const source = content.slice(bom.length);
  const endings = [...new Set(source.match(/\r\n|\r|\n/g))];
  return { bom, ending: endings[0] || '\n', mixed: endings.length > 1, text: source.replace(/\r\n?/g, '\n') };
}

function openPlainTextEditor(item, file) {
  const format = codeTextFormat(file.content);
  const writable = file.writable && !format.mixed;
  let original = format.text;
  let hash = file.hash;
  let input;
  const opened = openModal(item.name, `
    <textarea id="plainTextEditor" aria-label="Texto do arquivo" spellcheck="false" ${writable ? '' : 'readonly'}></textarea>
  `, async () => {
    if (!writable) return false;
    const edited = input.value;
    if (edited === original) return true;
    const save = $('#modalOk');
    save.disabled = true;
    try {
      const content = format.bom + edited.replace(/\n/g, format.ending);
      const result = await api('writeCode', { method: 'POST', data: { path: item.vpath, content, hash } });
      original = edited;
      hash = result.hash;
      toast('Arquivo salvo.');
      return true;
    } finally {
      save.disabled = false;
    }
  }, writable ? 'Salvar' : 'Fechar');
  if (!opened) return;
  input = $('#plainTextEditor');
  input.value = original;
  activeFileEditor = {
    close: () => !$('#modalOk').disabled &&
      (input.value === original || confirm('Descartar as alterações no texto?'))
  };
}

async function openCodeEditor(item) {
  const request = ++codeOpenRequest;
  const [language, label] = codeLanguage(item.name, item.mime || item.mimeType);
  const [monaco, file] = await Promise.all([
    language === 'plaintext' ? loadMonaco().catch(() => null) : loadMonaco(),
    fetchJson(`?action=readCode${csvFile(item) ? '&legacyCsv=1' : ''}&path=${encodeURIComponent(item.vpath)}`)
  ]);
  if (request !== codeOpenRequest) return;
  if (!monaco) {
    openPlainTextEditor(item, file);
    return;
  }
  const format = codeTextFormat(file.content);
  const writable = file.writable && !format.mixed;
  let original = format.text;
  let hash = file.hash;
  let model;
  let editor;
  let baseline;
  let comparison;
  const previousFocus = document.activeElement;
  const opened = openModal(item.name, `
    <section class="code-editor" role="dialog" aria-modal="true" aria-labelledby="codeFilename">
      <header class="code-tools">
        <button type="button" class="btn code-back" id="codeBack" title="Voltar aos arquivos" aria-label="Voltar aos arquivos">
          ${uiIcon('ui-voltar.png')}
        </button>
        <h2 class="code-filename" id="codeFilename" title="${esc(item.name)}">${fileIcon(item.name)}<span>${esc(item.name)}</span></h2>
        <div class="code-actions" role="group" aria-label="Ferramentas do editor">
          <button type="button" class="btn code-search" title="Buscar (Ctrl+F)" aria-label="Buscar no código" data-code-action="actions.find">
            ${uiIcon('120-procurar.png')}
          </button>
          ${writable ? `<button type="button" class="btn" id="codeReview" aria-pressed="false" title="Revisar alterações">
            ${uiIcon('ui-copiar.png')}<span>Comparar</span>
          </button>` : ''}
          <details class="toolbar-menu code-menu">
            <summary class="btn">${uiIcon('112-lapis.png')}<span>Ações</span></summary>
            <div class="toolbar-menu-items">
              <button type="button" class="btn" data-code-action="editor.action.gotoLine">${uiIcon('ui-mover-para.png')} Ir para linha</button>
              ${writable ? `<button type="button" class="btn" data-code-action="editor.action.indentLines">${uiIcon('ui-mover-para.png')} Indentar</button>
              <button type="button" class="btn" data-code-action="editor.action.outdentLines">${uiIcon('ui-voltar.png')} Recuar</button>` : ''}
              ${language === 'json' ? `<button type="button" class="btn" id="codeValidate">${uiIcon('ui-propriedades.png')} Validar JSON</button>` : ''}
            </div>
          </details>
          ${writable ? `<button type="button" class="btn primary" id="codeSave" title="Salvar (Ctrl+S)">
            ${uiIcon('129-arquivo.png')}<span>Salvar</span>
          </button>` : ''}
        </div>
      </header>
      <div class="code-workspace">
        <div class="code-monaco"></div>
        <div class="code-monaco code-comparison" hidden></div>
      </div>
      <footer class="code-info">
        <p role="status" class="code-status">${format.mixed ? 'O arquivo usa finais de linha misturados.' : writable ? 'Ctrl+S ou ⌘S para salvar.' : ''}</p>
        <span class="code-mode">${label} · ${esc(file.encoding || 'UTF-8')} · ${writable ? 'Edição' : 'Somente leitura'}</span>
      </footer>
    </section>`, async () => {
      if (!writable) return false;
      const edited = value();
      if (edited === original) return true;
      save.disabled = saveButton.disabled = true;
      try {
        const content = format.bom + edited.replace(/\n/g, format.ending);
        const result = await api('writeCode', { method: 'POST', data: { path: item.vpath, content, hash } });
        original = edited;
        hash = result.hash;
        baseline?.setValue(original);
        status.textContent = value() === original ? 'Arquivo salvo.' : 'Arquivo salvo. Há novas alterações.';
        return true;
      } finally {
        save.disabled = saveButton.disabled = false;
      }
    }, writable ? 'Salvar' : 'Fechar');
  if (!opened) return;

  const panel = $('#modalBody').querySelector('.code-editor');
  const host = panel.querySelector('.code-monaco');
  const compareHost = panel.querySelector('.code-comparison');
  const status = panel.querySelector('.code-status');
  const save = $('#modalOk');
  const saveButton = $('#codeSave');
  const menu = panel.querySelector('.code-menu');
  const summary = menu.querySelector('summary');
  const value = () => model.getValue(monaco.editor.EndOfLinePreference.LF);
  const options = {
    theme: 'vs-dark', automaticLayout: true, minimap: { enabled: false },
    padding: { top: 10, bottom: 28 }, scrollBeyondLastLine: false,
    scrollbar: { horizontal: 'auto', vertical: 'auto', horizontalScrollbarSize: 12 },
    links: false, fontSize: 14
  };
  function dispose() {
    comparison?.dispose();
    editor?.dispose();
    baseline?.dispose();
    model?.dispose();
  }
  try {
    model = monaco.editor.createModel(original, language,
      monaco.Uri.from({ scheme: 'inmemory', path: `/${request}/${item.name}` }));
    editor = monaco.editor.create(host, { ...options, model, readOnly: !writable, ariaLabel: 'Código-fonte' });
  } catch (error) {
    dispose();
    closeModal();
    throw error;
  }
  model.onDidChangeContent(() => {
    status.textContent = value() === original ? '' : 'Alterações pendentes.';
  });
  const modal = $('#modal');
  const background = [...modal.parentElement.children].filter(element =>
    element !== modal && element.id !== 'toast' && !element.inert);
  for (const element of background) element.inert = true;
  $('#codeBack').onclick = closeModal;
  if (writable) {
    saveButton.onclick = () => save.click();
    editor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, () => save.click());
  }
  for (const button of panel.querySelectorAll('[data-code-action]')) {
    button.onclick = () => {
      menu.open = false;
      editor.focus();
      editor.getAction(button.dataset.codeAction)?.run();
    };
  }
  panel.addEventListener('pointerdown', event => {
    if (!menu.contains(event.target)) menu.open = false;
  });
  menu.addEventListener('focusout', event => {
    if (event.relatedTarget && !menu.contains(event.relatedTarget)) menu.open = false;
  });
  menu.addEventListener('keydown', event => {
    if (event.key === 'Escape' && menu.open) {
      event.preventDefault();
      menu.open = false;
      summary.focus();
    }
  });
  $('#codeValidate')?.addEventListener('click', () => {
    menu.open = false;
    editor.focus();
    try {
      JSON.parse(value());
      status.textContent = 'JSON válido.';
    } catch {
      status.textContent = 'JSON inválido. Confira as marcações no editor.';
    }
  });
  const review = $('#codeReview');
  if (review) review.onclick = () => {
    const show = compareHost.hidden;
    compareHost.hidden = !show;
    host.hidden = show;
    review.setAttribute('aria-pressed', String(show));
    review.querySelector('span').textContent = show ? 'Editar' : 'Comparar';
    review.title = show ? 'Voltar ao editor' : 'Revisar alterações';
    menu.open = false;
    menu.hidden = show;
    for (const button of panel.querySelectorAll('[data-code-action]')) button.disabled = show;
    if (show) {
      if (!comparison) {
        baseline = monaco.editor.createModel(original, language);
        comparison = monaco.editor.createDiffEditor(compareHost, {
          ...options, readOnly: true, originalEditable: false,
          originalAriaLabel: 'Versão salva', modifiedAriaLabel: 'Versão editada'
        });
        comparison.setModel({ original: baseline, modified: model });
        comparison.getModifiedEditor().addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, () => save.click());
      }
      comparison.layout();
      comparison.getModifiedEditor().focus();
      status.textContent = value() === original ? 'Nenhuma alteração pendente.' : 'Comparação entre a versão salva e a versão editada.';
    } else {
      editor.layout();
      editor.focus();
    }
  };
  activeFileEditor = {
    close() {
      if (save.disabled) return false;
      if (value() !== original && !confirm('Descartar as alterações no código?')) return false;
      dispose();
      for (const element of background) element.inert = false;
      queueMicrotask(() => {
        if (modal.classList.contains('hidden')) previousFocus?.focus({ preventScroll: true });
      });
      return true;
    }
  };
  editor.focus();
}
