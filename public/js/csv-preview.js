const csvSeparators = [
  [',', 'Vírgula'], [';', 'Ponto e vírgula'], ['\t', 'Tabulação'], ['|', 'Barra vertical']
];

function csvFile(item) {
  return !item.isDir && item.canDownload !== false && /\.(csv|tsv)$/i.test(item.name);
}

function parseCsv(content, separator, maxRows = Infinity) {
  const rows = [];
  let row = [];
  let field = '';
  let quoted = false;
  const pushField = () => {
    if (row.length >= 500) throw new Error('A tabela excede 500 colunas. Use Abrir como texto.');
    row.push(field);
    field = '';
  };
  for (let i = 0; i < content.length; i++) {
    const char = content[i];
    if (quoted) {
      if (char === '"' && content[i + 1] === '"') {
        field += '"';
        i++;
      } else if (char === '"') quoted = false;
      else field += char;
    } else if (char === '"' && field === '') quoted = true;
    else if (char === separator) pushField();
    else if (char === '\r' || char === '\n') {
      if (char === '\r' && content[i + 1] === '\n') i++;
      pushField();
      rows.push(row);
      if (rows.length === maxRows) return rows;
      row = [];
    } else field += char;
  }
  if (quoted) throw new Error('O arquivo tem um campo entre aspas sem fechamento. Use Abrir como texto.');
  if (row.length || field || (content.length && !/[\r\n]$/.test(content))) {
    pushField();
    rows.push(row);
  }
  return rows;
}

function detectCsvSeparator(content, preferred) {
  let separator = preferred;
  let best = 0;
  for (const candidate of [preferred, ...csvSeparators.map(([value]) => value).filter(value => value !== preferred)]) {
    let rows;
    try { rows = parseCsv(content, candidate, 30).filter(row => row.length > 1 || row[0]); }
    catch { continue; }
    const counts = new Map();
    for (const row of rows) {
      if (row.length > 1) counts.set(row.length, (counts.get(row.length) || 0) + 1);
    }
    const score = Math.max(0, ...counts.values()) / Math.max(1, rows.length);
    if (score > best) {
      separator = candidate;
      best = score;
    }
  }
  return separator;
}

async function officeCsvBlob(item, separator) {
  const { content } = await fetchJson(`?action=readCode&legacyCsv=1&path=${encodeURIComponent(item.vpath)}`);
  const source = content.replace(/^\uFEFF/, '');
  const preferred = /\.tsv$/i.test(item.name) ? '\t' : ',';
  const rows = parseCsv(source, separator ?? detectCsvSeparator(source, preferred));
  const csv = rows.map(row => row.map(cell => /[",\r\n]/.test(cell) ?
    '"' + cell.replaceAll('"', '""') + '"' : cell).join(',')).join('\r\n');
  return new Blob([csv], { type: 'text/csv;charset=utf-8' });
}

async function openCsvTable(item) {
  if (!appAvailable('code')) return;
  const { content } = await fetchJson(`?action=readCode&legacyCsv=1&path=${encodeURIComponent(item.vpath)}`);
  const source = content.replace(/^\uFEFF/, '');
  const preferred = /\.tsv$/i.test(item.name) ? '\t' : ',';
  const selected = detectCsvSeparator(source, preferred);
  if (!openModal(item.name, `
    <section class="csv-preview">
      <div class="csv-controls">
        <label>Separador <select id="csvSeparator">${csvSeparators.map(([value, label], i) =>
          `<option value="${i}">${label}</option>`).join('')}</select></label>
        <button type="button" class="btn" id="csvOffice">${uiIcon('ui-propriedades.png')} Abrir no PHPDesktopAiR Office</button>
        <button type="button" class="btn" id="csvText">${uiIcon('112-lapis.png')} Abrir como texto</button>
      </div>
      <div class="csv-grid" tabindex="0" aria-label="Tabela de dados"><table></table></div>
      <div class="csv-controls">
        <button type="button" class="btn" id="csvPrev">Anterior</button>
        <button type="button" class="btn" id="csvNext">Próxima</button>
        <span id="csvStatus" role="status"></span>
      </div>
    </section>`, () => false, 'Fechar')) return;
  const separator = $('#csvSeparator');
  const table = $('#modalBody .csv-grid table');
  const status = $('#csvStatus');
  const previous = $('#csvPrev');
  const next = $('#csvNext');
  const pageSize = 40;
  let rows = [];
  let columns = 0;
  let page = 0;
  function render() {
    const start = page * pageSize;
    const end = Math.min(start + pageSize, rows.length);
    table.replaceChildren();
    previous.disabled = page === 0;
    next.disabled = end === rows.length;
    status.textContent = rows.length ? `Linhas ${start + 1}–${end} de ${rows.length}` : 'Nenhuma linha.';
    if (!rows.length) return;
    const header = table.createTHead().insertRow();
    for (let i = 0; i <= columns; i++) {
      const cell = document.createElement('th');
      cell.scope = 'col';
      cell.textContent = i ? String(i) : 'Linha';
      header.append(cell);
    }
    const body = table.createTBody();
    for (let i = start; i < end; i++) {
      const line = body.insertRow();
      const number = document.createElement('th');
      number.scope = 'row';
      number.textContent = String(i + 1);
      line.append(number);
      for (let col = 0; col < columns; col++) line.insertCell().textContent = rows[i][col] ?? '';
    }
  }
  separator.value = String(csvSeparators.findIndex(([value]) => value === selected));
  separator.onchange = () => {
    page = 0;
    try {
      rows = parseCsv(source, csvSeparators[Number(separator.value)][0]);
      columns = rows.reduce((max, row) => Math.max(max, row.length), 0);
      render();
    } catch (error) {
      rows = [];
      render();
      status.textContent = error.message;
    }
  };
  previous.onclick = () => { page--; render(); };
  next.onclick = () => { page++; render(); };
  $('#csvOffice').hidden = !applicationCanOpen(item.vpath,'office');
  $('#csvOffice').onclick = () => {
    const current = csvSeparators[Number(separator.value)][0];
    closeModal();
    openOfficeDocument(item, current).catch(error => toast(error.message, true));
  };
  $('#csvText').onclick = () => {
    closeModal();
    itemOp('viewText', item);
  };
  separator.onchange();
}
