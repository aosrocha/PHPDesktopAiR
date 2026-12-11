'use strict';

async function renderMusicSettings(host) {
  host.textContent = 'Carregando opções…';
  let folders;
  try { ({folders} = await api('musicSettings')); }
  catch (error) { host.textContent = error.message; return; }
  if (!host.isConnected) return;
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<form class="karaoke-admin-form">
    <p>Adicione as pastas iniciais de MP3 e OGG. Em Grupos, permita o aplicativo Música e cada local no mesmo grupo.</p>
    <ul data-music-roots></ul>
    <div class="karaoke-folders"><fieldset><legend>Adicionar pasta</legend><button type="button" class="btn" data-add-root disabled>Adicionar à biblioteca</button></fieldset></div>
    <div class="admin-group-actions"><button class="btn primary" type="submit">Salvar</button></div>
  </form>`;
  const picker = host.querySelector('fieldset');
  const add = picker.querySelector('[data-add-root]');
  const roots = host.querySelector('[data-music-roots]');
  let folder = '';
  function renderFolders() {
    roots.replaceChildren(...folders.map(path => {
      const item = document.createElement('li');
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'btn';
      remove.textContent = 'Remover';
      remove.setAttribute('aria-label', 'Remover ' + path);
      remove.onclick = () => { folders = folders.filter(value => value !== path); renderFolders(); };
      item.append(path + ' ', remove);
      return item;
    }));
    add.disabled = !folder || folders.includes(folder) || folders.length >= 20;
  }
  bindLibraryFolderPicker(picker, 'musicFolders', 'Música', () => folder, value => { folder = value; renderFolders(); });
  picker.append(add);
  add.onclick = () => { if (!add.disabled) { folders.push(folder); renderFolders(); } };
  renderFolders();
  const form = host.querySelector('form'), save = form.querySelector('[type=submit]');
  form.onsubmit = async event => {
    event.preventDefault();
    if (save.disabled) return;
    save.disabled = true;
    try {
      ({folders} = await api('musicSettings', {method:'POST', data:{folders}}));
      renderFolders();
      toast('Pastas de Música salvas.');
      fileWindows.get('app:music')?.reloadLibrary();
    } catch (error) { toast(error.message, true); }
    finally { save.disabled = false; }
  };
}

function musicItemKey(item) {
  return item ? item.root + '/' + item.path : '';
}

function musicPlaylistTracks(tracks, playlist) {
  if (!playlist) return [];
  return tracks.filter(track => track.root === playlist.root && (!playlist.path || track.path.startsWith(playlist.path + '/')));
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
  const modes = ['VU digital estéreo', 'Espectro estéreo', 'VU analógico estéreo'];
  const leds = [
    {limit:0.30, color:'#329fff'},
    {limit:0.68, color:'#50e46c'},
    {limit:0.87, color:'#ffdc50'},
    {limit:1, color:'#ff5355'}
  ];
  let context, channels;
  let frame = 0, visible = true, mode = 0;

  function levelOf(channel) {
    // Byte PCM is centered on 128. RMS over the analyser window gives dBFS.
    channel.analyser.getByteTimeDomainData(channel.samples);
    let energy = 0;
    for (const value of channel.samples) {
      const sample = (value - 128) / 128;
      energy += sample * sample;
    }
    const db = 10 * Math.log10(energy / channel.samples.length);
    return Math.max(0, Math.min(1, (db + 54) / 54));
  }

  function drawAnalog(index, level, width, height) {
    const x = index * width / 2 + 2;
    const faceWidth = width / 2 - 4;
    const center = x + faceWidth / 2;
    const base = height - 16;
    const radius = Math.min(faceWidth * 0.47, height * 0.78);
    const dial = paint.createRadialGradient(center, height * 0.5, 5, center, height * 0.55, faceWidth * 0.68);
    dial.addColorStop(0, '#fff0b7');
    dial.addColorStop(0.65, '#efc870');
    dial.addColorStop(1, '#9a632d');
    paint.fillStyle = '#452d22';
    paint.fillRect(x, 2, faceWidth, height - 4);
    paint.fillStyle = dial;
    paint.fillRect(x + 4, 6, faceWidth - 8, height - 12);
    const angleAt = position => -2.48 + position * 1.82;
    function line(angle, inner, outer, color, weight) {
      paint.beginPath();
      paint.strokeStyle = color;
      paint.lineWidth = weight;
      paint.moveTo(center + Math.cos(angle) * inner, base + Math.sin(angle) * inner);
      paint.lineTo(center + Math.cos(angle) * outer, base + Math.sin(angle) * outer);
      paint.stroke();
    }
    paint.textAlign = 'center';
    paint.font = '10px system-ui';
    const scale = {0:'−54', 3:'−36', 6:'−18', 8:'−6', 9:'0'};
    for (let tick = 0; tick <= 9; tick++) {
      const angle = angleAt(tick / 9);
      const major = Object.hasOwn(scale, tick);
      const color = tick >= 8 ? '#a62b20' : '#4f301e';
      line(angle, radius - (major ? 8 : 5), radius, color, major ? 1.6 : 1);
      if (major) {
        paint.fillStyle = color;
        paint.fillText(scale[tick], center + Math.cos(angle) * (radius - 18), base + Math.sin(angle) * (radius - 18));
      }
    }
    paint.fillStyle = '#54351f';
    paint.font = 'bold 12px system-ui';
    paint.fillText(index === 0 ? 'VU L' : 'VU R', center, base - 12);
    line(angleAt(level), 0, radius - 3, '#952326', 2);
    paint.fillStyle = '#3b291e';
    paint.beginPath();
    paint.arc(center, base, 4, 0, Math.PI * 2);
    paint.fill();
    paint.textAlign = 'start';
  }

  function draw() {
    const {width, height} = canvas;
    const active = channels && context?.state === 'running' && !audio.paused && !audio.ended;
    paint.clearRect(0, 0, width, height);
    if (mode !== 2) {
      paint.fillStyle = '#111722';
      paint.fillRect(0, 0, width, height);
    }
    for (let index = 0; index < 2; index++) {
      const channel = channels?.[index];
      if (mode !== 1) {
        const level = active ? levelOf(channel) : 0;
        const speed = mode === 2 ? (level > levels[index] ? 0.28 : 0.12) : (level > levels[index] ? 0.8 : 0.18);
        levels[index] = active ? levels[index] + (level - levels[index]) * speed : 0;
      }
      if (mode === 2) {
        drawAnalog(index, levels[index], width, height);
        continue;
      }
      const row = height / 2;
      const y = index * row;
      const bar = (width - 25) / bands;
      paint.fillStyle = '#e1e9f8';
      paint.font = '600 14px system-ui';
      paint.fillText(index === 0 ? 'L' : 'R', 6, y + row / 2 + 5);
      if (mode === 1) {
        if (active) channel.analyser.getByteFrequencyData(channel.frequency);
        const step = (row - 8) / 12;
        for (let band = 0; band < bands; band++) {
          let peak = 0;
          if (active) {
            const [start, end] = channel.bounds[band];
            for (let bin = start; bin < end; bin++) peak = Math.max(peak, channel.frequency[bin]);
          }
          const lit = Math.round(peak / 255 * 12);
          for (let segment = 0; segment < 12; segment++) {
            paint.fillStyle = segment < lit ? leds.find(led => (segment + 1) / 12 <= led.limit).color : '#263145';
            paint.fillRect(23 + band * bar, y + row - 4 - (segment + 1) * step, bar - 2, step - 1.1);
          }
        }
      } else {
        const lit = Math.round(levels[index] * bands);
        for (let band = 0; band < bands; band++) {
          paint.fillStyle = band < lit ? leds.find(led => (band + 1) / bands <= led.limit).color : '#263145';
          paint.fillRect(23 + band * bar, y + (row - 18) / 2, bar - 2, 18);
        }
      }
    }
    if (active && visible) frame = requestAnimationFrame(draw);
  }

  function refresh() {
    cancelAnimationFrame(frame);
    if (visible && paint) draw();
  }

  function updateModeLabel() {
    label.textContent = modes[mode];
    control.setAttribute('aria-label', modes[mode] + '. Alternar para ' + modes[(mode + 1) % modes.length]);
  }

  function toggleMode() {
    if (control.disabled) return;
    mode = (mode + 1) % modes.length;
    updateModeLabel();
    refresh();
  }

  control.ondblclick = toggleMode;
  control.onclick = event => { if (event.detail === 0) toggleMode(); };
  if (!AudioContextClass || !paint) {
    control.disabled = true;
    label.textContent = 'Visualizador indisponível';
    return {prepare() {}, refresh() {}, setVisible() {}, close() {}};
  }
  updateModeLabel();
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
            const samples = new Uint8Array(analyser.fftSize);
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
          </div><p data-count></p><p data-cover-status role="status" hidden></p>
        </div>
        <button type="button" class="music-meter" data-meter title="Clique duas vezes para alternar entre VU digital, espectro e VU analógico">
          <span data-meter-mode>VU digital estéreo</span><canvas width="336" height="108" aria-hidden="true"></canvas>
        </button>
      </header>
      <label class="music-search">Buscar nesta playlist <input type="search" data-search></label>
      <p data-status role="status"></p>
      <div class="music-track-table"><table class="music-tracks">
        <thead><tr><th scope="col" aria-label="Número da faixa">#</th><th scope="col">Nome da faixa</th><th scope="col">Artista</th><th scope="col">Álbum</th><th scope="col">Ano</th></tr></thead>
        <tbody data-tracks></tbody>
      </table></div>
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
  const coverStatus = find('[data-cover-status]');
  let coverRequest, coverUrl;
  function coverError(message) {
    cover.hidden = true;
    coverStatus.textContent = message;
    coverStatus.hidden = false;
  }
  cover.onerror = () => {
    if (coverUrl && cover.getAttribute('src') === coverUrl) coverError('O navegador não conseguiu abrir a capa.');
  };

  function clearCover() {
    coverRequest?.abort();
    cover.removeAttribute('src');
    if (coverUrl) URL.revokeObjectURL(coverUrl);
    coverUrl = null;
    cover.hidden = true;
    coverStatus.hidden = true;
  }

  async function loadCover(playlist) {
    clearCover();
    if (!playlist) return;
    const request = new AbortController();
    coverRequest = request;
    const params = new URLSearchParams({action:'musicCover', root:playlist.root, path:playlist.path});
    try {
      const response = await fetch(API + '?' + params, {signal:request.signal, cache:'no-store'});
      if (request.signal.aborted || response.status === 204) return;
      if (!response.ok) {
        const details = await response.json().catch(() => null);
        throw new Error(details?.error || 'Não foi possível carregar a capa (HTTP ' + response.status + ').');
      }
      const image = await response.blob();
      if (request.signal.aborted) return;
      if (image.type !== 'image/png') throw new Error('O servidor não retornou uma imagem PNG para a capa.');
      coverUrl = URL.createObjectURL(image);
      cover.src = coverUrl;
      cover.hidden = false;
    } catch (error) {
      if (!request.signal.aborted) coverError(error.message);
    }
  }
  let playlists = [], tracks = [], selected = '', queue = [], current = -1, playlistTracks = [];
  let libraryRequest = 0, closed = false;
  let shuffle = false, repeat = 'off', naturalOrder = [];
  const repeatModes = ['off','playlist','track'];
  const repeatLabels = {off:'Repetição desativada', playlist:'Repetir playlist', track:'Repetir faixa'};

  const state = registerFileWindow(key, {name:'Música'}, panel);
  mini.innerHTML = `<button type="button" class="btn music-mini-title" data-restore title="Abrir Música">♫ <span data-now></span></button>${musicTransport()}`;
  const miniRestore = mini.querySelector('[data-restore]');
  miniRestore.onclick = () => showFileWindow(state);
  state.minimizedFocus = miniRestore;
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
      button.disabled = !track && !playlistTracks.length;
      scope.querySelector('[data-prev]').disabled = !track || (current === 0 && audio.currentTime < 3 && repeat !== 'playlist');
      scope.querySelector('[data-next]').disabled = nextMusicTrack(queue.length, current, repeat) === -1;
    }
    syncTaskbar(panel.hidden);
    const duration = Number.isFinite(audio.duration) ? audio.duration : 0;
    seek.disabled = duration === 0;
    seek.max = duration;
    seek.value = duration ? audio.currentTime : 0;
    find('[data-elapsed]').textContent = clock(audio.currentTime);
    find('[data-duration]').textContent = clock(duration);
  }

  function syncTaskbar(minimized) {
    mini.hidden = closed || !minimized;
    state.task.hidden = minimized;
  }

  function markTrack() {
    for (const button of list.querySelectorAll('button')) {
      const playing = button.dataset.path === musicItemKey(queue[current]);
      if (playing) button.setAttribute('aria-current', 'true');
      else button.removeAttribute('aria-current');
      button.closest('tr').classList.toggle('music-current-track', playing);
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
    audio.src = API + '?' + new URLSearchParams({action:'musicStream', root:track.root, path:track.path});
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
    const playlist = playlists.find(item => musicItemKey(item) === selected);
    playlistTracks = musicPlaylistTracks(tracks, playlist);
    const query = search.value.trim().toLocaleLowerCase('pt-BR');
    const visibleTracks = playlistTracks.filter(track =>
      [track.path, track.name, track.artist, track.album, track.year].some(value => value?.toLocaleLowerCase('pt-BR').includes(query)));
    find('[data-title]').textContent = playlist?.name || 'Biblioteca';
    find('[data-count]').textContent = playlist ? `${visibleTracks.length} de ${playlistTracks.length} faixas` : '';
    find('[data-playlist-play]').disabled = !playlistTracks.length;
    const rows = document.createDocumentFragment();
    for (const [index, track] of visibleTracks.entries()) {
      const row = document.createElement('tr');
      row.insertCell().textContent = String(index + 1);
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.path = musicItemKey(track);
      button.textContent = track.name;
      row.insertCell().append(button);
      for (const value of [track.artist, track.album, track.year]) row.insertCell().textContent = value || '';
      row.onclick = () => startPlaylist(track);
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
      button.classList.toggle('music-root-playlist', playlist.path === '');
      if (playlist.path) button.style.paddingInlineStart = '1.3rem';
      if (selected === musicItemKey(playlist)) button.setAttribute('aria-current', 'true');
      button.onclick = () => {
        selected = musicItemKey(playlist);
        search.value = '';
        loadCover(playlist);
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
      if (!playlists.some(item => musicItemKey(item) === selected)) selected = musicItemKey(playlists[0]);
      status.textContent = library.partial ? 'Parte da biblioteca não pôde ser listada. Confira o tamanho da coleção e as permissões.'
        : !playlists.length ? 'Configure as pastas em Painel de Controle → Configuração de aplicativos → Opções de Música.'
        : !tracks.length ? 'Nenhuma faixa MP3 ou OGG encontrada.' : '';
    } catch (error) {
      if (closed || request !== libraryRequest) return;
      playlists = [];
      tracks = [];
      status.textContent = error.message;
    }
    loadCover(playlists.find(item => musicItemKey(item) === selected));
    renderPlaylists();
    renderTracks();
  }

  search.oninput = renderTracks;
  find('[data-playlist-play]').onclick = () => startPlaylist();
  find('[data-reload]').onclick = () => reloadLibrary(false);
  state.reloadLibrary = reloadLibrary;
  state.onHide = () => { syncTaskbar(true); visualizer.setVisible(false); };
  state.onShow = () => {
    syncTaskbar(false);
    visualizer.setVisible(true);
    search.focus({preventScroll:true});
    loadCover(playlists.find(item => musicItemKey(item) === selected));
  };
  state.onClose = () => {
    closed = true;
    clearCover();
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
