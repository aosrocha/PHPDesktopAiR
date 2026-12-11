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

function shuffleMusicTracks(tracks) {
  const order = tracks.slice();
  for (let index = order.length - 1; index > 0; index--) {
    const other = Math.floor(Math.random() * (index + 1));
    [order[index], order[other]] = [order[other], order[index]];
  }
  return order;
}

function nextMusicTrack(length, current, repeat, automatic = false) {
  if (current < 0) return -1;
  if (automatic && repeat === 'track') return current;
  if (current + 1 < length) return current + 1;
  return repeat === 'playlist' ? 0 : -1;
}

function createMusicVisualizer(audio, control) {
  const canvas = control.querySelector('canvas');
  const paint = canvas.getContext('2d');
  const label = control.querySelector('[data-meter-mode]');
  const AudioContextClass = window.AudioContext || window.webkitAudioContext;
  const bands = 30;
  const levels = [0, 0];
  let context, channels;
  let frame = 0, visible = true, spectrum = false;

  function draw() {
    if (!paint) return;
    const {width, height} = canvas;
    paint.clearRect(0, 0, width, height);
    const active = channels && context?.state === 'running' && !audio.paused && !audio.ended;
    const colors = getComputedStyle(control);
    const ink = colors.color;
    const track = colors.getPropertyValue('--music-meter-track').trim();
    const accent = colors.getPropertyValue('--music-meter-accent').trim();
    for (let index = 0; index < 2; index++) {
      const y = index * height / 2;
      const channel = channels?.[index];
      paint.fillStyle = ink;
      paint.font = '600 16px system-ui';
      paint.fillText(index === 0 ? 'L' : 'R', 2, y + 26);
      const span = width - 24;
      if (spectrum) {
        if (active) channel.analyser.getByteFrequencyData(channel.frequency);
        const bar = span / bands;
        for (let band = 0; band < bands; band++) {
          let peak = 0;
          if (active) {
            const [start, end] = channel.bounds[band];
            for (let bin = start; bin < end; bin++) peak = Math.max(peak, channel.frequency[bin]);
          }
          const size = Math.max(2, peak / 255 * 32);
          paint.fillStyle = peak ? ink : track;
          paint.fillRect(23 + band * bar, y + 38 - size, bar - 2, size);
        }
      } else {
        let level = 0;
        if (active) {
          channel.analyser.getFloatTimeDomainData(channel.samples);
          let energy = 0;
          for (const sample of channel.samples) energy += sample * sample;
          const db = 10 * Math.log10(energy / channel.samples.length);
          level = Math.max(0, Math.min(1, (db + 60) / 60));
        }
        levels[index] = active ? Math.max(level, levels[index] * 0.86) : 0;
        const bar = span / bands;
        for (let band = 0; band < bands; band++) {
          paint.fillStyle = levels[index] * bands >= band + 1 ? (band >= 25 ? accent : ink) : track;
          paint.fillRect(23 + band * bar, y + 13, bar - 2, 17);
        }
      }
    }
    if (active && visible) frame = requestAnimationFrame(draw);
  }

  function refresh() {
    cancelAnimationFrame(frame);
    if (visible) draw();
  }

  function toggleMode() {
    spectrum = !spectrum;
    label.textContent = spectrum ? 'Espectro estéreo' : 'VU estéreo';
    control.setAttribute('aria-label', label.textContent + '. Alternar para ' + (spectrum ? 'VU' : 'espectro'));
    refresh();
  }

  control.ondblclick = toggleMode;
  control.onclick = event => { if (event.detail === 0) toggleMode(); };
  if (!AudioContextClass || !paint) {
    control.disabled = true;
    label.textContent = 'Visualizador indisponível';
    return {prepare() {}, refresh() {}, setVisible() {}, close() {}};
  }
  control.setAttribute('aria-label', 'VU estéreo. Alternar para espectro');
  refresh();

  return {
    prepare() {
      if (control.disabled) return;
      if (!context) {
        try {
          context = new AudioContextClass();
          const stereo = context.createGain();
          stereo.channelCount = 2;
          stereo.channelCountMode = 'explicit';
          const splitter = context.createChannelSplitter(2);
          stereo.connect(splitter);
          channels = Array.from({length:2}, (_, index) => {
            const analyser = context.createAnalyser();
            analyser.fftSize = 2048;
            splitter.connect(analyser, index);
            const frequency = new Uint8Array(analyser.frequencyBinCount);
            const samples = new Float32Array(analyser.fftSize);
            const binFor = band => Math.floor(45 * (Math.min(16000, context.sampleRate / 2) / 45) ** (band / bands)
              * analyser.fftSize / context.sampleRate);
            const bounds = Array.from({length:bands}, (_, band) => {
              const start = Math.min(frequency.length - 1, binFor(band));
              return [start, Math.min(frequency.length, Math.max(start + 1, binFor(band + 1)))];
            });
            return {analyser, frequency, samples, bounds};
          });
          const source = context.createMediaElementSource(audio);
          source.connect(context.destination);
          source.connect(stereo);
          context.onstatechange = refresh;
        } catch {
          channels = null;
          context?.close().catch(() => {});
          context = null;
          control.disabled = true;
          label.textContent = 'Visualizador indisponível';
        }
      }
      if (context?.state === 'suspended') context.resume().catch(() => {});
    },
    refresh,
    setVisible(value) { visible = value; refresh(); },
    close() {
      visible = false;
      refresh();
      if (context) {
        context.onstatechange = null;
        context.close().catch(() => {});
      }
    }
  };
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
      <header class="music-hero">
        <div class="music-cd-case" aria-hidden="true"><span>♫</span><img data-cover alt="" hidden></div>
        <div class="music-playlist-heading">
          <div class="music-playlist-title"><h2 data-title>Biblioteca</h2>
            <button type="button" class="btn primary music-playlist-play" data-playlist-play aria-label="Reproduzir playlist" title="Reproduzir playlist" disabled>▶</button>
          </div><p data-count></p>
        </div>
        <button type="button" class="music-meter" data-meter title="Clique duas vezes para alternar entre VU e espectro">
          <span data-meter-mode>VU estéreo</span><canvas width="336" height="84" aria-hidden="true"></canvas>
        </button>
      </header>
      <label class="music-search">Buscar nesta playlist <input type="search" data-search></label>
      <p data-status role="status"></p><ol class="music-tracks" data-tracks></ol>
    </section>
  </div>
  <footer class="music-controls">
    <div class="music-now"><span aria-hidden="true">♫</span><strong data-now>Nenhuma faixa em reprodução</strong></div>
    <div class="music-transport">
      <button type="button" class="btn music-mode" data-shuffle aria-pressed="false" aria-label="Reprodução aleatória" title="Reprodução aleatória">⤨</button>
      ${musicTransport()}
      <button type="button" class="btn music-mode" data-repeat aria-label="Repetição desativada" title="Repetição desativada">↻<small aria-hidden="true"></small></button>
    </div>
    <div class="music-progress"><time data-elapsed>0:00</time><input type="range" data-seek min="0" max="0" step="0.1" value="0" aria-label="Posição da faixa" disabled><time data-duration>0:00</time></div>
    <label class="music-volume">Volume <input type="range" min="0" max="1" step="0.05" value="1" data-volume></label>
    <p data-playback-status role="status" hidden></p><audio preload="metadata"></audio>
  </footer>`;

  const mini = document.getElementById('musicMiniPlayer');
  const audio = panel.querySelector('audio');
  const find = selector => panel.querySelector(selector);
  const list = find('[data-tracks]'), search = find('[data-search]'), status = find('[data-status]');
  const seek = find('[data-seek]'), playbackStatus = find('[data-playback-status]');
  const visualizer = createMusicVisualizer(audio, find('[data-meter]'));
  const cover = find('[data-cover]'), shuffleButton = find('[data-shuffle]'), repeatButton = find('[data-repeat]');
  cover.onerror = () => { cover.hidden = true; };
  let playlists = [], tracks = [], selected = '', queue = [], current = -1, playlistTracks = [];
  let libraryRequest = 0, closed = false;
  let shuffle = false, repeat = 'off', naturalOrder = [];
  const repeatModes = ['off','playlist','track'];
  const repeatLabels = {off:'Repetição desativada', playlist:'Repetir playlist', track:'Repetir faixa'};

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
      scope.querySelector('[data-prev]').disabled = !track || (current === 0 && audio.currentTime < 3 && repeat !== 'playlist');
      scope.querySelector('[data-next]').disabled = nextMusicTrack(queue.length, current, repeat) === -1;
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
    visualizer.prepare();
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
    naturalOrder = playlistTracks.slice();
    queue = shuffle
      ? (track ? [track, ...shuffleMusicTracks(naturalOrder.filter(item => item !== track))] : shuffleMusicTracks(naturalOrder))
      : naturalOrder.slice();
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
      else playTrack(current > 0 ? current - 1 : repeat === 'playlist' ? queue.length - 1 : -1);
    };
    scope.querySelector('[data-next]').onclick = () => playTrack(nextMusicTrack(queue.length, current, repeat));
  }
  shuffleButton.onclick = () => {
    shuffle = !shuffle;
    shuffleButton.setAttribute('aria-pressed', String(shuffle));
    if (current >= 0) {
      const track = queue[current];
      queue = shuffle
        ? queue.slice(0, current + 1).concat(shuffleMusicTracks(queue.slice(current + 1)))
        : naturalOrder.slice();
      current = queue.indexOf(track);
    }
    updatePlayback();
  };
  repeatButton.onclick = () => {
    repeat = repeatModes[(repeatModes.indexOf(repeat) + 1) % repeatModes.length];
    repeatButton.title = repeatLabels[repeat];
    repeatButton.setAttribute('aria-label', repeatLabels[repeat]);
    repeatButton.dataset.mode = repeat;
    repeatButton.querySelector('small').textContent = repeat === 'track' ? '1' : '';
    updatePlayback();
  };
  for (const event of ['playing','pause','ended','emptied','waiting']) {
    audio.addEventListener(event, visualizer.refresh);
  }
  audio.addEventListener('ended', () => {
    const next = nextMusicTrack(queue.length, current, repeat, true);
    if (next < 0) updatePlayback();
    else if (next === current) { audio.currentTime = 0; play(); }
    else playTrack(next);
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
    const coverUrl = playlist?.hasCover ? API + '?' + new URLSearchParams({action:'musicCover', path:playlist.path}) : '';
    if (!coverUrl) {
      cover.hidden = true;
      cover.removeAttribute('src');
    } else if (cover.getAttribute('src') !== coverUrl) {
      cover.hidden = false;
      cover.src = coverUrl;
    }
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
      naturalOrder = [];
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
      cover.removeAttribute('src');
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
  state.onHide = () => { mini.hidden = !queue[current]; visualizer.setVisible(false); };
  state.onShow = () => { mini.hidden = true; visualizer.setVisible(true); search.focus({preventScroll:true}); };
  state.onClose = () => {
    closed = true;
    visualizer.close();
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    mini.hidden = true;
    mini.replaceChildren();
  };
  visualizer.setVisible(!panel.hidden);
  updatePlayback();
  reloadLibrary(false);
}

document.querySelector('[data-open-music]').onclick = () => {
  try { openMusic(); }
  catch (error) { toast(error.message, true); }
};
