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
let noteDraftId = 0;

function loadMonaco() {
  if (!monacoPromise) {
    monacoPromise = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = new URL('loader.js', monacoPath).href;
      script.onerror = () => {
        script.remove();
        reject(new Error('Monaco indisponível. Execute scripts\\instalar-monaco.cmd na pasta do PHPDesktopAiR.'));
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

async function openCodeEditor(item, forceNotepad = false) {
  const newNote = !item;
  if (newNote) item = {name:'Nova nota.txt',vpath:''};
  const mode = codeLanguage(item.name,item.mime || item.mimeType);
  const notepad = newNote || forceNotepad || mode?.[0] === 'plaintext';
  if (!mode && !notepad) throw new Error('Tipo de texto não reconhecido.');
  if (!appAvailable('code')) return;
  const key = 'code:' + (newNote ? 'draft:' + ++noteDraftId : item.vpath);
  const existing = fileWindows.get(key);
  if (existing) {
    showFileWindow(existing);
    return;
  }
  checkFileWindowLimit();
  const request = ++codeOpenRequest;
  const [language, label] = notepad ? ['plaintext','Texto'] : mode;
  const [monaco, file] = await Promise.all([
    notepad ? null : loadMonaco(),
    newNote ? {content:'',hash:'',writable:true} :
      fetchJson(`?action=readCode${csvFile(item) ? '&legacyCsv=1' : ''}&path=${encodeURIComponent(item.vpath)}`)
  ]);
  if (request !== codeOpenRequest) return;
  checkFileWindowLimit();
  const format = codeTextFormat(file.content);
  const writable = file.writable && !format.mixed;
  let original = format.text;
  let hash = file.hash;
  let filePath = item.vpath;
  let model;
  let editor;
  let baseline;
  let comparison;
  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document code-editor' + (notepad ? ' notepad' : '');
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-modal', 'true');
  panel.setAttribute('aria-label', item.name);
  const monacoTools = monaco ? `
          <button type="button" class="btn code-search" title="Buscar (Ctrl+F)" aria-label="Buscar no código" data-code-action="actions.find">
            ${uiIcon('120-procurar.png')}
          </button>
          ${writable ? `<button type="button" class="btn" data-code-review aria-pressed="false" title="Revisar alterações">
            ${uiIcon('ui-copiar.png')}<span>Comparar</span>
          </button>` : ''}
          <details class="toolbar-menu code-menu">
            <summary class="btn">${uiIcon('112-lapis.png')}<span>Ações</span></summary>
            <div class="toolbar-menu-items">
              <button type="button" class="btn" data-code-action="editor.action.gotoLine">${uiIcon('ui-mover-para.png')} Ir para linha</button>
              ${writable ? `<button type="button" class="btn" data-code-action="editor.action.indentLines">${uiIcon('ui-mover-para.png')} Indentar</button>
              <button type="button" class="btn" data-code-action="editor.action.outdentLines">${uiIcon('ui-voltar.png')} Recuar</button>` : ''}
              ${language === 'json' ? `<button type="button" class="btn" data-code-validate>${uiIcon('ui-propriedades.png')} Validar JSON</button>` : ''}
            </div>
          </details>
  ` : '';
  panel.innerHTML = `
      <header class="code-tools">
        <h2 class="code-filename" title="${esc(item.name)}">${fileIcon(item.name)}<span data-note-title>${esc(notepad ? 'Bloco de Notas · ' + item.name : item.name)}</span></h2>
        <div class="code-actions" role="group" aria-label="Ferramentas do editor">
          ${monacoTools}
          ${writable ? `<button type="button" class="btn primary" data-code-save title="Salvar (Ctrl+S)">
            ${uiIcon('129-arquivo.png')}<span>Salvar</span>
          </button>` : ''}
          <button class="btn office-window-button" type="button" data-window-minimize title="Minimizar" aria-label="Minimizar">−</button>
          <button class="btn office-window-button office-expand" type="button" data-window-fullscreen title="Tela cheia" aria-label="Tela cheia" aria-pressed="false"><span aria-hidden="true"></span></button>
          <button class="btn office-window-button office-close" type="button" data-window-close title="Fechar editor" aria-label="Fechar editor">×</button>
        </div>
      </header>
      <div class="code-workspace">
        ${monaco ? '<div class="code-monaco"></div><div class="code-monaco code-comparison" hidden></div>' :
          `<textarea class="code-plain" aria-label="Texto do arquivo" spellcheck="false" ${writable ? '' : 'readonly'}></textarea>`}
      </div>
      <footer class="code-info">
        <p role="status" class="code-status">${format.mixed ? 'O arquivo usa finais de linha misturados.' : writable ? 'Ctrl+S ou ⌘S para salvar.' : ''}</p>
        <span class="code-mode">${label} · ${esc(file.encoding || 'UTF-8')} · ${writable ? 'Edição' : 'Somente leitura'}</span>
      </footer>
  `;

  const input = panel.querySelector('.code-plain');
  const host = panel.querySelector('.code-monaco');
  const compareHost = panel.querySelector('.code-comparison');
  const status = panel.querySelector('.code-status');
  const saveButton = panel.querySelector('[data-code-save]');
  const menu = panel.querySelector('.code-menu');
  const summary = menu?.querySelector('summary');
  const value = () => model ? model.getValue(monaco.editor.EndOfLinePreference.LF) : input.value;
  const windowState = registerFileWindow(key, item, panel);

  function updateDirty(dirty) {
    windowState.dirty = dirty;
    windowState.task.classList.toggle('office-task-dirty', dirty);
    windowState.task.title = `Restaurar ${item.name}${dirty ? ' · Alterações pendentes' : ''}`;
  }
  windowState.save = async (copy = false) => {
    if (!writable || windowState.saving) return;
    const edited = value();
    if (filePath && !copy && edited === original) {
      updateDirty(false);
      return;
    }
    windowState.saving = saveButton.disabled = true;
    try {
      const content = format.bom + edited.replace(/\n/g, format.ending);
      if (!filePath) {
        const target = await chooseFileDestination(item.name,'txt','code',true);
        if (!target) throw new Error('Salvamento cancelado.');
        const result = await api('createTextNote',{method:'POST',data:{...target,content}});
        if (!copy) {
          filePath = result.path;
          hash = result.hash;
          original = edited;
          item.name = target.name;
          fileWindows.delete(windowState.key);
          windowState.key = 'code:' + filePath;
          fileWindows.set(windowState.key,windowState);
          windowState.name = item.name;
          windowState.task.querySelector('span').textContent = item.name;
          panel.querySelector('[data-note-title]').textContent = 'Bloco de Notas · ' + item.name;
          panel.setAttribute('aria-label',item.name);
        }
        updateDirty(copy ? false : value() !== edited);
        status.textContent = copy ? 'Cópia salva.' : 'Nota salva.';
        refreshAll();
        return;
      }
      const result = await api(copy ? 'writeCodeCopy' : 'writeCode', {
        method: 'POST', data: { path:filePath, content, hash }
      });
      if (!copy) {
        original = edited;
        hash = result.hash;
        baseline?.setValue(original);
      }
      updateDirty(value() !== edited);
      status.textContent = copy ? `Cópia salva: ${result.copyName}` : 'Arquivo salvo.';
      toast(status.textContent);
      if (copy) refreshAll();
    } finally {
      windowState.saving = saveButton.disabled = false;
    }
  };
  const changed = () => {
    updateDirty(value() !== original);
    status.textContent = windowState.dirty ? 'Alterações pendentes.' : '';
  };
  const save = () => windowState.save().catch(error => {
    status.textContent = error.message;
    toast(error.message, true);
  });
  if (saveButton) saveButton.onclick = save;
  if (input) {
    input.value = original;
    input.oninput = changed;
    input.onkeydown = event => {
      if (writable && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
        event.preventDefault();
        save();
      }
    };
    windowState.onShow = () => input.focus();
    if (!panel.hidden) input.focus();
    return;
  }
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
    removeFileWindow(windowState);
    throw error;
  }
  windowState.onClose = dispose;
  model.onDidChangeContent(changed);
  if (writable) editor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, save);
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
  panel.querySelector('[data-code-validate]')?.addEventListener('click', () => {
    menu.open = false;
    editor.focus();
    try {
      JSON.parse(value());
      status.textContent = 'JSON válido.';
    } catch {
      status.textContent = 'JSON inválido. Confira as marcações no editor.';
    }
  });
  const review = panel.querySelector('[data-code-review]');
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
        comparison.getModifiedEditor().addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, save);
      }
      comparison.layout();
      comparison.getModifiedEditor().focus();
      status.textContent = value() === original ? 'Nenhuma alteração pendente.' : 'Comparação entre a versão salva e a versão editada.';
    } else {
      editor.layout();
      editor.focus();
    }
  };
  let viewState;
  const visibleEditor = () => compareHost.hidden ? editor : comparison;
  windowState.onHide = () => {
    menu.open = false;
    viewState = visibleEditor().saveViewState();
  };
  windowState.onShow = () => {
    const visible = visibleEditor();
    visible.layout();
    if (viewState) visible.restoreViewState(viewState);
    if (compareHost.hidden) editor.focus();
    else comparison.getModifiedEditor().focus();
  };
  if (!panel.hidden) windowState.onShow();
}
