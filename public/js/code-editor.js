const codeLanguages = {
  php: ['php-template', 'PHP'], phtml: ['php-template', 'PHP'],
  html: ['xml', 'HTML'], htm: ['xml', 'HTML'], xml: ['xml', 'XML'], svg: ['xml', 'SVG'],
  css: ['css', 'CSS'], scss: ['scss', 'SCSS'], less: ['less', 'Less'],
  js: ['javascript', 'JavaScript'], mjs: ['javascript', 'JavaScript'], cjs: ['javascript', 'JavaScript'],
  jsx: ['javascript', 'JSX'], ts: ['typescript', 'TypeScript'], tsx: ['typescript', 'TSX'],
  json: ['json', 'JSON'], sql: ['sql', 'SQL'], yml: ['yaml', 'YAML'], yaml: ['yaml', 'YAML'],
  sh: ['bash', 'Shell'], bash: ['bash', 'Shell'], py: ['python', 'Python'],
  md: ['markdown', 'Markdown'], ini: ['ini', 'INI']
};
const codeWorkerUrl = new URL('code-highlight-worker.js', document.currentScript.src);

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

function codeIndentSelection(source, start, end, reverse) {
  const first = start === 0 ? 0 : source.lastIndexOf('\n', start - 1) + 1;
  const lastBreak = source.indexOf('\n', end > start && source[end - 1] === '\n' ? end - 1 : end);
  const last = lastBreak < 0 ? source.length : lastBreak;
  const block = source.slice(first, last);
  const replacement = block.split('\n').map(line =>
    reverse ? line.replace(/^(?: {1,4}|\t)/, '') : '    ' + line
  ).join('\n');
  return { first, last, block, replacement };
}

function codeChangedRegion(before, after) {
  const previous = before.split('\n');
  const current = after.split('\n');
  let first = 0;
  while (first < previous.length && first < current.length && previous[first] === current[first]) first++;
  let oldEnd = previous.length;
  let newEnd = current.length;
  while (oldEnd > first && newEnd > first && previous[oldEnd - 1] === current[newEnd - 1]) {
    oldEnd--;
    newEnd--;
  }
  return { line: first + 1, before: previous.slice(first, oldEnd), after: current.slice(first, newEnd) };
}

let activeCodeEditor = null;

