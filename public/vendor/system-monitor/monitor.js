'use strict';

function monitorCpuPercent(previous,current) {
  if (!previous || !current) return null;
  const total = current.total - previous.total;
  const idle = current.idle - previous.idle;
  return total > 0 && idle >= 0 && idle <= total ? Math.round(1000 * (total-idle)/total)/10 : null;
}

function openSystemMonitor() {
  const key = 'app:monitor';
  if (!appAvailable('monitor')) return;
  if (fileWindows.has(key)) { showFileWindow(fileWindows.get(key)); return; }

  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document native-app system-monitor';
  panel.setAttribute('role','dialog');
  panel.setAttribute('aria-label','Monitor do Sistema');
  panel.innerHTML = `
    <header class="office-titlebar">
      <span class="office-brand"><span aria-hidden="true">▥</span><strong>Monitor do Sistema</strong></span>
      <span class="office-filename"></span>
      <button class="btn office-window-button" type="button" data-window-minimize aria-label="Minimizar">−</button>
      <button class="btn office-window-button office-expand" type="button" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
      <button class="btn office-window-button office-close" type="button" data-window-close aria-label="Fechar">×</button>
    </header>
    <main class="monitor-main">
      <div class="monitor-toolbar">
        <nav aria-label="Visões do monitor">
          <button class="btn" type="button" data-monitor-view="overview" aria-current="page">Servidor</button>
          <button class="btn" type="button" data-monitor-view="quotas">Minha cota</button>
          <button class="btn" type="button" data-monitor-view="storage" hidden>Discos e mapeamentos</button>
        </nav>
        <button data-monitor-reload class="btn" type="button">↻ Atualizar</button>
      </div>
      <form data-monitor-search class="monitor-toolbar" hidden>
        <label>Filtrar usuários <input type="search" maxlength="160" name="query"></label>
        <button class="btn" type="submit">Buscar</button>
      </form>
      <p data-monitor-status role="status"></p>
      <div data-monitor-content></div>
    </main>`;
  const find = selector => panel.querySelector(selector);
  const main = find('.monitor-main');
  const refresh = find('[data-monitor-reload]');
  const status = find('[data-monitor-status]');
  const content = find('[data-monitor-content]');
  const search = find('[data-monitor-search]');
  const quotaButton = find('[data-monitor-view=quotas]');
  const storageButton = find('[data-monitor-view=storage]');
  const views = [...panel.querySelectorAll('[data-monitor-view]')];
  let view = 'overview', page = 1, query = '', revision = 0, previousCpu, timer, busy = false, admin = false;
  const history = [];
  const number = new Intl.NumberFormat('pt-BR',{maximumFractionDigits:1});

  function node(tag,text,cssClass) {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = text;
    if (cssClass) element.className = cssClass;
    return element;
  }

  function button(label,action) {
    const element = node('button',label,'btn');
    element.type = 'button';
    element.onclick = action;
    return element;
  }

  function card(label,value,detail,percent) {
    const section = node('article',undefined,'monitor-card');
    section.append(node('h2',label),node('strong',value));
    if (Number.isFinite(percent)) {
      const meter = node('meter');
      meter.max = 100;
      meter.value = percent;
      meter.setAttribute('aria-label',label + ' em uso');
      meter.classList.toggle('monitor-alert',percent >= 90);
      section.append(meter);
    }
    if (detail) section.append(node('p',detail));
    return section;
  }

  function statusCards(metrics) {
    const grid = node('div',undefined,'monitor-cards');
    const cpu = metrics.cpu ?? monitorCpuPercent(previousCpu,metrics.cpuCounters);
    previousCpu = metrics.cpuCounters;
    const load = metrics.load ? metrics.load.map(value => number.format(value)).join(' / ') : null;
    const memory = metrics.memory;
    grid.append(
      card('Servidor',metrics.status === 'online' ? 'Operacional' : 'Degradado',
        metrics.uptime === null ? '' : 'Em operação há ' + number.format(metrics.uptime/3600) + ' h'),
      card('Processador',cpu === null ? (metrics.cpuCounters ? 'Calculando…' : 'Indisponível') : number.format(cpu) + '%',
        [metrics.cores ? metrics.cores + ' processadores lógicos' : '',load ? 'Carga de 1, 5 e 15 min · ' + load : ''].filter(Boolean).join(' · '),cpu),
      card('Memória',memory ? number.format(memory.percent) + '%' : 'Indisponível',
        memory ? fmtSize(memory.free) + ' disponíveis de ' + fmtSize(memory.total) : '',memory?.percent)
    );
    if (metrics.database) {
      grid.append(card('Banco de dados',metrics.database === 'online' ? 'Conectado' : 'Indisponível',
        [metrics.runtime?.databaseDriver,metrics.databaseMs === null ? '' : number.format(metrics.databaseMs) + ' ms na consulta de teste'].filter(Boolean).join(' · ')));
    }
    if (cpu !== null) {
      history.push(cpu);
      if (history.length > 20) history.shift();
    }
    const details = node('div',undefined,'monitor-details');
    details.append(grid);
    if (history.length) {
      const trend = node('section',undefined,'monitor-card');
      trend.append(node('h2','CPU recente'));
      const chart = node('div',undefined,'monitor-chart');
      chart.setAttribute('aria-hidden','true');
      for (const sample of history) {
        const bar = node('span');
        bar.style.setProperty('--sample',Math.max(2,Math.min(sample,100)) + '%');
        bar.title = number.format(sample) + '%';
        chart.append(bar);
      }
      trend.append(chart,node('p','Últimas ' + history.length + ' amostras desta janela'));
      details.append(trend);
    }
    if (metrics.runtime) {
      const runtime = metrics.runtime;
      const section = node('section',undefined,'monitor-card');
      section.append(node('h2','Ambiente de execução'));
      const fields = node('dl',undefined,'monitor-facts');
      const info = {
        Sistema:metrics.platform,
        PHP:runtime.php + ' · ' + runtime.sapi,
        'Servidor web':runtime.webServer || 'Indisponível',
        'Memória desta requisição':fmtSize(runtime.requestMemory),
        'Limite de memória do PHP':runtime.memoryLimit,
        'Fonte de CPU e memória':metrics.source || 'Indisponível'
      };
      if (runtime.collection) {
        info['Extensão COM'] = runtime.collection.com ? 'Disponível' : 'Indisponível';
        info['Execução de sonda externa'] = runtime.collection.process ? 'Permitida pelo PHP' : 'Desativada no PHP';
      }
      for (const [label,value] of Object.entries(info)) {
        const item = node('div');
        item.append(node('dt',label),node('dd',value));
        fields.append(item);
      }
      section.append(fields);
      details.append(section);
    }
    return details;
  }

  function table(columns) {
    const wrap = node('div',undefined,'monitor-table-wrap');
    const table = node('table');
    const row = table.createTHead().insertRow();
    for (const column of columns) {
      const cell = node('th',column);
      cell.scope = 'col';
      row.append(cell);
    }
    wrap.append(table);
    return {wrap,rows:table.createTBody()};
  }

  function quotaTable(data) {
    const {wrap,rows} = table(admin ? ['Usuário','Local','Usado','Limite','Disponível'] : ['Local','Usado','Limite','Disponível']);
    for (const user of data.users) {
      const quotas = user.quotas.length ? user.quotas : [{name:'Sem local com cota registrada'}];
      for (const quota of quotas) {
        const row = rows.insertRow();
        const hasQuota = Object.hasOwn(quota,'limitKB');
        if (admin) row.insertCell().textContent = user.username + (user.deleted ? ' · excluído' : '');
        row.insertCell().textContent = quota.name;
        row.insertCell().textContent = quota.usedKB == null ? '—' : fmtSize(quota.usedKB * 1024);
        row.insertCell().textContent = !hasQuota ? '—' : quota.limitKB === null ? 'Sem limite' : fmtSize(quota.limitKB * 1024);
        const free = row.insertCell();
        free.textContent = quota.freeKB == null ? '—' : fmtSize(quota.freeKB * 1024);
        if (Number.isFinite(quota.percent)) {
          const meter = node('meter');
          meter.max = 100;
          meter.value = quota.percent;
          meter.classList.toggle('monitor-alert',quota.percent >= 90);
          meter.setAttribute('aria-label',quota.name + ' · cota usada · ' + number.format(quota.percent) + '%');
          free.append(meter);
        }
      }
    }
    const body = node('div');
    body.append(data.users.length ? wrap : node('p','Nenhum usuário encontrado.'));
    if (admin && data.pages > 1) {
      const pager = node('nav',undefined,'monitor-toolbar monitor-pager');
      pager.setAttribute('aria-label','Paginação de usuários');
      const previous = button('‹ Anterior',() => { page = data.page-1; load(false,true); });
      const next = button('Próxima ›',() => { page = data.page+1; load(false,true); });
      previous.disabled = data.page <= 1;
      next.disabled = data.page >= data.pages;
      pager.append(previous,node('span',`Página ${data.page} de ${data.pages}`),next);
      body.append(pager);
    }
    return body;
  }

  function capacityTable(title,devices,showPath) {
    const section = node('section');
    section.append(node('h2',title));
    const {wrap,rows} = table(showPath ? ['Nome','Caminho','Tipo','Livre','Total'] : ['Volume','Tipo','Livre','Total']);
    for (const device of devices) {
      const row = rows.insertRow();
      row.insertCell().textContent = device.name;
      if (showPath) row.insertCell().textContent = device.path || '—';
      row.insertCell().textContent = device.aliasOf ? 'Alias de ' + device.aliasOf : device.type;
      row.insertCell().textContent = device.capacity ? fmtSize(device.capacity.free) : 'Indisponível';
      row.insertCell().textContent = device.capacity ? fmtSize(device.capacity.total) : '—';
    }
    section.append(devices.length ? wrap : node('p','Nenhuma entrada encontrada.'));
    return section;
  }

  function stopTimer() {
    clearTimeout(timer);
    timer = undefined;
  }

  async function load(automatic = false, focusPager = false) {
    if (automatic && (busy || panel.hidden || document.hidden)) {
      if (view === 'overview' && !panel.hidden) timer = setTimeout(() => load(true),15000);
      return;
    }
    const request = ++revision;
    stopTimer();
    busy = true;
    refresh.disabled = true;
    if (!automatic) status.textContent = 'Consultando…';
    try {
      const data = await fetchJson('?' + new URLSearchParams({action:'systemMonitor',view,page,q:query}));
      if (request !== revision) return;
      admin = data.admin;
      storageButton.hidden = !admin;
      quotaButton.textContent = admin ? 'Cotas por usuário' : 'Minhas cotas';
      search.hidden = !admin || view !== 'quotas';
      if (view === 'overview') content.replaceChildren(statusCards(data.metrics));
      else if (view === 'quotas') content.replaceChildren(quotaTable(data));
      else {
        content.replaceChildren(capacityTable('Volumes detectados',data.disks,false),
          capacityTable('Caminhos monitorados',data.custom || [],true),
          capacityTable('Mapeamentos ativos',data.mounts,true));
        if (data.platform === 'Windows') content.append(node('p','As unidades exibidas são as visíveis à conta que executa o Apache. As linhas de alias podem repetir a capacidade da unidade de origem.'));
      }
      if (focusPager) (content.querySelector('.monitor-pager button:not(:disabled)') || refresh).focus();
      status.textContent = 'Atualizado às ' + new Date().toLocaleTimeString('pt-BR');
    } catch (error) {
      if (request !== revision) return;
      status.textContent = 'Falha na consulta. ' + error.message;
    } finally {
      if (request === revision) {
        busy = false;
        refresh.disabled = false;
        if (view === 'overview' && !panel.hidden) timer = setTimeout(() => load(true),15000);
      }
    }
  }

  function selectMonitorView(entry) {
    if (!entry || entry.hidden) return;
    entry.focus({preventScroll:true});
    if (view === entry.dataset.monitorView) return;
    view = entry.dataset.monitorView;
    main.scrollTop = 0;
    for (const tab of views) {
      if (tab === entry) tab.setAttribute('aria-current','page');
      else tab.removeAttribute('aria-current');
    }
    content.replaceChildren();
    search.hidden = !admin || view !== 'quotas';
    load();
  }
  for (const entry of views) entry.onclick = () => selectMonitorView(entry);
  refresh.onclick = () => load();
  search.onsubmit = event => {
    event.preventDefault();
    query = search.elements.query.value;
    page = 1;
    load();
  };
  const state = registerFileWindow(key,{name:'Monitor do Sistema'},panel);
  state.remoteHome = true;
  state.onHide = state.onClose = () => { revision++; stopTimer(); busy = false; };
  state.onShow = () => { views.find(entry => entry.dataset.monitorView === view)?.focus(); load(); };
  function monitorKeyboard(event) {
    if (event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
    const {key,target} = event;
    const editing = target instanceof HTMLElement && target.matches('input,textarea,select,[contenteditable]');
    if (isPlayerBackKey(key) && !(editing && key === 'Backspace')) {
      event.preventDefault();
      if (event.repeat) return;
      if (view !== 'overview') selectMonitorView(views[0]);
      else find('[data-window-minimize]').click();
      return;
    }
    if (editing) {
      if (['OK','Select','Accept'].includes(key) && target === search.elements.query) {
        event.preventDefault();
        if (!event.repeat) search.requestSubmit();
      }
      return;
    }
    if (key === 'ArrowLeft' || key === 'ArrowRight') {
      event.preventDefault();
      if (event.repeat) return;
      const visible = views.filter(tab => !tab.hidden);
      const index = visible.findIndex(tab => tab.dataset.monitorView === view);
      const next = Math.max(0,Math.min(visible.length-1,index + (key === 'ArrowRight' ? 1 : -1)));
      selectMonitorView(visible[next]);
      return;
    }
    if (key === 'ArrowUp' || key === 'ArrowDown') {
      event.preventDefault();
      const step = Math.max(48,Math.round(main.clientHeight * .18));
      main.scrollBy({top:key === 'ArrowDown' ? step : -step,behavior:'instant'});
      return;
    }
    if (key === 'PageUp' || key === 'PageDown') {
      const paging = content.querySelectorAll('.monitor-pager button');
      const control = paging[key === 'PageUp' ? 0 : 1];
      if (control && !control.disabled) {
        event.preventDefault();
        if (!event.repeat) control.click();
        return;
      }
    }
    navigatePlayerControls(panel,event);
  }
  panel.addEventListener('keydown',monitorKeyboard);
  if (!panel.hidden) state.onShow();
}

document.querySelector('[data-open-monitor]').onclick = () => {
  try { openSystemMonitor(); }
  catch (error) { toast(error.message,true); }
};


function parseMonitorTargets(text) {
  return text.split(/\r?\n/).map(line => line.trim()).filter(Boolean).map((line,index) => {
    const fields = line.split('|').map(value => value.trim());
    if (fields.length < 2 || fields.length > 3 || !fields[0] || !fields[1]) {
      throw new Error('Na linha ' + (index+1) + ', informe Nome | Caminho | Origem opcional.');
    }
    return {name:fields[0],path:fields[1],aliasOf:fields[2] || ''};
  });
}

async function renderSystemMonitorSettings(host) {
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<p>Informe até 24 discos, pastas ou caminhos de rede. No Windows, informe a unidade de origem na terceira coluna para identificar um alias manualmente.</p>
    <form>
      <label>Um caminho por linha, no formato Nome | Caminho | Origem opcional
        <textarea name="targets" rows="8" maxlength="27500" spellcheck="false"></textarea>
      </label>
      <button type="submit" class="btn primary" disabled>Salvar caminhos</button>
    </form>
    <p role="status"></p>`;
  const form = host.querySelector('form');
  const field = form.elements.targets;
  field.placeholder = 'Acervo | E:/\nUnidade virtual | W:/ | E:\nRede | //servidor/compartilhamento';
  const submit = form.querySelector('button');
  const status = host.querySelector('[role=status]');
  try {
    const {targets} = await api('systemMonitorSettings');
    field.value = targets.map(({name,path,aliasOf})=>[name,path,aliasOf].filter(Boolean).join(' | ')).join('\n');
    submit.disabled = false;
  } catch (error) {
    status.textContent = error.message;
    return;
  }
  form.onsubmit = async event => {
    event.preventDefault();
    submit.disabled = true;
    try {
      await api('systemMonitorSettings',{method:'POST',data:{targets:parseMonitorTargets(field.value)}});
      status.textContent = 'Caminhos salvos. Atualize a aba Discos e mapeamentos para consultar a capacidade.';
    } catch (error) {
      status.textContent = error.message;
    } finally {
      submit.disabled = false;
    }
  };
}
