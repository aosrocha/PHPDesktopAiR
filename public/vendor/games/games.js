'use strict';

async function renderGamesSettings(host) {
  host.textContent = 'Carregando opções…';
  let folder;
  try { ({folder} = await api('gamesSettings')); }
  catch (error) { host.textContent = error.message; return; }
  if (!host.isConnected) return;
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<form class="karaoke-admin-form">
    <p>Escolha a pasta que contém as subpastas dos consoles. Em Grupos, permita o aplicativo Emuladores e o local no mesmo grupo.</p>
    <div class="karaoke-folders"><fieldset><legend>Biblioteca de ROMs</legend></fieldset></div>
    <div class="admin-group-actions"><button class="btn primary" type="submit">Salvar</button></div>
  </form>`;
  bindLibraryFolderPicker(host.querySelector('fieldset'), 'gamesFolders', 'Emuladores', () => folder, value => { folder = value; });
  const form = host.querySelector('form'), save = form.querySelector('[type=submit]');
  form.onsubmit = async event => {
    event.preventDefault();
    save.disabled = true;
    try {
      await api('gamesSettings', {method:'POST', data:{folder}});
      toast('Biblioteca de jogos salva.');
      fileWindows.get('app:games')?.reloadLibrary();
    } catch (error) { toast(error.message, true); }
    finally { save.disabled = false; }
  };
}

function openGames() {
  const key = 'app:games';
  if (!appAvailable('games')) return;
  if (fileWindows.has(key)) { showFileWindow(fileWindows.get(key)); return; }

  const panel = document.createElement('section');
  panel.className = 'office-document native-app games-window';
  panel.hidden = true;
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Emuladores');
  panel.innerHTML = `<header class="office-titlebar">
    <span class="office-brand"><span aria-hidden="true">🎮</span><strong>Emuladores</strong></span><span class="office-filename"></span>
    <button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
    <button type="button" class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
    <button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar Emuladores">×</button>
  </header>
  <section class="games-library">
    <aside class="games-consoles"><h2>Consoles</h2><nav aria-label="Consoles disponíveis"></nav></aside>
    <section class="games-content" aria-labelledby="games-heading">
      <div class="games-toolbar"><h2 id="games-heading">Biblioteca</h2>
        <button type="button" class="btn" data-refresh>Atualizar</button>
      </div>
      <input type="search" aria-label="Buscar jogos" placeholder="Buscar jogos">
      <p data-status role="status"></p>
      <div class="games-shelf">
        <div class="games-list" aria-label="Jogos do console"></div>
        <aside class="games-details" aria-label="Detalhes do jogo" hidden>
          <div class="games-cover"><span aria-hidden="true">🎮</span><img alt="" hidden></div>
          <h3></h3><p></p><button type="button" class="btn primary" data-play>▶ Jogar</button>
        </aside>
      </div>
    </section>
  </section>
  <section class="games-session" hidden>
    <div class="games-toolbar"><button type="button" class="btn" data-back>← Biblioteca</button><h2 data-game-title></h2></div>
    <div class="games-stage"></div>
  </section>`;
  const find = selector => panel.querySelector(selector);
  const library = find('.games-library'), session = find('.games-session'), stage = find('.games-stage');
  const consoles = find('nav'), games = find('.games-list'), status = find('[data-status]'), search = find('input');
  const details = find('.games-details'), artwork = details.querySelector('img');
  const win = registerFileWindow(key, {name:'Emuladores'}, panel);
  win.remoteHome = true;

  let systems = [], selected = '', request = 0, lastGame = '';
  const sizeFormat = new Intl.NumberFormat('pt-BR', {maximumFractionDigits:1});
  function endGame() {
    if (session.hidden) return;
    stage.replaceChildren();
    session.hidden = true;
    library.hidden = false;
    ([...games.children].find(button => button.dataset.file === lastGame) ||
      consoles.querySelector('[aria-pressed=true]') || find('[data-refresh]')).focus();
  }

  function launch(system, game) {
    lastGame = game.file;
    find('[data-game-title]').textContent = game.title;
    const player = document.createElement('iframe');
    player.title = 'Emulador de ' + system.label;
    player.allowFullscreen = true;
    player.allow = 'autoplay';
    player.onload = () => {
      if (activeFileWindow !== win) player.contentWindow.postMessage('pfm-games-pause', location.origin);
      else if (panel.contains(document.activeElement)) player.focus();
    };
    const color = getComputedStyle(panel).getPropertyValue('--theme-accent').trim();
    const core = game.core || system.core;
    const params = new URLSearchParams({folder:system.folder, core, file:game.file, title:game.title, id:game.id, color});
    if (system.firmware) params.set('firmware', system.firmware);
    if (['psp','dos'].includes(core)) {
      window.open('vendor/games/player.php?isolated=1#' + params, '_blank', 'noopener');
      return;
    }
    player.src = 'vendor/games/player.php#' + params;
    stage.replaceChildren(player);
    library.hidden = true;
    session.hidden = false;
    find('[data-back]').focus();
  }

  function preview(system, game) {
    details.hidden = !game;
    artwork.hidden = true;
    artwork.removeAttribute('src');
    if (!game) return;
    details.querySelector('h3').textContent = game.title;
    const size = game.size >= 1024 ** 2 ? sizeFormat.format(game.size / 1024 ** 2) + ' MiB' :
      sizeFormat.format(game.size / 1024) + ' KiB';
    details.querySelector('p').textContent = system.label + ' · ' + size;
    details.querySelector('[data-play]').onclick = () => launch(system, game);
    artwork.onload = () => { artwork.hidden = false; };
    artwork.onerror = () => { artwork.hidden = true; };
    if (game.hasCover) artwork.src = API + '?' + new URLSearchParams({action:'gamesCover', folder:system.folder, file:game.file});
  }

  function selectConsole(entry, button) {
    if (entry.folder !== selected) {
      selected = entry.folder;
      search.value = '';
      for (const consoleButton of consoles.children) {
        consoleButton.setAttribute('aria-pressed', String(consoleButton === button));
      }
      renderGames();
    }
    button.focus();
    button.scrollIntoView({block:'nearest', inline:'nearest'});
  }

  function renderConsoles() {
    const restoreFocus = consoles.contains(document.activeElement);
    consoles.replaceChildren(...systems.map(entry => {
      const button = document.createElement('button');
      button.type = 'button';
      button.setAttribute('aria-pressed', String(entry.folder === selected));
      button.textContent = entry.label;
      const tally = document.createElement('span');
      tally.textContent = entry.games.length;
      button.append(tally);
      button.onclick = () => selectConsole(entry, button);
      return button;
    }));
    if (restoreFocus) consoles.querySelector('[aria-pressed=true]')?.focus();
  }

  function renderGames() {
    const system = systems.find(entry => entry.folder === selected);
    find('#games-heading').textContent = system?.label || 'Biblioteca';
    const query = search.value.trim().toLocaleLowerCase('pt-BR');
    const matches = system?.games.filter(game => game.title.toLocaleLowerCase('pt-BR').includes(query)) || [];
    search.disabled = !system;
    status.textContent = !system ? 'Nenhum jogo disponível na biblioteca para esta conta.' :
      matches.length === 0 ? 'Nenhum jogo encontrado.' : '';
    games.replaceChildren(...matches.map(game => {
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.file = game.file;
      const title = document.createElement('span');
      title.textContent = game.title;
      const type = document.createElement('small');
      type.textContent = game.file.split('.').pop().toUpperCase();
      button.append(title, type);
      button.onfocus = () => preview(system, game);
      button.onclick = () => launch(system, game);
      return button;
    }));
    preview(system, matches[0]);
  }

  async function reload() {
    const current = ++request;
    find('[data-refresh]').disabled = true;
    status.textContent = 'Carregando biblioteca…';
    try {
      const result = await api('gamesCatalog');
      if (request !== current) return;
      systems = result.systems;
      if (!systems.some(entry => entry.folder === selected)) selected = systems[0]?.folder || '';
      renderConsoles();
      renderGames();
    } catch (error) {
      if (request === current) status.textContent = error.message;
    } finally {
      if (request === current) find('[data-refresh]').disabled = false;
    }
  }

  function goBack() {
    if (document.fullscreenElement && panel.contains(document.fullscreenElement)) {
      document.exitFullscreen().catch(() => {});
    } else if (!session.hidden) {
      endGame();
    } else {
      hideFileWindow(win);
      focusDesktopLauncher();
    }
  }

  library.addEventListener('pointerdown', event => {
    if (!event.target.closest('button,input')) {
      event.preventDefault();
      consoles.querySelector('[aria-pressed=true]')?.focus();
    }
  });

  panel.addEventListener('keydown', event => {
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    const editing = event.target === search;
    if (['Escape','BrowserBack','GoBack','Back','NavigateBackward'].includes(event.key) ||
        (!editing && event.key === 'Backspace')) {
      event.preventDefault();
      if (!event.repeat) goBack();
      return;
    }
    if (editing || library.hidden || !['ArrowDown','ArrowUp','ArrowLeft','ArrowRight'].includes(event.key)) return;
    event.preventDefault();
    const current = consoles.querySelector('[aria-pressed=true]');
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      const next = event.key === 'ArrowLeft' ? current?.previousElementSibling : current?.nextElementSibling;
      if (next) next.click();
      else current?.focus();
      return;
    }
    const gameFocused = games.contains(event.target);
    const next = event.key === 'ArrowUp'
      ? (gameFocused ? event.target.previousElementSibling : null) || current
      : (gameFocused ? event.target.nextElementSibling : games.firstElementChild);
    next?.focus();
  });

  window.addEventListener('message', playerMessage);
  function playerMessage(event) {
    if (event.origin !== location.origin || event.source !== stage.querySelector('iframe')?.contentWindow) return;
    if (event.data === 'pfm-games-exit') endGame();
    if (event.data === 'pfm-games-back' && activeFileWindow === win) goBack();
    if (event.data === 'pfm-games-home' && activeFileWindow === win) {
      if (document.fullscreenElement && panel.contains(document.fullscreenElement)) {
        document.exitFullscreen().catch(() => {});
      }
      hideFileWindow(win);
      showDesktopGroup(null);
    }
  }

  find('[data-back]').onclick = endGame;
  find('[data-refresh]').onclick = reload;
  search.oninput = renderGames;
  win.onHide = () => stage.querySelector('iframe')?.contentWindow.postMessage('pfm-games-pause', location.origin);
  win.onShow = () => {
    const player = stage.querySelector('iframe');
    player?.contentWindow.postMessage('pfm-games-resume', location.origin);
    (player || consoles.querySelector('[aria-pressed=true]') || find('[data-refresh]')).focus();
  };
  win.onClose = () => {
    request++;
    stage.replaceChildren();
    window.removeEventListener('message', playerMessage);
  };
  win.reloadLibrary = reload;
  reload();
}

document.querySelector('[data-open-games]').onclick = () => {
  try { openGames(); }
  catch (error) { toast(error.message, true); }
};

document.querySelector('[data-open-lhasa]').onclick = () => {
  const key = 'app:lhasa';
  if (!appAvailable('lhasa')) return;
  const existing = fileWindows.get(key);
  if (existing) { showFileWindow(existing); return; }

  try {
    const name = 'Aventura do Lhasa no Nepal';
    const panel = document.createElement('section');
    panel.className = 'office-document native-app';
    panel.hidden = true;
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', name);
    panel.innerHTML = `<header class="office-titlebar">
      <span class="office-brand"><img class="app-glyph" width="24" height="24" src="vendor/games/lhasa-icon.webp" alt=""><strong>Aventura do Lhasa no Nepal</strong></span>
      <span class="office-filename"></span>
      <button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
      <button type="button" class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
      <button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar">×</button>
    </header>
    <iframe title="Aventura do Lhasa no Nepal" sandbox="allow-scripts" allowfullscreen></iframe>`;
    const frame = panel.querySelector('iframe');
    const win = registerFileWindow(key, {name}, panel);
    win.remoteHome = true;
    const send = message => frame.contentWindow?.postMessage(message, '*');
    win.onHide = () => send('pfm-lhasa-pause');
    win.onShow = () => { send('pfm-lhasa-resume'); frame.focus(); };
    frame.onload = () => {
      if (activeFileWindow === win) frame.focus();
      else send('pfm-lhasa-pause');
    };
    function onHome(event) {
      if (event.origin !== 'null' || event.source !== frame.contentWindow ||
          event.data !== 'pfm-lhasa-home' || activeFileWindow !== win) return;
      if (document.fullscreenElement && panel.contains(document.fullscreenElement)) {
        document.exitFullscreen().catch(() => {});
      }
      hideFileWindow(win);
      showDesktopGroup(null);
    }
    window.addEventListener('message', onHome);
    win.onClose = () => window.removeEventListener('message', onHome);
    frame.src = 'vendor/games/aventura-lhasa-nepal.html';
  } catch (error) {
    toast(error.message, true);
  }
};