async function openCodeEditor(item) {
  const language = codeLanguage(item.name);
  const file = await fetchJson(`?action=readCode&path=${encodeURIComponent(item.vpath)}`);
  const format = codeTextFormat(file.content);
  // The browser normalizes line endings in a textarea. Keep mixed files read-only to preserve them.
  const writable = file.writable && !format.mixed;
  let original = format.text;
  let hash = file.hash;
  const opened = openModal(item.name, `
    <section class="code-editor">
      <div class="code-tools">
        <span>${language[1]} · UTF-8 · ${writable ? 'Edição' : 'Somente leitura'}</span>
        <input type="text" id="codeSearch" aria-label="Buscar no código" placeholder="Buscar no código">
        <button type="button" class="btn" id="codeFind">Buscar próximo</button>
        <input type="text" inputmode="numeric" id="codeLine" aria-label="Número da linha" placeholder="Linha">
        <button type="button" class="btn" id="codeGo">Ir para linha</button>
        ${writable ? `<button type="button" class="btn" id="codeIndent">Indentar</button>
        <button type="button" class="btn" id="codeOutdent">Recuar</button>
        <button type="button" class="btn" id="codeReview" aria-expanded="false">Revisar alterações</button>` : ''}
        ${language[0] === 'json' ? '<button type="button" class="btn" id="codeValidate">Validar JSON</button>' : ''}
      </div>
      <div class="code-surface">
        <pre class="code-lines" aria-hidden="true"><span></span></pre>
        <div class="code-source">
          <pre class="code-highlight" aria-hidden="true"><code></code></pre>
          <textarea aria-label="Código-fonte" wrap="off" spellcheck="false" autocapitalize="off"
            autocomplete="off" ${writable ? '' : 'readonly'}></textarea>
        </div>
      </div>
      ${writable ? `<section class="code-review" hidden aria-label="Comparação das alterações">
        <p class="code-review-summary"></p>
        <div class="code-review-columns">
          <section><h4>Versão salva</h4><pre tabindex="0"></pre></section>
          <section><h4>Versão editada</h4><pre tabindex="0"></pre></section>
        </div>
      </section>` : ''}
      <p role="status" class="code-status">${format.mixed && file.writable ? 'O arquivo usa finais de linha misturados.' : writable ? 'Ctrl+S ou ⌘S para salvar.' : ''}</p>
    </section>`, async () => {
      if (!writable) return false;
      const edited = editor.value;
      if (edited === original) return true;
      const save = $('#modalOk');
      save.disabled = true;
      try {
        const content = format.bom + edited.replace(/\n/g, format.ending);
        const result = await api('writeCode', { method: 'POST', data: { path: item.vpath, content, hash } });
        original = edited;
        hash = result.hash;
        updateReview();
        status.textContent = editor.value === original ? 'Arquivo salvo.' : 'Arquivo salvo. Há novas alterações.';
        return true;
      } finally {
        save.disabled = false;
      }
    }, writable ? 'Salvar' : 'Fechar');
  if (!opened) return;
  const panel = $('#modalBody').querySelector('.code-editor');
  const editor = panel.querySelector('textarea');
  const gutter = panel.querySelector('.code-lines');
  const preview = panel.querySelector('.code-highlight');
  const code = preview.querySelector('code');
  const status = panel.querySelector('.code-status');
  const search = $('#codeSearch');
  const goTo = $('#codeLine');
  const review = panel.querySelector('.code-review');
  const reviewButton = $('#codeReview');
  const updateReview = () => {
    if (!review || review.hidden) return;
    const change = codeChangedRegion(original, editor.value);
    const changed = original !== editor.value;
    review.querySelector('.code-review-summary').textContent = changed
      ? `Trecho alterado a partir da linha ${change.line}.` : 'Nenhuma alteração pendente.';
    review.querySelector('.code-review-columns').hidden = !changed;
    const [before, after] = review.querySelectorAll('pre');
    before.textContent = change.before.length ? change.before.join('\n') : 'Nenhuma linha.';
    after.textContent = change.after.length ? change.after.join('\n') : 'Nenhuma linha.';
  };
  let worker;
  try { worker = new Worker(codeWorkerUrl); } catch { /* Plain text remains available. */ }
  let timer;
  let revision = 0;
  let lines = 0;
  const syncScroll = () => {
    preview.style.width = `${editor.clientWidth}px`;
    preview.style.height = gutter.style.height = `${editor.clientHeight}px`;
    // Match the textarea's scroll offsets without the independent limits of a pre.
    code.style.transform = `translate(${-editor.scrollLeft}px, ${-editor.scrollTop}px)`;
    gutter.firstElementChild.style.transform = `translateY(${-editor.scrollTop}px)`;
  };
  const refresh = () => {
    const currentRevision = ++revision;
    clearTimeout(timer);
    editor.classList.remove('has-highlight');
    const source = editor.value;
    const total = source.split('\n').length;
    if (total !== lines) {
      lines = total;
      gutter.firstElementChild.textContent = lines <= 30000 ? Array.from({ length: lines }, (_, i) => i + 1).join('\n') : '';
    }
    if (worker && source.length <= 180000) {
      timer = setTimeout(() => worker.postMessage({ revision: currentRevision, source, language: language[0] }), 120);
    }
    updateReview();
    syncScroll();
  };
  if (worker) {
    worker.onmessage = ({ data }) => {
      if (data.revision !== revision || typeof data.html !== 'string') return;
      // Only Highlight.js output goes here. It escapes the source and emits token spans.
      code.innerHTML = data.html;
      code.append('\n');
      editor.classList.add('has-highlight');
      syncScroll();
    };
    worker.onerror = () => editor.classList.remove('has-highlight');
  }
  const selectLinePosition = (start, end, resetHorizontal = false) => {
    editor.focus();
    editor.setSelectionRange(start, end);
    const line = editor.value.slice(0, start).split('\n').length;
    const height = parseFloat(getComputedStyle(editor).lineHeight);
    editor.scrollTop = Math.max(0, (line - 2) * height);
    if (resetHorizontal) editor.scrollLeft = 0;
    syncScroll();
  };
  const jump = () => {
    const target = Number(goTo.value.trim());
    if (!/^\d+$/.test(goTo.value.trim()) || target < 1 || target > lines) {
      status.textContent = `Informe uma linha de 1 a ${lines}.`;
      return;
    }
    let start = 0;
    for (let line = 1; line < target; line++) start = editor.value.indexOf('\n', start) + 1;
    selectLinePosition(start, start, true);
    status.textContent = `Linha ${target}.`;
  };
  const indent = reverse => {
    const { first, last, block, replacement } = codeIndentSelection(
      editor.value, editor.selectionStart, editor.selectionEnd, reverse
    );
    editor.focus();
    if (replacement === block) return;
    editor.setSelectionRange(first, last);
    // Native insertion preserves the textarea undo history when supported.
    if (!document.execCommand('insertText', false, replacement)) {
      editor.setRangeText(replacement, first, last, 'select');
      editor.dispatchEvent(new Event('input', { bubbles: true }));
    }
    editor.setSelectionRange(first, first + replacement.length);
  };
  $('#codeGo').onclick = jump;
  if (writable) {
    $('#codeIndent').onclick = () => indent(false);
    $('#codeOutdent').onclick = () => indent(true);
    reviewButton.onclick = () => {
      review.hidden = !review.hidden;
      reviewButton.setAttribute('aria-expanded', String(!review.hidden));
      updateReview();
    };
  }
  const find = () => {
    const term = search.value;
    if (!term) return search.focus();
    const next = editor.value.indexOf(term, editor.selectionEnd);
    const index = next < 0 ? editor.value.indexOf(term) : next;
    if (index < 0) {
      status.textContent = 'Texto não encontrado.';
      return;
    }
    selectLinePosition(index, index + term.length);
    status.textContent = 'Ocorrência selecionada.';
  };
  $('#codeFind').onclick = find;
  $('#codeValidate')?.addEventListener('click', () => {
    try {
      JSON.parse(editor.value);
      status.textContent = 'JSON válido.';
    } catch {
      status.textContent = 'JSON inválido. Confira aspas, vírgulas e delimitadores.';
    }
  });
  panel.onkeydown = event => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      if (writable) $('#modalOk').click();
    } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f') {
      event.preventDefault();
      search.focus();
      search.select();
    } else if (event.key === 'Enter' && (event.target === search || event.target === goTo)) {
      event.preventDefault();
      if (event.target === goTo) jump();
      else find();
    }
  };
  editor.value = original;
  editor.oninput = () => {
    status.textContent = editor.value === original ? '' : 'Alterações pendentes.';
    refresh();
  };
  editor.onscroll = syncScroll;
  const resize = new ResizeObserver(syncScroll);
  resize.observe(editor);
  refresh();
  editor.focus();
  activeCodeEditor = {
    close() {
      if ($('#modalOk').disabled) return false;
      if (editor.value !== original && !confirm('Descartar as alterações no código?')) return false;
      clearTimeout(timer);
      worker?.terminate();
      resize.disconnect();
      return true;
    }
  };
}
