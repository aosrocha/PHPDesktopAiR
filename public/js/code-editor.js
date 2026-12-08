const codeLanguages = {
  php: ['php', 'PHP'], phtml: ['php', 'PHP'],
  html: ['html', 'HTML'], htm: ['html', 'HTML'], xml: ['xml', 'XML'], svg: ['xml', 'SVG'],
  css: ['css', 'CSS'], scss: ['scss', 'SCSS'], less: ['less', 'Less'],
  js: ['javascript', 'JavaScript'], mjs: ['javascript', 'JavaScript'], cjs: ['javascript', 'JavaScript'],
  jsx: ['javascript', 'JSX'], ts: ['typescript', 'TypeScript'], tsx: ['typescript', 'TSX'],
  json: ['json', 'JSON'], sql: ['sql', 'SQL'], yml: ['yaml', 'YAML'], yaml: ['yaml', 'YAML'],
  sh: ['shell', 'Shell'], bash: ['shell', 'Shell'], py: ['python', 'Python'],
  md: ['markdown', 'Markdown'], ini: ['ini', 'INI']
};
const monacoPath = new URL('../vendor/monaco-0.55.1/vs/', document.currentScript.src);
let monacoPromise;
let codeOpenRequest = 0;
let activeCodeEditor = null;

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

function codeLanguage(name) {
  const extension = /\.([^.]+)$/.exec(name)?.[1].toLowerCase();
  return Object.hasOwn(codeLanguages, extension) ? codeLanguages[extension] : null;
}

function codeTextFormat(content) {
  const bom = content.startsWith('\uFEFF') ? '\uFEFF' : '';
  const source = content.slice(bom.length);
  const endings = [...new Set(source.match(/\r\n|\r|\n/g))];
  return { bom, ending: endings[0] || '\n', mixed: endings.length > 1, text: source.replace(/\r\n?/g, '\n') };
}

async function openCodeEditor(item) {
  const request = ++codeOpenRequest;
  const [language, label] = codeLanguage(item.name);
  const [monaco, file] = await Promise.all([
    loadMonaco(), fetchJson(`?action=readCode&path=${encodeURIComponent(item.vpath)}`)
  ]);
  if (request !== codeOpenRequest) return;
  const format = codeTextFormat(file.content);
  const writable = file.writable && !format.mixed;
  let original = format.text;
  let hash = file.hash;
  let model;
  let editor;
  let baseline;
  let comparison;
  const opened = openModal(item.name, `
    <section class="code-editor">
      <div class="code-tools" role="group" aria-label="Ferramentas do editor">
        <span>${label} · UTF-8 · ${writable ? 'Edição' : 'Somente leitura'}</span>
        <button type="button" class="btn" data-code-action="actions.find">Buscar</button>
        <button type="button" class="btn" data-code-action="editor.action.gotoLine">Ir para linha</button>
        ${writable ? `<button type="button" class="btn" data-code-action="editor.action.indentLines">Indentar</button>
        <button type="button" class="btn" data-code-action="editor.action.outdentLines">Recuar</button>
        <button type="button" class="btn" id="codeReview" aria-pressed="false">Revisar alterações</button>` : ''}
        ${language === 'json' ? '<button type="button" class="btn" id="codeValidate">Validar JSON</button>' : ''}
      </div>
      <div class="code-workspace">
        <div class="code-monaco"></div>
        <div class="code-monaco code-comparison" hidden></div>
      </div>
      <p role="status" class="code-status">${format.mixed ? 'O arquivo usa finais de linha misturados.' : writable ? 'Ctrl+S ou ⌘S para salvar.' : ''}</p>
    </section>`, async () => {
      if (!writable) return false;
      const edited = value();
      if (edited === original) return true;
      const save = $('#modalOk');
      save.disabled = true;
      try {
        const content = format.bom + edited.replace(/\n/g, format.ending);
        const result = await api('writeCode', { method: 'POST', data: { path: item.vpath, content, hash } });
        original = edited;
        hash = result.hash;
        baseline?.setValue(original);
        status.textContent = value() === original ? 'Arquivo salvo.' : 'Arquivo salvo. Há novas alterações.';
        return true;
      } finally {
        save.disabled = false;
      }
    }, writable ? 'Salvar' : 'Fechar');
  if (!opened) return;

  const panel = $('#modalBody').querySelector('.code-editor');
  const host = panel.querySelector('.code-monaco');
  const compareHost = panel.querySelector('.code-comparison');
  const status = panel.querySelector('.code-status');
  const save = $('#modalOk');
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
  if (writable) {
    editor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, () => save.click());
  }
  for (const button of panel.querySelectorAll('[data-code-action]')) {
    button.onclick = () => {
      editor.focus();
      editor.getAction(button.dataset.codeAction)?.run();
    };
  }
  $('#codeValidate')?.addEventListener('click', () => {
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
    review.textContent = show ? 'Voltar ao editor' : 'Revisar alterações';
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
  activeCodeEditor = {
    close() {
      if (save.disabled) return false;
      if (value() !== original && !confirm('Descartar as alterações no código?')) return false;
      dispose();
      return true;
    }
  };
  editor.focus();
}
