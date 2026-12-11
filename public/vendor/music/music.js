'use strict';

async function renderMusicSettings(host) {
  host.textContent = 'Carregando opções…';
  let folder;
  try { ({folder} = await api('musicSettings')); }
  catch (error) { host.textContent = error.message; return; }
  if (!host.isConnected) return;
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<form class="karaoke-admin-form">
    <p>Escolha a pasta da biblioteca MP3 e OGG. Em Grupos, permita o aplicativo Música e o local no mesmo grupo.</p>
    <div class="karaoke-folders"><fieldset><legend>Pasta da biblioteca</legend></fieldset></div>
    <div class="admin-group-actions"><button class="btn primary" type="submit">Salvar</button></div>
  </form>`;
  bindLibraryFolderPicker(host.querySelector('fieldset'), 'musicFolders', 'Música', () => folder, value => { folder = value; });
  const form = host.querySelector('form'), save = form.querySelector('[type=submit]');
  form.onsubmit = async event => {
    event.preventDefault();
    if (save.disabled) return;
    save.disabled = true;
    try {
      await api('musicSettings', {method:'POST', data:{folder}});
      toast('Pasta de Música salva.');
      fileWindows.get('app:music')?.reloadLibrary();
    } catch (error) { toast(error.message, true); }
    finally { save.disabled = false; }
  };
}

function musicTransport() {
  return `<button type="button" class="btn" data-prev aria-label="Faixa anterior" title="Faixa anterior">⏮</button>
    <button type="button" class="btn" data-play aria-label="Reproduzir" title="Reproduzir">▶</button>
    <button type="button" class="btn" data-next aria-label="Próxima faixa" title="Próxima faixa">⏭</button>`;
}

function openMusic() {
  const key = 'app:music';
  if (!appAvailable('music')) return;
  if (fileWindows.has(key)) { showFileWindow(fileWindows.get(key)); return; }

  const panel = document.createElement('section');
  panel.className = 'office-document native-app music-window';
  panel.hidden = true;
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Música');
  panel.innerHTML = `<header class="office-titlebar">
    <span class="office-brand"><span aria-hidden="true">♫</span><strong>Música</strong></span><span class="office-filename"></span>
    <button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
    <button type="button" class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
    <button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar Música">×</button>
  </header>
  <div class="music-layout">
    <aside class="music-library"><h2>Playlists</h2><nav data-playlists aria-label="Playlists por pasta"></nav>
      <button type="button" class="btn" data-reload>Atualizar biblioteca</button></aside>
    <section class="music-content" aria-label="Faixas da playlist">
      <header class="music-hero"><div><h2 data-title>Biblioteca</h2><p data-count></p></div>
        <button type="button" class="btn primary" data-playlist-play disabled>▶ Reproduzir playlist</button></header>
      <label class="music-search">Buscar nesta playlist <input type="search" data-search></label>
      <p data-status role="status"></p><ol class="music-tracks" data-tracks></ol>
    </section>
  </div>
  <footer class="music-controls">
    <div class="music-now"><span aria-hidden="true">♫</span><strong data-now>Nenhuma faixa em reprodução</strong></div>
    <div class="music-transport">${musicTransport()}</div>
    <div class="music-progress"><time data-elapsed>0:00</time><input type="range" data-seek min="0" max="0" step="0.1" value="0" aria-label="Posição da faixa" disabled><time data-duration>0:00</time></div>
    <label class="music-volume">Volume <input type="range" min="0" max="1" step="0.05" value="1" data-volume></label>
    <p data-playback-status role="status" hidden></p><audio preload="metadata"></audio>
  </footer>`;

  const mini = document.getElementById('musicMiniPlayer');
  const audio = panel.querySelector('audio');
  const find = selector => panel.querySelector(selector);
  const list = find('[data-tracks]'), search = find('[data-search]'), status = find('[data-status]');
  const seek = find('[data-seek]'), playbackStatus = find('[data-playback-status]');
  let playlists = [], tracks = [], selected = '', queue = [], current = -1, playlistTracks = [];
  let libraryRequest = 0, closed = false;

  const state = registerFileWindow(key, {name:'Música'}, panel);
  mini.innerHTML = `<button type="button" class="btn music-mini-title" data-restore title="Abrir Música">♫ <span data-now></span></button>${musicTransport()}`;
  mini.querySelector('[data-restore]').onclick = () => showFileWindow(state);
  const clock = seconds => {
    seconds = Number.isFinite(seconds) ? Math.floor(seconds) : 0;
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
  };

  function updatePlayback() {
    const track = queue[current], playing = track && !audio.paused && !audio.ended;
    for (const scope of [panel, mini]) {
      scope.querySelector('[data-now]').textContent = track?.name || 'Nenhuma faixa em reprodução';
      const button = scope.querySelector('[data-play]');
      button.textContent = playing ? '⏸' : '▶';
      button.title = playing ? 'Pausar' : 'Reproduzir';
      button.setAttribute('aria-label', button.title);
      button.disabled = !track && (scope === mini || !playlistTracks.length);
      scope.querySelector('[data-prev]').disabled = !track || (current === 0 && audio.currentTime < 3);
      scope.querySelector('[data-next]').disabled = !track || current >= queue.length - 1;
    }
    mini.hidden = closed || !panel.hidden || !track;
    const duration = Number.isFinite(audio.duration) ? audio.duration : 0;
    seek.disabled = duration === 0;
    seek.max = duration;
    seek.value = duration ? audio.currentTime : 0;
    find('[data-elapsed]').textContent = clock(audio.currentTime);
    find('[data-duration]').textContent = clock(duration);
  }

  function markTrack() {
    for (const button of list.querySelectorAll('button')) {
      if (button.dataset.path === queue[current]?.path) button.setAttribute('aria-current', 'true');
      else button.removeAttribute('aria-current');
    }
  }

  async function play() {
    playbackStatus.hidden = true;
    const source = audio.src;
    try { await audio.play(); }
    catch (error) {
      if (closed || error.name === 'AbortError' || source !== audio.src) return;
      playbackStatus.hidden = false;
      playbackStatus.textContent = 'Não foi possível reproduzir a faixa. Confira o arquivo e as permissões da biblioteca.';
      if (panel.hidden) toast(playbackStatus.textContent, true);
    }
  }

  function playTrack(index) {
    const track = queue[index];
    if (!track) return;
    current = index;
    audio.src = API + '?' + new URLSearchParams({action:'musicStream', path:track.path});
    markTrack();
    updatePlayback();
    play();
  }

  function startPlaylist(track = null) {
    if (!playlistTracks.length) return;
    queue = playlistTracks.slice();
    playTrack(track ? queue.indexOf(track) : 0);
  }

  for (const scope of [panel, mini]) {
    scope.querySelector('[data-play]').onclick = () => {
      if (current < 0) { startPlaylist(); return; }
      if (audio.paused || audio.ended) play();
      else audio.pause();
    };
    scope.querySelector('[data-prev]').onclick = () => {
      if (audio.currentTime >= 3) audio.currentTime = 0;
      else playTrack(current - 1);
    };
    scope.querySelector('[data-next]').onclick = () => playTrack(current + 1);
  }
  audio.addEventListener('ended', () => {
    if (current + 1 < queue.length) playTrack(current + 1);
    else updatePlayback();
  });
  for (const event of ['play','pause','timeupdate','durationchange','emptied']) {
    audio.addEventListener(event, () => { if (!closed) updatePlayback(); });
  }
  audio.addEventListener('error', () => {
    if (closed || !audio.hasAttribute('src') || !playbackStatus.hidden) return;
    playbackStatus.hidden = false;
    playbackStatus.textContent = 'A faixa está indisponível ou usa um codec incompatível.';
    if (panel.hidden) toast(playbackStatus.textContent, true);
  });
  seek.oninput = () => { audio.currentTime = Number(seek.value); };
  find('[data-volume]').oninput = event => { audio.volume = Number(event.target.value); };

  function renderTracks() {
    const playlist = playlists.find(item => item.path === selected);
    playlistTracks = tracks.filter(track => !selected || track.path.startsWith(selected + '/'));
    const query = search.value.trim().toLocaleLowerCase('pt-BR');
    const visibleTracks = playlistTracks.filter(track => track.path.toLocaleLowerCase('pt-BR').includes(query));
    find('[data-title]').textContent = playlist?.name || 'Biblioteca';
    find('[data-count]').textContent = playlist ? `${visibleTracks.length} de ${playlistTracks.length} faixas` : '';
    find('[data-playlist-play]').disabled = !playlistTracks.length;
    const rows = document.createDocumentFragment();
    for (const track of visibleTracks) {
      const row = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.path = track.path;
      const title = document.createElement('strong');
      title.textContent = track.name;
      const folder = document.createElement('small');
      folder.textContent = track.path.split('/').slice(0, -1).join(' / ');
      button.append(title, folder);
      button.onclick = () => startPlaylist(track);
      row.append(button);
      rows.append(row);
    }
    list.replaceChildren(rows);
    markTrack();
    updatePlayback();
  }

  function renderPlaylists() {
    const nav = find('[data-playlists]');
    nav.replaceChildren(...playlists.map(playlist => {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = playlist.path ? playlist.path.split('/').join(' / ') : playlist.name;
      if (selected === playlist.path) button.setAttribute('aria-current', 'true');
      button.onclick = () => {
        selected = playlist.path;
        search.value = '';
        renderPlaylists();
        renderTracks();
        [...nav.children].find(item => item.hasAttribute('aria-current'))?.focus();
      };
      return button;
    }));
  }

  async function reloadLibrary(reset = true) {
    const request = ++libraryRequest;
    if (reset) {
      queue = [];
      current = -1;
      audio.pause();
      audio.removeAttribute('src');
      audio.load();
      playbackStatus.hidden = true;
    }
    status.textContent = 'Carregando biblioteca…';
    try {
      const library = await api('musicLibrary');
      if (closed || request !== libraryRequest) return;
      ({playlists, tracks} = library);
      if (!playlists.some(item => item.path === selected)) selected = '';
      status.textContent = !playlists.length ? 'Configure a pasta em Painel de Controle → Configuração de aplicativos → Opções de Música.'
        : library.partial ? 'Parte da biblioteca não pôde ser listada. Confira o tamanho da coleção e as permissões.'
        : !tracks.length ? 'Nenhuma faixa MP3 ou OGG encontrada.' : '';
    } catch (error) {
      if (closed || request !== libraryRequest) return;
      playlists = [];
      tracks = [];
      status.textContent = error.message;
    }
    renderPlaylists();
    renderTracks();
  }

  search.oninput = renderTracks;
  find('[data-playlist-play]').onclick = () => startPlaylist();
  find('[data-reload]').onclick = () => reloadLibrary(false);
  state.reloadLibrary = reloadLibrary;
  state.onHide = () => { mini.hidden = !queue[current]; };
  state.onShow = () => { mini.hidden = true; search.focus({preventScroll:true}); };
  state.onClose = () => {
    closed = true;
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    mini.hidden = true;
    mini.replaceChildren();
  };
  updatePlayback();
  reloadLibrary(false);
}

document.querySelector('[data-open-music]').onclick = () => {
  try { openMusic(); }
  catch (error) { toast(error.message, true); }
};
