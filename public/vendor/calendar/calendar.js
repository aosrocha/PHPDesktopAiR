'use strict';

const CalendarApp = (() => {
  const calendarIcon = (name) => {
    const files = {
      refresh: 'ui-atualizar.png', details: 'ui-propriedades.png',
      copy: 'ui-copiar-para.png',
    };
    return files[name]
      ? `<img class="calendar-icon" src="icones/${files[name]}" alt="">`
      : `<span class="calendar-symbol calendar-symbol-${name}" aria-hidden="true"></span>`;
  };

  const reminderValues = [['-1', 'Sem lembrete'], ['0', 'No horário do evento'], ['5', '5 minutos antes'],
    ['15', '15 minutos antes'], ['30', '30 minutos antes'], ['60', '1 hora antes']];
  const dateKey = date => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'),
    String(date.getDate()).padStart(2, '0')].join('-');
  const step = (date, days) => new Date(date.getFullYear(), date.getMonth(), date.getDate() + days);
  const utc = date => date.toISOString().replace(/\.\d{3}Z$/, 'Z');
  const isoDay = date => new Date(date + 'T12:00:00');

  async function fetchEvents(provider, from, to, signal) {
    const first = dateKey(from);
    const last = dateKey(to.getTime() === step(to, 0).getTime() ? to : step(to, 1));
    const query = new URLSearchParams({ action: 'calendar', operation: 'list', provider,
      first, last, from: utc(from), to: utc(to) });
    const response = await fetch(`${API}?${query}`, { credentials: 'same-origin', signal });
    const result = await response.json();
    if (!result.ok) throw new Error(result.error || 'Falha ao consultar a agenda.');
    return result.events;
  }

  let stopPolling = null;

  function stopReminders() {
    stopPolling?.();
    stopPolling = null;
  }

  function startReminders() {
    stopReminders();
    const delivered = new Map();
    const controller = new AbortController();
    let busy = false;
    async function poll() {
      if (busy || controller.signal.aborted) return;
      busy = true;
      try {
        const now = Date.now();
        const recent = now - 2 * 60 * 1000;
        const soon = now + 61 * 60 * 1000;
        const events = await fetchEvents('local', new Date(recent), new Date(soon), controller.signal);
        if (controller.signal.aborted) return;
        for (const [key, timestamp] of delivered) if (timestamp < recent) delivered.delete(key);
        const due = [];
        for (const event of events) {
          if (!Number.isInteger(event.reminder) || event.reminder < 0) continue;
          const start = event.allDay ? step(isoDay(event.start), 0).getTime() : Date.parse(event.start);
          const alertAt = start - event.reminder * 60 * 1000;
          const key = JSON.stringify([event.id, event.series?.ordinal, event.start]);
          if (!Number.isFinite(alertAt) || alertAt < recent || alertAt > now || delivered.has(key)) continue;
          delivered.set(key, alertAt);
          due.push(event.title);
        }
        if (due.length) {
          const extra = due.length > 3 ? ` (+${due.length - 3})` : '';
          toast(`Lembrete de agenda — ${due.slice(0, 3).join(' · ')}${extra}`);
        }
      } catch {
        // A rede ou a sessão pode estar temporariamente indisponível.
      } finally {
        busy = false;
      }
    }
    const timer = setInterval(poll, 30000);
    stopPolling = () => { clearInterval(timer); controller.abort(); };
    poll();
  }

  function openCalendar() {
    if (!appAvailable('calendar')) return;
    const key = 'app:calendar';
    if (fileWindows.has(key)) {
      showFileWindow(fileWindows.get(key));
      return;
    }

    const services = { google: 'Google Agenda', microsoft: 'Outlook' };
    const names = { local: 'Minha agenda' };
    const agendas = new Map();
    const paletteSize = 6;
    const agendaColor = id => agendas.get(id)?.colorIndex ?? 0;
    const knownAgendas = new Set(['local']);
    const agendaId = event => event.agenda ?? event.provider;
    const agendaName = event => names[agendaId(event)] || services[event.provider] || names.local;
    const canEdit = event => event.editable && agendas.get(agendaId(event))?.writable !== false;
    const colors = {
      sky: 'Azul', mint: 'Verde', sand: 'Amarelo', rose: 'Rosa', lavender: 'Lilás', gray: 'Cinza',
    };
    const panel = document.createElement('section');
    panel.className = 'office-document pf-calendar native-app';
    panel.hidden = true;
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', 'Calendário');
    panel.innerHTML = `
      <header class="office-titlebar">
        <span class="office-brand">${calendarIcon('calendar')} <strong>Calendário</strong></span>
        <span class="office-filename">PHPDesktopAiR</span>
        <button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
        <button type="button" class="btn office-window-button" data-window-fullscreen aria-label="Tela cheia">⛶</button>
        <button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar calendário">×</button>
      </header>
      <div class="calendar-layout">
        <aside class="calendar-sidebar">
          <button class="btn primary" type="button" data-new>${calendarIcon('add')} Novo evento</button>
          <details class="calendar-sources">
            <summary class="btn">Agendas</summary>
            <div data-sources></div>
            <button type="button" class="btn" data-share-open>Compartilhar minha agenda</button>
          </details>
        </aside>
        <main class="calendar-main">
          <div class="calendar-controls">
            <button class="btn" type="button" data-today>${calendarIcon('calendar')} Hoje</button>
            <button class="btn" type="button" data-prev aria-label="Período anterior">‹</button>
            <button class="btn" type="button" data-next aria-label="Próximo período">›</button>
            <h2 data-period></h2>
            <label class="calendar-display"><span>Visualização</span>
              <select data-view><option value="month">Mês</option><option value="week">Semana</option><option value="day">Dia</option></select>
            </label>
            <button class="btn" type="button" data-search-open>Buscar eventos</button>
            <button class="btn" type="button" data-reload title="Atualizar agendas" aria-label="Atualizar agendas">${calendarIcon('refresh')}</button>
          </div>
          <div class="calendar-status" data-status role="status"></div>
          <div class="calendar-scroll">
            <div class="calendar-weekdays" data-weekdays></div>
            <div class="calendar-grid" data-grid></div>
            <section class="calendar-day-agenda" aria-labelledby="calendar-day-heading">
              <header>
                <h3 id="calendar-day-heading"></h3>
                <button type="button" class="btn" data-day-actions aria-label="Ações do dia">⋯</button>
              </header>
              <div data-day-events></div>
            </section>
          </div>
        </main>
      </div>
      <div class="calendar-context" role="menu" aria-label="Ações do calendário" hidden></div>
      <dialog class="calendar-dialog" data-calendar-share aria-label="Compartilhar minha agenda">
        <form>
          <h2>Compartilhar minha agenda</h2>
          <label>Contato <select name="contact" required></select></label>
          <p>O usuário escolhido poderá consultar sua agenda local.</p>
          <div data-share-list></div>
          <p role="status" data-share-status></p>
          <div class="calendar-event-actions">
            <button type="button" class="btn" data-share-close>Fechar</button>
            <button type="submit" class="btn primary">Compartilhar</button>
          </div>
        </form>
      </dialog>
      <dialog class="calendar-dialog calendar-search" aria-label="Buscar eventos">
        <form>
          <h2>Buscar eventos</h2>
          <label>Buscar por título, local ou descrição
            <input name="term" type="search" maxlength="160" required>
          </label>
          <div class="calendar-dates">
            <label>De <input name="first" type="date" required></label>
            <label>Até <input name="last" type="date" required></label>
          </div>
          <div class="calendar-event-actions">
            <button class="btn" type="button" data-search-close>Fechar</button>
            <button class="btn primary" type="submit">Buscar</button>
          </div>
        </form>
        <p data-search-status role="status"></p>
        <ul data-search-results></ul>
      </dialog>
      <dialog class="calendar-dialog" aria-label="Dados do evento">
        <form>
          <h2 data-event-heading></h2>
          <label data-single-agenda><span id="calendar-destination-label">Agenda</span>
            <select name="provider" aria-labelledby="calendar-destination-label"></select>
          </label>
          <details class="calendar-destinations" data-multi-agenda>
            <summary class="btn"><strong>Agendas</strong><span data-agenda-summary></span></summary>
            <fieldset aria-label="Agendas de destino">
              <label class="calendar-check"><input type="checkbox" data-all-agendas> Todas as agendas</label>
              <div data-agenda-options></div>
            </fieldset>
          </details>
          <label>Título <input name="title" maxlength="240" required></label>
          <label class="calendar-check"><input type="checkbox" name="allDay"> Dia inteiro</label>
          <div class="calendar-dates">
            <label>Início <input name="start" required></label>
            <label><span data-end-label>Fim</span> <input name="end" required></label>
          </div>
          <label>Local <input name="location" maxlength="240"></label>
          <label>Descrição <textarea name="description" rows="3" maxlength="12000"></textarea></label>
          <label>Lembrete <select name="reminder" aria-label="Lembrete"></select></label>
          <fieldset class="calendar-recurrence" data-recurrence>
            <legend>Repetição</legend>
            <label>Frequência
              <select name="recurrenceFrequency" aria-label="Frequência">
                <option value="">Não repetir</option>
                <option value="daily">Todos os dias</option>
                <option value="weekly">Toda semana</option>
                <option value="monthly">Todo mês</option>
              </select>
            </label>
            <div class="calendar-recurrence-end" data-recurrence-options hidden>
              <label>Termina
                <select name="recurrenceEnd" aria-label="Termina">
                  <option value="never">Sem data final</option>
                  <option value="until">Em uma data</option>
                  <option value="count">Após um número de ocorrências</option>
                </select>
              </label>
              <label data-recurrence-until hidden>Último dia <input type="date" name="recurrenceUntil"></label>
              <label data-recurrence-count hidden>Ocorrências <input type="number" name="recurrenceCount" min="1" max="10000" value="5"></label>
            </div>
          </fieldset>
          <label data-series-scope hidden>Aplicar a
            <select name="seriesScope" aria-label="Aplicar a">
              <option value="single">Só este evento</option>
              <option value="future">Este e os próximos</option>
              <option value="series">Toda a série</option>
            </select>
          </label>
          <fieldset class="calendar-color-picker" data-event-colors>
            <legend>Cor de fundo</legend>
            ${Object.entries(colors).map(([value, label]) => `
              <label>
                <input type="radio" name="color" value="${value}" ${value === 'sky' ? 'checked' : ''}>
                <span data-event-color="${value}">${label}</span>
              </label>`).join('')}
          </fieldset>
          <p data-event-status role="status"></p>
          <div class="calendar-event-actions">
            <button type="button" class="btn" data-delete>${calendarIcon('delete')} Excluir</button>
            <button type="button" class="btn" data-copy>${calendarIcon('copy')} Copiar para outra agenda</button>
            <button type="button" class="btn" data-cancel>Fechar</button>
            <button type="submit" class="btn primary" data-save>Salvar</button>
          </div>
        </form>
      </dialog>`;
    const windowState = registerFileWindow(key, { name: 'Calendário' }, panel);

    const get = selector => panel.querySelector(selector);
    const grid = get('[data-grid]');
    const status = get('[data-status]');
    const sourceList = get('[data-sources]');
    const compact = matchMedia('(max-width: 820px), (max-height: 520px)');
    const mobile = matchMedia('(max-width: 600px)');
    const sources = get('.calendar-sources');
    sources.open = !compact.matches;
    const dialog = get('dialog[aria-label="Dados do evento"]');
    const search = get('.calendar-search');
    const searchForm = search.querySelector('form');
    const searchStatus = get('[data-search-status]');
    const searchResults = get('[data-search-results]');
    let searchRequest = null;
    let catalogReady = false;
    let sharedAgendas = [];
    const menu = get('.calendar-context');
    let menuAnchor = null;
    let menuScrollTop = 0;
    const form = dialog.querySelector('form');
    const fields = form.elements;
    const multiple = get('[data-multi-agenda]');
    const agendaOptions = get('[data-agenda-options]');
    const allAgendas = get('[data-all-agendas]');
    const agendaChoices = () => [...agendaOptions.querySelectorAll('input')];
    const completedAgendas = new Set();
    const visible = new Set(Object.keys(names));
    const shortDate = new Intl.DateTimeFormat('pt-BR', { day: 'numeric', month: 'short' });
    const weekday = new Intl.DateTimeFormat('pt-BR', { weekday: 'short' });
    const monthLabel = new Intl.DateTimeFormat('pt-BR', { month: 'long', year: 'numeric' });
    const time = new Intl.DateTimeFormat('pt-BR', { hour: '2-digit', minute: '2-digit' });
    const longDate = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'full' });
    let anchor = new Date();
    let selectedDay = anchor;
    const halfHour = 30 * 60 * 1000;
    let slotSelection = null;
    let providers = {};
    let accounts = [];
    let generation = 0;
    let events = [];
    let editing = null;
    let copying = false;

    const localInput = date => `${dateKey(date)}T${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
    const post = data => api('calendar', { method: 'POST', data });
    const destinations = () => ['local', ...[...agendas.values()].filter(agenda => agenda.writable).map(agenda => agenda.id)];
    const canCopy = event => destinations().some(destination => destination !== agendaId(event));

    function range() {
      const view = get('[data-view]').value;
      const month = view === 'month';
      if (view === 'day') {
        const first = step(anchor, 0);
        return { day: true, first, last: step(first, 1) };
      }
      const initial = month ? new Date(anchor.getFullYear(), anchor.getMonth(), 1) : anchor;
      const first = step(initial, -((initial.getDay() + 6) % 7));
      const nextMonth = new Date(anchor.getFullYear(), anchor.getMonth() + 1, 1);
      const count = month ? Math.ceil(((initial.getDay() + 6) % 7 + step(nextMonth, -1).getDate()) / 7) * 7 : 7;
      return { month, first, count, last: step(first, count) };
    }

    function closeMenu(restoreFocus = false) {
      if (menu.hidden) return;
      menu.hidden = true;
      menuAnchor?.setAttribute('aria-expanded', 'false');
      if (restoreFocus && menuAnchor?.isConnected) menuAnchor.focus({ preventScroll: true });
      menuAnchor = null;
    }

    function showMenu(event, target, actions) {
      event.preventDefault();
      event.stopPropagation();
      closeMenu();
      if (windowState.saving) return;
      menuAnchor = target;
      menuScrollTop = get('.calendar-scroll').scrollTop;
      target.setAttribute('aria-expanded', 'true');
      menu.replaceChildren(...actions.map(([icon, label, action]) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('role', 'menuitem');
        button.tabIndex = -1;
        button.className = `calendar-menu-action calendar-action-${icon}`;
        button.innerHTML = calendarIcon(icon);
        button.append(label);
        button.onclick = () => {
          closeMenu(true);
          action();
        };
        return button;
      }));
      menu.hidden = false;
      const rect = target.getBoundingClientRect();
      const keyboard = event.type === 'keydown' || (!event.clientX && !event.clientY);
      const x = keyboard ? rect.left : event.clientX;
      const y = keyboard ? rect.bottom : event.clientY;
      menu.style.left = `${Math.max(6, Math.min(x, window.innerWidth - menu.offsetWidth - 6))}px`;
      menu.style.top = `${Math.max(6, Math.min(y, window.innerHeight - menu.offsetHeight - 6))}px`;
      menu.firstElementChild.focus({ preventScroll: true });
    }

    function bindMenu(element, target, actions) {
      target.setAttribute('aria-haspopup', 'menu');
      target.setAttribute('aria-expanded', 'false');
      target.setAttribute('aria-keyshortcuts', 'Shift+F10 ContextMenu');
      element.oncontextmenu = event => showMenu(event, target, actions());
      target.onkeydown = event => {
        if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
          showMenu(event, target, actions());
        }
      };
    }

    menu.onkeydown = event => {
      const items = [...menu.children];
      const index = items.indexOf(document.activeElement);
      if (event.key === 'Escape' || event.key === 'Tab') {
        if (event.key === 'Escape') {
          event.preventDefault();
          event.stopPropagation();
        }
        closeMenu(true);
        return;
      }
      const next = { ArrowDown: (index + 1) % items.length,
        ArrowUp: (index + items.length - 1) % items.length, Home: 0, End: items.length - 1 }[event.key];
      if (next !== undefined) {
        event.preventDefault();
        items[next].focus({ preventScroll: true });
      }
    };
    panel.addEventListener('pointerdown', event => {
      if (!menu.contains(event.target)) closeMenu();
    });
    get('.calendar-scroll').addEventListener('scroll', event => {
      if (event.currentTarget.scrollTop !== menuScrollTop) closeMenu(true);
    }, { passive: true });
    windowState.onHide = () => closeMenu();

    function showView(view, date) {
      selectedDay = anchor = date;
      get('[data-view]').value = view;
      get('.calendar-scroll').scrollTop = 0;
      load();
    }

    function paint() {
      closeMenu();
      const { month, day: daily, first, count, last } = range();
      const scroll = get('.calendar-scroll');
      scroll.classList.toggle('calendar-month-view', !!month);
      scroll.classList.toggle('calendar-day-view', !!daily);
      if (daily) {
        paintTimeline(first, last);
        return;
      }
      slotSelection = null;
      grid.onpointerup = null;
      get('[data-period]').textContent = month ? monthLabel.format(anchor)
        : `${shortDate.format(first)} – ${shortDate.format(step(last, -1))} de ${step(last, -1).getFullYear()}`;
      const weekdays = get('[data-weekdays]');
      weekdays.replaceChildren(...Array.from({ length: 7 }, (_, index) => {
        const label = document.createElement('span');
        label.textContent = weekday.format(step(first, index));
        return label;
      }));
      if (month) weekdays.prepend(document.createElement('span'));
      grid.style.setProperty('--calendar-weeks', count / 7);
      grid.classList.toggle('calendar-week', !month);
      if (selectedDay < first || selectedDay >= last) selectedDay = anchor;
      grid.replaceChildren(...Array.from({ length: count }, (_, index) => {
        const day = step(first, index);
        const today = dateKey(day);
        const entries = eventsOn(day);
        const cell = document.createElement('section');
        cell.className = 'calendar-day';
        cell.classList.toggle('calendar-outside', month && day.getMonth() !== anchor.getMonth());
        cell.classList.toggle('calendar-today', today === dateKey(new Date()));
        const dateButton = document.createElement('button');
        dateButton.className = 'calendar-date';
        dateButton.type = 'button';
        dateButton.textContent = day.getDate();
        dateButton.classList.toggle('calendar-has-events', entries.length > 0);
        dateButton.setAttribute('aria-label', `${longDate.format(day)} · ${entries.length} ${entries.length === 1 ? 'evento' : 'eventos'}`);
        dateButton.setAttribute('aria-pressed', String(today === dateKey(selectedDay)));
        dateButton.onclick = () => {
          grid.querySelector('.calendar-date[aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
          dateButton.setAttribute('aria-pressed', 'true');
          selectedDay = day;
          if (mobile.matches) paintDayAgenda();
        };
        cell.ondblclick = event => {
          if (!event.target.closest('.calendar-entry, .calendar-cell-events')) showView('day', day);
        };
        cell.append(dateButton);
        bindMenu(cell, dateButton, () => dayActions(day));
        if (!mobile.matches && entries.length) {
          const list = document.createElement('div');
          list.className = 'calendar-cell-events';
          list.append(...entries.map(event => eventButton(event, day)));
          cell.append(list);
        }
        if (!month || index % 7 !== 0) return [cell];
        const weekButton = document.createElement('button');
        weekButton.type = 'button';
        weekButton.className = 'calendar-open-week';
        weekButton.title = `Abrir semana de ${shortDate.format(day)}`;
        weekButton.setAttribute('aria-label', weekButton.title);
        weekButton.onclick = () => showView('week', day);
        return [weekButton, cell];
      }).flat());
      if (mobile.matches) paintDayAgenda();
    }

    function slotRange() {
      if (slotSelection === null) return null;
      const { first, last } = slotSelection;
      return [Math.min(first, last), Math.max(first, last) + halfHour];
    }

    function selectSlots(day, first, last = first) {
      slotSelection = { day: dateKey(day), first, last };
      highlightSlots();
    }

    function highlightSlots() {
      const selection = slotRange();
      for (const slot of grid.querySelectorAll('[data-slot]')) {
        const start = Number(slot.dataset.slot);
        const active = !!selection && start >= selection[0] && start < selection[1];
        slot.classList.toggle('calendar-slot-selected', active);
        slot.firstElementChild.setAttribute('aria-pressed', String(active));
      }
    }

    function newSlotEvent(day, slot = null) {
      const selection = slotRange();
      const range = slot === null || (selection && slot >= selection[0] && slot < selection[1])
        ? selection : [slot, slot + halfHour];
      edit(null, day, false, range);
    }

    function paintTimeline(day, next) {
      if (slotSelection?.day !== dateKey(day)) slotSelection = null;
      get('[data-period]').textContent = longDate.format(day);
      const entries = eventsOn(day);
      const allDay = document.createElement('section');
      allDay.className = 'calendar-all-day';
      const label = document.createElement('button');
      label.type = 'button';
      label.className = 'calendar-slot-time';
      label.textContent = 'Dia inteiro';
      label.onclick = () => edit(null, day, true);
      bindMenu(allDay, label, () => dayActions(day));
      const allDayEvents = document.createElement('div');
      allDayEvents.append(...groupDailyEvents(entries.filter(event => event.allDay)).map(group => dailyEventButton(group, day)));
      allDay.append(label, allDayEvents);
      const timeline = document.createElement('div');
      timeline.className = 'calendar-time-grid';
      const slots = [];
      let dragStart = null;
      let dragged = false;
      grid.onpointerup = () => { dragStart = null; };
      for (let start = day.getTime(); start < next.getTime(); start += halfHour) {
        const slot = document.createElement('div');
        slot.className = 'calendar-slot';
        slot.dataset.slot = start;
        const date = new Date(start);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'calendar-slot-time';
        button.textContent = time.format(date);
        button.setAttribute('aria-label', `Selecionar horário das ${button.textContent}`);
        bindMenu(slot, button, () => [
          ['add', 'Novo evento', () => newSlotEvent(day, start)],
          ['calendar', 'Novo evento de dia inteiro', () => edit(null, day, true)],
        ]);
        slot.onpointerdown = event => {
          dragged = false;
          dragStart = event.pointerType === 'mouse' && event.button === 0 && !event.shiftKey
            && !event.target.closest('.calendar-entry') ? start : null;
        };
        slot.onpointerenter = event => {
          if (dragStart === null || event.buttons !== 1 || start === dragStart) return;
          dragged = true;
          selectSlots(day, dragStart, start);
        };
        slot.onclick = event => {
          if (dragged || event.detail > 1 || event.target.closest('.calendar-entry')) return;
          const selection = slotRange();
          if (event.shiftKey && slotSelection) selectSlots(day, slotSelection.first, start);
          else if (selection && event.pointerType === 'touch' && selection[1] - selection[0] === halfHour
            && start !== selection[0]) selectSlots(day, slotSelection.first, start);
          else if (!selection || start < selection[0] || start >= selection[1]) selectSlots(day, start);
          if (event.detail === 0 && event.target === button) newSlotEvent(day, start);
        };
        slot.ondblclick = event => {
          if (!event.target.closest('.calendar-entry')) newSlotEvent(day, start);
        };
        slot.append(button, document.createElement('div'));
        slots.push(slot);
      }
      const timed = entries.filter(event => !event.allDay);
      timeline.append(...slots, buildTimedEvents(groupDailyEvents(timed), day, next));
      grid.replaceChildren(allDay, timeline);
      highlightSlots();
    }

    function groupDailyEvents(events) {
      const groups = new Map();
      const order = ['local', ...Object.keys(services)];
      for (const event of events) {
        const key = JSON.stringify([event.title.trim().normalize(), event.start, event.end]);
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(event);
      }
      return [...groups.values()].map(group => group.sort((a, b) => order.indexOf(a.provider) - order.indexOf(b.provider)));
    }

    function dailyEventButton(group, day) {
      const button = eventButton(group[0], day);
      const sources = [...new Set(group.map(agendaId))];
      const color = group.find(event => Object.hasOwn(colors, event.color))?.color;
      if (color) button.dataset.eventColor = color;
      button.classList.add('calendar-daily-entry');
      button.title = `${group[0].title} · ${[...new Set(group.map(agendaName))].join(', ')}`;
      const stripes = document.createElement('span');
      stripes.className = 'calendar-event-stripes';
      stripes.setAttribute('aria-hidden', 'true');
      stripes.style.setProperty('--stripe-width', `${Math.min(14, sources.length * 4)}px`);
      stripes.replaceChildren(...sources.map(source => {
        const stripe = document.createElement('span');
        stripe.dataset.agendaColor = agendaColor(source);
        return stripe;
      }));
      button.prepend(stripes);
      if (group.length > 1) {
        const actions = () => group.map((event, index) => {
          const duplicates = group.filter(other => agendaId(other) === agendaId(event)).length;
          const label = duplicates > 1 ? `${agendaName(event)} · ${index + 1}` : agendaName(event);
          return [canEdit(event) ? 'edit' : 'details', label, () => edit(event, day)];
        });
        button.setAttribute('aria-label', button.title);
        bindMenu(button, button, actions);
        button.onclick = event => showMenu(event, button, actions());
      }
      return button;
    }

    function buildTimedEvents(groups, day, next) {
      const column = document.createElement('div');
      column.className = 'calendar-timed-events';
      const dayStart = day.getTime();
      const duration = next.getTime() - dayStart;
      const items = groups.map(group => ({
        copies: group, start: Math.max(dayStart, Date.parse(group[0].start)),
        end: Math.min(next.getTime(), Date.parse(group[0].end)), conflicts: [],
      })).filter(item => item.end > item.start)
        .sort((left, right) => left.start - right.start || right.end - left.end);
      const boundaries = [...new Set(items.flatMap(({ start, end }) => [start, end]))].sort((a, b) => a - b);
      const active = new Map();
      let group = { lanes: 0 };
      let nextItem = 0;

      for (let i = 0; i < boundaries.length - 1; i++) {
        const time = boundaries[i];
        for (const [lane, item] of active) {
          if (item.end <= time) active.delete(lane);
        }
        if (!active.size) group = { lanes: 0 };
        while (items[nextItem]?.start === time) {
          const item = items[nextItem++];
          let lane = 0;
          while (active.has(lane)) lane++;
          item.lane = lane;
          item.group = group;
          group.lanes = Math.max(group.lanes, lane + 1);
          active.set(lane, item);
        }
        if (active.size < 2) continue;
        const until = boundaries[i + 1];
        for (const item of active.values()) {
          const previous = item.conflicts.at(-1);
          if (previous?.end === time) previous.end = until;
          else item.conflicts.push({ start: time, end: until });
        }
      }

      const percent = (value, total) => `${100 * value / total}%`;
      for (const item of items) {
        const button = dailyEventButton(item.copies, day);
        button.classList.add('calendar-timed-entry');
        const length = item.end - item.start;
        button.style.top = percent(item.start - dayStart, duration);
        button.style.height = percent(length, duration);
        button.style.insetInlineStart = percent(item.lane, item.group.lanes);
        button.style.width = percent(1, item.group.lanes);
        const title = document.createElement('span');
        title.className = 'calendar-timed-title';
        title.textContent = button.textContent;
        button.replaceChildren(button.firstElementChild, ...item.conflicts.map(interval => {
          const shade = document.createElement('span');
          shade.className = 'calendar-event-conflict';
          shade.setAttribute('aria-hidden', 'true');
          shade.style.top = percent(interval.start - item.start, length);
          shade.style.height = percent(interval.end - interval.start, length);
          return shade;
        }), title);
        column.append(button);
      }
      return column;
    }

    function eventsOn(day) {
      const next = step(day, 1);
      return events.filter(event => visible.has(agendaId(event)) && (event.allDay
        ? event.start < dateKey(next) && event.end > dateKey(day)
        : event.start < utc(next) && event.end > utc(day)));
    }

    function dayActions(day) {
      const actions = [
        ['add', 'Novo evento', () => edit(null, day)],
        ['calendar', 'Novo evento de dia inteiro', () => edit(null, day, true)],
      ];
      const view = get('[data-view]').value;
      if (view === 'month') actions.push(['week', 'Abrir semana', () => showView('week', day)]);
      if (view !== 'day') actions.push(['calendar', 'Abrir dia', () => showView('day', day)]);
      return actions;
    }

    function eventButton(event, day) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'calendar-entry';
      button.dataset.agendaColor = agendaColor(agendaId(event));
      if (Object.hasOwn(colors, event.color)) button.dataset.eventColor = event.color;
      const eventStart = event.allDay ? null : new Date(event.start);
      button.textContent = eventStart && dateKey(eventStart) === dateKey(day)
        ? `${time.format(eventStart)}  ${event.title}` : event.title;
      button.title = `${event.title} · ${agendaName(event)}${event.series ? ' · Recorrente' : ''}`;
      button.onclick = () => edit(event, day);
      bindMenu(button, button, () => {
        const actions = [[canEdit(event) ? 'edit' : 'details',
          canEdit(event) ? 'Editar evento' : 'Ver detalhes', () => edit(event, day)]];
        if (canCopy(event)) actions.push(['copy', 'Copiar para outra agenda', () => {
          edit(event, day);
          startCopy();
        }]);
        if (canEdit(event)) actions.push(['delete', 'Excluir evento', () => {
          if (event.series) {
            edit(event, day);
            get('[data-event-status]').textContent = 'Escolha o alcance e clique em Excluir.';
            fields.seriesScope.focus();
          } else {
            removeEvent(event);
          }
        }]);
        return actions;
      });
      return button;
    }

    function paintDayAgenda() {
      get('#calendar-day-heading').textContent = longDate.format(selectedDay);
      const list = get('[data-day-events]');
      const entries = eventsOn(selectedDay);
      list.replaceChildren(...entries.map(event => eventButton(event, selectedDay)));
      if (!entries.length) {
        const empty = document.createElement('p');
        empty.textContent = 'Sem eventos neste dia.';
        list.append(empty);
      }
    }

    function sourceCheckbox(id, label, writable = true) {
      const source = document.createElement('label');
      source.className = 'calendar-source-toggle';
      source.dataset.agendaColor = agendaColor(id);
      const tick = document.createElement('input');
      tick.type = 'checkbox';
      tick.checked = visible.has(id);
      tick.onchange = () => {
        if (tick.checked) {
          visible.add(id);
          load();
        } else {
          visible.delete(id);
          paint();
        }
      };
      const name = document.createElement('span');
      name.textContent = label;
      source.append(tick, name);
      if (!writable) {
        const mode = document.createElement('small');
        mode.textContent = 'Só leitura';
        source.append(mode);
      }
      return source;
    }

    function sourceAction(label, provider, operation, account = '') {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'btn';
      button.textContent = label;
      button.onclick = async () => {
        button.disabled = true;
        try {
          const { url } = await post({ provider, operation, account });
          if (url) location.assign(url);
          else await initialize();
        } catch (error) {
          status.textContent = error.message;
          button.disabled = false;
        }
      };
      return button;
    }

    function paintSources() {
      const local = document.createElement('div');
      local.className = 'calendar-source';
      local.append(sourceCheckbox('local', names.local));
      const expanded = new Map([...sourceList.querySelectorAll('[data-calendar-account]')]
        .map(group => [group.dataset.calendarAccount, group.open]));
      const shared = sharedAgendas.map(agenda => {
        const row=document.createElement('div');
        row.className='calendar-source';
        row.append(sourceCheckbox(agenda.id, agenda.name, false));
        return row;
      });
      sourceList.replaceChildren(local, ...shared, ...Object.entries(services).map(([provider, service]) => {
        const section = document.createElement('section');
        section.className = 'calendar-source calendar-provider';
        const heading = document.createElement('h3');
        heading.textContent = service;
        if (!providers[provider]?.enabled) {
          section.hidden = true;
          return section;
        }
        const header = document.createElement('header');
        const connect = sourceAction('Conectar', provider, 'connect');
        connect.setAttribute('aria-label', `Conectar conta ${service}`);
        header.append(heading, connect);
        section.append(header);
        if (providers[provider]?.error) {
          const message = document.createElement('small');
          message.textContent = providers[provider].error;
          section.append(message);
        }
        const providerAccounts = accounts.filter(entry => entry.provider === provider);
        for (const [index, account] of providerAccounts.entries()) {
          const group = document.createElement('details');
          group.className = 'calendar-account';
          group.dataset.calendarAccount = `${provider}:${account.id}`;
          group.open = expanded.get(group.dataset.calendarAccount) ?? (index === 0);
          const accountAgendas = [...agendas.values()].filter(agenda => agenda.account === account.id && agenda.provider === provider);
          const summary = document.createElement('summary');
          const label = document.createElement('span');
          label.textContent = account.label;
          const count = document.createElement('small');
          count.textContent = accountAgendas.length;
          count.setAttribute('aria-label', `${accountAgendas.length} ${accountAgendas.length === 1 ? 'agenda' : 'agendas'}`);
          summary.append(label, count);
          const content = document.createElement('div');
          content.className = 'calendar-account-content';
          for (const agenda of accountAgendas) content.append(sourceCheckbox(agenda.id, agenda.name, agenda.writable));
          if (account.notice) {
            const notice = document.createElement('small');
            notice.className = 'calendar-account-notice';
            notice.textContent = account.notice;
            content.append(notice);
          }
          const disconnect = sourceAction('Desconectar', provider, 'disconnect', account.id);
          disconnect.setAttribute('aria-label', `Desconectar ${account.label} (${service})`);
          content.append(disconnect);
          group.append(summary, content);
          section.append(group);
        }
        return section;
      }));
    }

    async function load() {
      const request = ++generation;
      const { first, last } = range();
      events = [];
      paint();
      status.textContent = 'Carregando eventos…';
      const failures = [];
      const selected = [...visible].filter(id => Object.hasOwn(names, id));
      let pending = selected.length;
      if (!pending) status.textContent = '';
      let next = 0;
      async function loadSource(provider) {
        try {
          const found = await fetchEvents(provider, first, last);
          if (generation !== request) return;
          events.push(...found);
          events.sort((left, right) => Number(right.allDay) - Number(left.allDay) || left.start.localeCompare(right.start));
        } catch (error) {
          failures.push(`${names[provider]} — ${error.message}`);
        } finally {
          if (generation === request) {
            pending--;
            status.textContent = [...failures, ...(pending ? ['Carregando eventos…'] : [])].join(' · ');
            paint();
          }
        }
      }
      await Promise.all(Array.from({ length: Math.min(4, selected.length) }, async () => {
        while (next < selected.length && generation === request) await loadSource(selected[next++]);
      }));
    }

    async function initialize() {
      try {
        const catalog = await api('calendar');
        ({ providers, accounts } = catalog);
        for (const id of agendas.keys()) delete names[id];
        agendas.clear();
        sharedAgendas=(catalog.shared || []).map(owner=>({id:'shared:'+owner.id, provider:'local',
          name:'Agenda de '+owner.username,writable:false}));
        const catalogAgendas=[...catalog.calendars,...sharedAgendas];
        const colorOrder = catalogAgendas.map(agenda => agenda.id).sort();
        const colorById = new Map(colorOrder.map((id, index) => [id, (index + 1) % paletteSize]));
        for (const agenda of catalogAgendas) {
          agendas.set(agenda.id, { ...agenda, colorIndex: colorById.get(agenda.id) });
          const account = accounts.find(entry => entry.id === agenda.account && entry.provider === agenda.provider);
          names[agenda.id] = agenda.provider==='local' ? agenda.name : `${agenda.name} · ${account?.label || services[agenda.provider]}`;
          if (!knownAgendas.has(agenda.id)) {
            knownAgendas.add(agenda.id);
            visible.add(agenda.id);
          }
        }
        paintSources();
        catalogReady = true;
        await load();
      } catch (error) {
        status.textContent = error.message;
      }
    }

    const searchable = value => String(value ?? '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLocaleLowerCase('pt-BR');

    const share=get('[data-calendar-share]');
    const shareForm=share.querySelector('form');
    const shareStatus=get('[data-share-status]');
    async function renderShares(){
      const [{contacts},{shares}]=await Promise.all([ContactsUI.list(),ContactsUI.list('shares')]);
      shareForm.elements.contact.replaceChildren(new Option('Selecione um contato',''),
        ...contacts.filter(contact=>contact.email).map(contact=>new Option(contact.name+' · '+contact.email,contact.id)));
      get('[data-share-list]').replaceChildren(...shares.map(person=>{
        const row=document.createElement('div');
        row.className='calendar-share-row';
        const label=document.createElement('span');
        label.textContent=person.username;
        const revoke=document.createElement('button');
        revoke.className='btn';
        revoke.type='button';
        revoke.textContent='Remover acesso';
        revoke.onclick=async()=>{
          if(!confirm('Remover o acesso de '+person.username+'?'))return;
          try{await ContactsUI.post('unshare',{recipient:person.id});await renderShares();}
          catch(error){shareStatus.textContent=error.message;}
        };
        row.append(label,revoke);
        return row;
      }));
    }
    get('[data-share-open]').onclick=async()=>{
      shareStatus.textContent='';
      try{await renderShares();share.showModal();}
      catch(error){status.textContent=error.message;}
    };
    get('[data-share-close]').onclick=()=>share.close();
    shareForm.onsubmit=async event=>{
      event.preventDefault();
      const save=shareForm.querySelector('[type=submit]');
      save.disabled=true;
      try{
        const id=shareForm.elements.contact.value;
        const {recipient}=await ContactsUI.list('recipient',{id});
        if(!confirm('Confirme o usuário do PHPDesktopAiR: '+recipient.username+'. Liberar a leitura da agenda?'))return;
        await ContactsUI.post('share',{id,username:recipient.username});
        await renderShares();
        shareStatus.textContent='Acesso concedido.';
      }catch(error){shareStatus.textContent=error.message;}
      finally{save.disabled=false;}
    };

    get('[data-search-open]').onclick = () => {
      const { first, last } = range();
      searchForm.elements.first.value = dateKey(first);
      searchForm.elements.last.value = dateKey(step(last, -1));
      searchResults.replaceChildren();
      searchStatus.textContent = '';
      search.showModal();
      searchForm.elements.term.focus();
    };
    get('[data-search-close]').onclick = () => search.close();
    search.onclose = () => searchRequest?.abort();

    searchForm.onsubmit = async event => {
      event.preventDefault();
      searchRequest?.abort();
      searchResults.replaceChildren();
      const first = step(isoDay(searchForm.elements.first.value), 0);
      const last = step(isoDay(searchForm.elements.last.value), 1);
      const term = searchable(searchForm.elements.term.value.trim());
      if (!term || first >= last || last - first > 49 * 86400000 + 3600000) {
        searchStatus.textContent = 'Informe um termo e um período de até 49 dias.';
        return;
      }
      if (!catalogReady) {
        searchStatus.textContent = 'Aguarde o carregamento das agendas e tente novamente.';
        return;
      }
      const request = searchRequest = new AbortController();
      searchStatus.textContent = 'Buscando nas agendas…';
      const ids = ['local', ...agendas.keys()];
      const matches = [];
      const failed = [];
      let next = 0;
      await Promise.all(Array.from({ length: Math.min(4, ids.length) }, async () => {
        while (next < ids.length && !request.signal.aborted) {
          const id = ids[next++];
          try {
            const entries = await fetchEvents(id, first, last, request.signal);
            matches.push(...entries.filter(entry => [entry.title, entry.location, entry.description]
              .some(value => searchable(value).includes(term))));
          } catch {
            if (!request.signal.aborted) failed.push(names[id]);
          }
        }
      }));
      if (request.signal.aborted) return;
      matches.sort((a, b) => a.start.localeCompare(b.start) || a.title.localeCompare(b.title, 'pt-BR'));
      for (const entry of matches.slice(0, 100)) {
        const date = entry.allDay ? isoDay(entry.start) : new Date(entry.start);
        const row = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn';
        const title = document.createElement('strong');
        title.textContent = entry.title;
        const details = document.createElement('small');
        details.textContent = [shortDate.format(date), entry.allDay ? 'Dia inteiro' : time.format(date),
          agendaName(entry), entry.location].filter(Boolean).join(' · ');
        button.append(title, details);
        button.onclick = () => {
          search.close();
          showView('day', date);
          edit(entry, date);
        };
        row.append(button);
        searchResults.append(row);
      }
      const count = matches.length > 100 ? 'Primeiros 100 resultados. Reduza o período ou refine o termo.'
        : matches.length === 1 ? '1 evento encontrado.' : `${matches.length} eventos encontrados.`;
      searchStatus.textContent = [count, ...failed.map(name => `Falha ao consultar ${name}.`)].join(' ');
    };

    function setDates(start, end) {
      const allDay = fields.allDay.checked;
      fields.start.type = fields.end.type = allDay ? 'date' : 'datetime-local';
      fields.start.value = start;
      fields.end.value = end;
      get('[data-end-label]').textContent = allDay ? 'Último dia' : 'Fim';
    }

    function updateAgendaChoices() {
      const choices = agendaChoices();
      const available = choices.filter(choice => !choice.disabled);
      const checked = available.filter(choice => choice.checked);
      allAgendas.checked = available.length > 0 && checked.length === available.length;
      allAgendas.indeterminate = checked.length > 0 && !allAgendas.checked;
      allAgendas.disabled = available.length === 0;
      get('[data-agenda-summary]').textContent = checked.map(choice => names[choice.value]).join(', ')
        || 'Selecione pelo menos uma';
    }

    allAgendas.onchange = () => {
      for (const choice of agendaChoices()) {
        if (!choice.disabled) choice.checked = allAgendas.checked;
      }
      updateAgendaChoices();
    };
    agendaOptions.onchange = updateAgendaChoices;

    function setAgendaChoices(isNew) {
      get('[data-single-agenda]').hidden = isNew;
      multiple.hidden = !isNew;
      multiple.open = false;
      completedAgendas.clear();
      agendaOptions.replaceChildren(...(isNew ? destinations().map(provider => {
        const label = document.createElement('label');
        label.className = 'calendar-check';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.value = provider;
        checkbox.checked = provider === 'local';
        label.append(checkbox, names[provider]);
        return label;
      }) : []));
      updateAgendaChoices();
    }

    function paintRecurrence() {
      const active = !get('[data-recurrence]').hidden && !!fields.recurrenceFrequency.value;
      const end = fields.recurrenceEnd.value;
      get('[data-recurrence-options]').hidden = !active;
      get('[data-recurrence-until]').hidden = !active || end !== 'until';
      get('[data-recurrence-count]').hidden = !active || end !== 'count';
      fields.recurrenceUntil.disabled = !active || end !== 'until';
      fields.recurrenceCount.disabled = !active || end !== 'count';
      fields.recurrenceUntil.required = !fields.recurrenceUntil.disabled;
      fields.recurrenceCount.required = !fields.recurrenceCount.disabled;
    }

    fields.recurrenceFrequency.onchange = fields.recurrenceEnd.onchange = paintRecurrence;

    function seriesChange(event) {
      return event?.series ? { occurrence: event.series.ordinal, scope: fields.seriesScope.value } : {};
    }

    function edit(event, day, allDay = false, timeRange = null) {
      if (windowState.saving) return;
      editing = event;
      copying = false;
      form.reset();
      setAgendaChoices(!event);
      get('[data-recurrence]').hidden = !!event;
      get('[data-recurrence]').disabled = false;
      get('[data-series-scope]').hidden = !event?.series || !canEdit(event);
      paintRecurrence();
      const source = event ? agendaId(event) : 'local';
      const editOptions = event ? [source] : destinations();
      fields.provider.replaceChildren(...editOptions.map(value => new Option(names[value], value)));
      fields.provider.value = source;
      fields.provider.disabled = !!event;
      const locked = !!event && !canEdit(event);
      for (const name of ['title', 'description', 'location', 'allDay', 'start', 'end', 'reminder']) {
        fields[name].disabled = locked;
        fields[name].readOnly = false;
      }
      const reminderOptions = reminderValues.map(([value, label]) => new Option(label, value));
      const reminder = Number.isInteger(event?.reminder) ? String(event.reminder) :
        (event && event.provider !== 'local' ? 'keep' : '-1');
      if (reminder === 'keep') reminderOptions.push(new Option('Manter lembrete da agenda', 'keep'));
      else if (!reminderValues.some(([value]) => value === reminder)) {
        reminderOptions.push(new Option(`${reminder} minutos antes`, reminder));
      }
      fields.reminder.replaceChildren(...reminderOptions);
      fields.reminder.value = reminder;
      get('[data-event-colors]').disabled = locked;
      fields.color.value = Object.hasOwn(colors, event?.color) ? event.color : 'sky';
      fields.title.value = event?.title || '';
      fields.description.value = event?.description || '';
      fields.location.value = event?.location || '';
      fields.allDay.checked = event ? event.allDay : allDay;
      const start = timeRange ? new Date(timeRange[0]) : new Date(day.getFullYear(), day.getMonth(), day.getDate(), 9);
      const end = new Date(timeRange?.[1] ?? start.getTime() + 2 * halfHour);
      if (event?.allDay) {
        setDates(event.start, dateKey(step(isoDay(event.end), -1)));
      } else if (!event && allDay) {
        setDates(dateKey(day), dateKey(day));
      } else {
        setDates(localInput(event ? new Date(event.start) : start), localInput(event ? new Date(event.end) : end));
      }
      get('[data-event-heading]').textContent = event?.series ? 'Evento recorrente' : event ? 'Evento' : 'Novo evento';
      get('[data-event-status]').textContent = locked ? 'Edite este evento na agenda de origem.' : '';
      get('[data-delete]').hidden = !event || locked;
      get('[data-copy]').hidden = !event || !canCopy(event);
      get('[data-save]').hidden = locked;
      dialog.showModal();
    }

    fields.allDay.onchange = () => {
      const start = fields.start.value.slice(0, 10);
      const end = fields.end.value.slice(0, 10);
      setDates(fields.allDay.checked ? start : start && start + 'T09:00',
        fields.allDay.checked ? end : end && end + 'T10:00');
    };

    function startCopy() {
      copying = true;
      get('[data-series-scope]').hidden = true;
      fields.provider.replaceChildren(...destinations().filter(name => name !== agendaId(editing))
        .map(name => new Option(names[name], name)));
      for (const field of fields) field.disabled = false;
      get('[data-delete]').hidden = get('[data-copy]').hidden = true;
      get('[data-save]').hidden = false;
      get('[data-event-heading]').textContent = 'Copiar evento';
      get('[data-event-status]').textContent = 'Escolha a agenda de destino. A cópia será um evento independente.';
      fields.provider.focus();
    }
    get('[data-copy]').onclick = startCopy;

    async function submit(data, providers = [data.provider]) {
      const save = get('[data-save]');
      const remove = get('[data-delete]');
      windowState.saving = save.disabled = remove.disabled = true;
      get('[data-cancel]').disabled = true;
      const multiCreate = !multiple.hidden && data.operation === 'save';
      const colorPicker = get('[data-event-colors]');
      const recurrence = get('[data-recurrence]');
      const eventFields = ['title', 'allDay', 'start', 'end', 'location', 'description', 'reminder'].map(key => fields[key]);
      if (multiCreate) {
        multiple.inert = colorPicker.inert = recurrence.inert = true;
        for (const field of eventFields) field.inert = true;
      }
      try {
        if (multiCreate) {
          const results = await Promise.allSettled(providers.map(provider => post({ ...data, provider })));
          const failures = [];
          results.forEach((result, index) => {
            const provider = providers[index];
            if (result.status === 'fulfilled') completedAgendas.add(provider);
            else failures.push(`${names[provider]} — ${result.reason?.message || 'Falha ao salvar'}`);
          });
          if (failures.length) {
            for (const choice of agendaChoices()) {
              if (completedAgendas.has(choice.value)) {
                choice.checked = false;
                choice.disabled = true;
                choice.nextSibling.textContent = `${names[choice.value]} (salvo)`;
              }
            }
            updateAgendaChoices();
            const saved = [...completedAgendas].map(provider => names[provider]);
            get('[data-event-status]').textContent = [
              ...(saved.length ? [`Salvo em ${saved.join(', ')}.`] : []), ...failures,
            ].join(' · ');
            multiple.open = true;
            if (saved.length) {
              for (const key of ['title', 'allDay', 'start', 'end', 'location', 'description']) fields[key].readOnly = true;
              fields.allDay.disabled = fields.reminder.disabled = colorPicker.disabled = recurrence.disabled = true;
              await load();
            }
            return;
          }
        } else {
          await post(data);
        }
        dialog.close();
        await load();
      } catch (error) {
        (dialog.open ? get('[data-event-status]') : status).textContent = error.message;
      } finally {
        multiple.inert = colorPicker.inert = recurrence.inert = false;
        for (const field of eventFields) field.inert = false;
        windowState.saving = save.disabled = remove.disabled = false;
        get('[data-cancel]').disabled = false;
      }
    }

    form.onsubmit = event => {
      event.preventDefault();
      if (windowState.saving) return;
      const providers = multiple.hidden ? [fields.provider.value]
        : agendaChoices().filter(choice => choice.checked && !choice.disabled).map(choice => choice.value);
      if (!providers.length) {
        multiple.open = true;
        get('[data-event-status]').textContent = 'Selecione pelo menos uma agenda.';
        multiple.querySelector('summary').focus();
        return;
      }
      const frequency = get('[data-recurrence]').hidden ? '' : fields.recurrenceFrequency.value;
      if (!copying && editing?.series && editing.provider !== 'local' && fields.seriesScope.value === 'future'
        && !confirm('Ao dividir a série, alterações individuais nas ocorrências futuras podem ser perdidas. Continuar?')) return;
      const recurrence = frequency ? {
        frequency, end: fields.recurrenceEnd.value,
        count: fields.recurrenceCount.valueAsNumber, until: fields.recurrenceUntil.value,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
      } : undefined;
      const allDay = fields.allDay.checked;
      submit({ operation: 'save', provider: fields.provider.value,
        recurrence, ...seriesChange(copying ? null : editing),
        reminder: fields.reminder.value === 'keep' ? undefined : Number(fields.reminder.value),
        id: copying ? '' : editing?.id || '', title: fields.title.value,
        description: fields.description.value, location: fields.location.value, allDay, color: fields.color.value,
        start: allDay ? fields.start.value : utc(new Date(fields.start.value)),
        end: allDay ? dateKey(step(isoDay(fields.end.value), 1)) : utc(new Date(fields.end.value)),
      }, providers);
    };

    function removeEvent(event) {
      if (!windowState.saving && canEdit(event) && confirm(event.series ? 'Excluir conforme o alcance selecionado?' : 'Excluir este evento da agenda?')) {
        submit({ operation: 'delete', provider: agendaId(event), id: event.id, ...seriesChange(event) });
      }
    }
    get('[data-delete]').onclick = () => removeEvent(editing);
    dialog.oncancel = event => { if (windowState.saving) event.preventDefault(); };
    get('[data-cancel]').onclick = () => dialog.close();
    const dayMenu = get('[data-day-actions]');
    bindMenu(dayMenu, dayMenu, () => dayActions(selectedDay));
    dayMenu.onclick = event => showMenu(event, dayMenu, dayActions(selectedDay));
    get('[data-new]').onclick = () => get('[data-view]').value === 'day'
      ? newSlotEvent(selectedDay) : edit(null, selectedDay);
    get('[data-today]').onclick = () => { selectedDay = anchor = new Date(); load(); };
    get('[data-reload]').onclick = initialize;
    get('[data-view]').onchange = () => {
      anchor = selectedDay;
      get('.calendar-scroll').scrollTop = 0;
      load();
    };
    for (const [selector, direction] of [['[data-prev]', -1], ['[data-next]', 1]]) {
      get(selector).onclick = () => {
        const view = get('[data-view]').value;
        anchor = view === 'month' ? new Date(anchor.getFullYear(), anchor.getMonth() + direction, 1)
          : step(anchor, (view === 'day' ? 1 : 7) * direction);
        get('.calendar-scroll').scrollTop = 0;
        selectedDay = anchor;
        load();
      };
    }
    const resizeSources = () => { sources.open = !compact.matches; };
    compact.addEventListener('change', resizeSources);
    mobile.addEventListener('change', paint);
    windowState.onClose = () => {
      searchRequest?.abort();
      compact.removeEventListener('change', resizeSources);
      mobile.removeEventListener('change', paint);
    };
    paint();
    initialize();
  }
  return { open: openCalendar, startReminders, stopReminders };
})();

document.querySelector('[data-open-calendar]').addEventListener('click', () => {
  try { CalendarApp.open(); } catch (error) { toast(error.message, true); }
});
