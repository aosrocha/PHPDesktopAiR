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

function musicRecordHue(key) {
  let hash = 2166136261;
  for (let index = 0; index < key.length; index++) {
    hash = Math.imul(hash ^ key.charCodeAt(index), 16777619);
  }
  return (hash >>> 0) % 360;
}

function musicTrackArtwork(track) {
  const art = document.createElement('span');
  art.className = 'music-track-art';
  art.setAttribute('aria-hidden', 'true');
  art.style.setProperty('--record-hue', musicRecordHue(musicItemKey(track)));
  const record = document.createElement('span');
  record.className = 'music-track-record';
  art.append(record);
  if (/\.mp3$/i.test(track.path)) {
    const image = document.createElement('img');
    image.alt = '';
    image.loading = 'lazy';
    image.decoding = 'async';
    image.onload = () => art.classList.add('has-embedded-art');
    image.onerror = () => image.remove();
    image.src = API + '?' + new URLSearchParams({action:'musicTrackArtwork', root:track.root, path:track.path});
    art.append(image);
  }
  return art;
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
  const modes = ['VU digital estéreo', 'Espectro estéreo', 'VU analógico estéreo',
    'Osciloscópio estéreo', 'Espectro circular', 'Vectorscópio estéreo'];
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

  function bandPeak(channel, band) {
    const [start, end] = channel.bounds[band];
    let peak = 0;
    for (let bin = start; bin < end; bin++) peak = Math.max(peak, channel.frequency[bin]);
    return peak;
  }

  function drawScope(width, height, active) {
    const colors = ['#58ccff', '#76f7a1'];
    for (let index = 0; index < 2; index++) {
      const row = height / 2;
      const center = index * row + row / 2;
      const samples = channels?.[index].samples;
      if (active) channels[index].analyser.getByteTimeDomainData(samples);
      paint.strokeStyle = '#334262';
      paint.lineWidth = 1;
      paint.beginPath();
      paint.moveTo(22, center);
      paint.lineTo(width - 8, center);
      paint.stroke();
      paint.fillStyle = colors[index];
      paint.font = '600 14px system-ui';
      paint.fillText(index ? 'R' : 'L', 6, center + 5);
      paint.strokeStyle = colors[index];
      paint.lineWidth = 1.8;
      paint.beginPath();
      for (let point = 0; point <= 384; point++) {
        const value = active ? (samples[Math.round(point / 384 * (samples.length - 1))] - 128) / 128 : 0;
        const x = 24 + point / 384 * (width - 34);
        const y = center - value * row * .43;
        if (point === 0) paint.moveTo(x, y);
        else paint.lineTo(x, y);
      }
      paint.stroke();
    }
  }

  function drawCircular(width, height, active) {
    const cx = width / 2, cy = height / 2;
    const radius = Math.min(width, height) * .43;
    const inner = radius * .35;
    for (let index = 0; index < 2; index++) {
      const channel = channels?.[index];
      if (active) channel.analyser.getByteFrequencyData(channel.frequency);
      paint.lineWidth = Math.max(1.3, radius * .038);
      for (let band = 0; band < bands; band++) {
        const angle = -Math.PI / 2 + (index ? 1 : -1) * Math.PI * (band + .5) / bands;
        const peak = active ? bandPeak(channel, band) / 255 : 0;
        const outer = inner + Math.max(2, peak * (radius - inner));
        paint.strokeStyle = peak ? 'hsl(' + ((index ? 132 : 220) + band * 2) + ' 88% 65%)' : '#334262';
        paint.beginPath();
        paint.moveTo(cx + Math.cos(angle) * inner, cy + Math.sin(angle) * inner);
        paint.lineTo(cx + Math.cos(angle) * outer, cy + Math.sin(angle) * outer);
        paint.stroke();
      }
    }
    paint.fillStyle = '#e1e9f8';
    paint.font = '600 14px system-ui';
    paint.textAlign = 'center';
    paint.fillText('L · R', cx, cy + 5);
    paint.textAlign = 'start';
  }

  function drawVectorscope(width, height, active) {
    const cx = width / 2, cy = height / 2;
    const radius = Math.min(width, height) * .43;
    paint.strokeStyle = '#344764';
    paint.lineWidth = 1;
    paint.beginPath();
    paint.arc(cx, cy, radius, 0, Math.PI * 2);
    paint.moveTo(cx - radius, cy);
    paint.lineTo(cx + radius, cy);
    paint.moveTo(cx, cy - radius);
    paint.lineTo(cx, cy + radius);
    paint.stroke();
    paint.strokeStyle = '#76f7bd';
    paint.fillStyle = '#76f7bd';
    if (!active) {
      paint.fillRect(cx - 1, cy - 1, 2, 2);
      return;
    }
    for (const channel of channels) channel.analyser.getByteTimeDomainData(channel.samples);
    paint.beginPath();
    for (let point = 0; point < channels[0].samples.length; point += 3) {
      const left = (channels[0].samples[point] - 128) / 128;
      const right = (channels[1].samples[point] - 128) / 128;
      const x = cx + (left - right) * radius / 2;
      const y = cy - (left + right) * radius / 2;
      if (point === 0) paint.moveTo(x, y);
      else paint.lineTo(x, y);
    }
    paint.stroke();
  }

  function draw() {
    const box = canvas.getBoundingClientRect();
    const cssWidth = box.width || 336;
    const cssHeight = box.height || 108;
    const pixelRatio = Math.min(window.devicePixelRatio || 1, 2, 2200 / Math.max(cssWidth, cssHeight));
    const pixelWidth = Math.max(1, Math.round(cssWidth * pixelRatio));
    const pixelHeight = Math.max(1, Math.round(cssHeight * pixelRatio));
    if (canvas.width !== pixelWidth) canvas.width = pixelWidth;
    if (canvas.height !== pixelHeight) canvas.height = pixelHeight;
    const width = Math.max(336, Math.min(900, cssWidth));
    const height = width * cssHeight / cssWidth;
    paint.setTransform(pixelWidth / width, 0, 0, pixelHeight / height, 0, 0);
    const active = channels && context?.state === 'running' && !audio.paused && !audio.ended;
    paint.clearRect(0, 0, width, height);
    paint.fillStyle = '#111722';
    paint.fillRect(0, 0, width, height);
    if (mode === 3) drawScope(width, height, active);
    else if (mode === 4) drawCircular(width, height, active);
    else if (mode === 5) drawVectorscope(width, height, active);
    else drawMeters(width, height, active);
    if (active && visible) frame = requestAnimationFrame(draw);
  }

  function drawMeters(width, height, active) {
    for (let index = 0; index < 2; index++) {
      const channel = channels?.[index];
      if (mode !== 1) {
        const level = active ? levelOf(channel) : 0;
        const speed = mode === 2 ? (level > levels[index] ? 0.28 : 0.12) : (level > levels[index] ? 0.8 : 0.18);
        levels[index] = active ? levels[index] + (level - levels[index]) * speed : 0;
      }
      if (mode === 2) {
        const faceHeight = Math.min(height, width * .38);
        paint.save();
        paint.translate(0, (height - faceHeight) / 2);
        drawAnalog(index, levels[index], width, faceHeight);
        paint.restore();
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
          const peak = active ? bandPeak(channel, band) : 0;
          const lit = Math.round(peak / 255 * 12);
          for (let segment = 0; segment < 12; segment++) {
            paint.fillStyle = segment < lit ? leds.find(led => (segment + 1) / 12 <= led.limit).color : '#263145';
            paint.fillRect(23 + band * bar, y + row - 4 - (segment + 1) * step, bar - 2, step - 1.1);
          }
        }
      } else {
        const lit = Math.round(levels[index] * bands);
        const thickness = Math.max(12, Math.min(55, row * .35));
        for (let band = 0; band < bands; band++) {
          paint.fillStyle = band < lit ? leds.find(led => (band + 1) / bands <= led.limit).color : '#263145';
          paint.fillRect(23 + band * bar, y + (row - thickness) / 2, bar - 2, thickness);
        }
      }
    }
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
  control.onclick = event => { if (event.detail === 0 || event.pointerType === 'touch') toggleMode(); };
  if (!AudioContextClass || !paint) {
    control.disabled = true;
    label.textContent = 'Visualizador indisponível';
    return {prepare() {}, refresh() {}, setVisible() {}, close() {}};
  }
  const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(refresh) : null;
  observer?.observe(canvas);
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
      observer?.disconnect();
      visible = false;
      refresh();
      if (context) {
        context.onstatechange = null;
        context.close().catch(() => {});
      }
    }
  };
}

function bindMusicTagEditor(dialog, onSaved) {
  const form = dialog.querySelector('form');
  const status = dialog.querySelector('[data-tags-status]');
  const tabs = [...dialog.querySelectorAll('[role=tab]')];
  const save = dialog.querySelector('[type=submit]');
  const cancel = dialog.querySelector('[data-tags-cancel]');
  const cover = form.elements.coverFile;
  const remove = form.elements.removeCover;
  const preview = dialog.querySelector('[data-tags-cover]');
  const fields = ['title','artist','album','albumArtist','year','trackNumber','discNumber','genre','lyrics'];
  let session, revision, existingCover;
  function selectTab(tab) {
    for (const button of tabs) {
      const active = tab === button;
      button.setAttribute('aria-selected', String(active));
      button.tabIndex = active ? 0 : -1;
      dialog.querySelector('#' + button.getAttribute('aria-controls')).hidden = !active;
    }
  }
  for (const tab of tabs) {
    tab.onclick = () => selectTab(tab);
    tab.onkeydown = event => {
      if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
      event.preventDefault();
      const next = event.key === 'Home' ? tabs[0] : event.key === 'End' ? tabs.at(-1) : tabs.find(button => button !== tab);
      selectTab(next);
      next.focus();
    };
  }
  function resetPreview() {
    preview.hidden = !existingCover || remove.checked;
    if (existingCover) preview.src = existingCover;
    else preview.removeAttribute('src');
  }
  remove.onchange = () => { if (remove.checked) cover.value = ''; resetPreview(); };
  cover.onchange = () => { if (cover.files.length) remove.checked = false; resetPreview(); };
  cancel.onclick = () => dialog.close();
  dialog.oncancel = event => { if (cancel.disabled) event.preventDefault(); };

  form.onsubmit = async event => {
    event.preventDefault();
    if (save.disabled || !revision) return;
    const editing = session;
    const data = {root:editing.root, path:editing.path, revision};
    for (const name of fields) data[name] = form.elements[name].value;
    data.coverAction = remove.checked ? 'remove' : cover.files.length ? 'replace' : 'keep';
    save.disabled = cancel.disabled = true;
    status.textContent = 'Salvando tags…';
    try {
      if (data.coverAction === 'replace') {
        const file = cover.files[0];
        if (!['image/png','image/jpeg'].includes(file.type) || file.size > 2 * 1024 * 1024) {
          throw new Error('Escolha uma capa PNG ou JPEG de até 2 MiB.');
        }
        data.cover = await new Promise((resolve, reject) => {
          const reader = new FileReader();
          reader.onload = () => resolve(reader.result);
          reader.onerror = () => reject(new Error('Não foi possível ler a imagem.'));
          reader.readAsDataURL(file);
        });
      }
      await api('musicSaveTrackTags', {method:'POST', data});
      dialog.close();
      if (dialog.isConnected) { toast('Tags salvas no MP3.'); onSaved(); }
    } catch (error) {
      if (dialog.open) status.textContent = error.message;
    } finally {
      save.disabled = cancel.disabled = false;
    }
  };

  return async track => {
    if (dialog.open) return;
    session = {...track};
    const editing = session;
    revision = null;
    existingCover = null;
    form.reset();
    resetPreview();
    selectTab(tabs[0]);
    dialog.querySelector('h2').textContent = 'Editar tags · ' + track.name;
    save.disabled = true;
    status.textContent = 'Lendo tags do MP3…';
    dialog.showModal();
    try {
      const params = new URLSearchParams({action:'musicTrackTags', root:track.root, path:track.path});
      const result = await fetchJson('?' + params);
      if (!dialog.open || session !== editing) return;
      for (const name of fields) form.elements[name].value = result.fields[name] ?? '';
      revision = result.revision;
      existingCover = result.cover;
      resetPreview();
      save.disabled = false;
      status.textContent = '';
    } catch (error) {
      if (dialog.open && session === editing) status.textContent = error.message;
    }
  };
}

function parseMusicLyrics(text) {
  const offset = Number(text.match(/^\s*\[offset:([+-]?\d+)\]/mi)?.[1] || 0) / 1000;
  const lines = [];
  for (const line of text.split(/\r?\n/)) {
    const stamps = [...line.matchAll(/\[(\d{1,4}):(\d{2})(?:[.:](\d{1,3}))?\]/g)];
    const words = line.replace(/^(?:\s*\[\d{1,4}:\d{2}(?:[.:]\d{1,3})?\])+/, '').trim();
    for (const [, minutes, seconds, fraction] of stamps) {
      lines.push({time:Math.max(0, Number(minutes) * 60 + Number(seconds) + Number('0.' + (fraction || '0')) + offset), text:words});
    }
  }
  return lines.sort((a,b) => a.time - b.time);
}

function moveMusicQueue(queue, current, index, step) {
  const target = index + step;
  if (index <= current || target <= current || !queue[index] || !queue[target]) return false;
  [queue[index], queue[target]] = [queue[target], queue[index]];
  return true;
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
      <button type="button" class="btn" data-reload>Atualizar biblioteca</button>
      <button type="button" class="btn" data-personal-folder>Minha pasta de música</button>
      <button type="button" class="btn" data-manage-playlists>Nova playlist</button></aside>
    <section class="music-content" aria-label="Faixas da playlist">
      <header class="music-hero">
        <div class="music-cd-case" aria-hidden="true"><span>♫</span><img data-cover alt="" hidden></div>
        <div class="music-playlist-heading">
          <div class="music-playlist-title"><h2 data-title>Biblioteca</h2>
            <button type="button" class="btn primary music-playlist-play" data-playlist-play aria-label="Reproduzir playlist" title="Reproduzir playlist" disabled>▶</button>
          </div><p data-count></p><p data-cover-status role="status" hidden></p>
        </div>
        <div class="music-meter-slot" data-meter-slot>
          <div class="music-meter-wrap" data-meter-wrap>
            <button type="button" class="music-meter" data-meter title="Clique duas vezes para trocar a visualização">
              <span data-meter-mode>VU digital estéreo</span><canvas width="336" height="108" aria-hidden="true"></canvas>
            </button>
            <button type="button" class="btn music-meter-expand" data-meter-expand aria-label="Ampliar visualizador" title="Ampliar visualizador">
              <span aria-hidden="true"></span>
            </button>
          </div>
        </div>
      </header>
      <label class="music-search">Buscar nesta playlist <input type="search" data-search></label>
      <p data-status role="status"></p>
      <div class="music-view-actions">
        <button type="button" class="btn" data-show-queue>Fila</button>
        <button type="button" class="btn" data-show-lyrics>Letra</button>
        <button type="button" class="btn" data-edit-playlist hidden>Editar playlist</button>
      </div>
      <div class="music-track-table"><table class="music-tracks">
        <thead><tr><th scope="col" aria-label="Número da faixa">#</th><th class="music-art-heading" scope="col" aria-label="Capa"></th><th scope="col">Nome da faixa</th><th scope="col">Artista</th><th scope="col">Álbum</th><th scope="col">Ano</th><th scope="col">Ações</th></tr></thead>
        <tbody data-tracks></tbody>
      </table></div>
    </section>
  </div>
  <div class="music-visual-stage" data-meter-stage hidden></div>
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
  </footer>
  <dialog class="music-tags-dialog" data-music-tools aria-labelledby="music-tools-title">
    <h2 id="music-tools-title"></h2>
    <div data-music-tool-content></div>
    <div class="music-tags-actions"><button type="button" class="btn" data-close-music-tool>Fechar</button></div>
  </dialog>
  <dialog class="music-tags-dialog" data-music-tag-editor aria-labelledby="music-tags-title">
    <form>
      <h2 id="music-tags-title">Editar tags</h2>
      <div class="music-tags-tabs" role="tablist" aria-label="Dados da faixa">
        <button class="btn" type="button" role="tab" id="music-tags-tab" aria-controls="music-tags-fields">Tags e capa</button>
        <button class="btn" type="button" role="tab" id="music-lyrics-tab" aria-controls="music-tags-lyrics">Letra</button>
      </div>
      <section id="music-tags-fields" role="tabpanel" aria-labelledby="music-tags-tab">
        <div class="music-tags-fields">
          <label>Título<input name="title" maxlength="512"></label><label>Artista<input name="artist" maxlength="512"></label>
          <label>Álbum<input name="album" maxlength="512"></label><label>Artista do álbum<input name="albumArtist" maxlength="512"></label>
          <label>Ano<input name="year" maxlength="4" inputmode="numeric" pattern="[0-9]{4}"></label>
          <label>Gênero<input name="genre" maxlength="512"></label>
          <label>Faixa<input name="trackNumber" maxlength="32" placeholder="3/12"></label>
          <label>Disco<input name="discNumber" maxlength="32" placeholder="1/2"></label>
        </div>
        <fieldset><legend>Capa embutida no MP3</legend>
          <img data-tags-cover alt="Capa atual" width="96" height="96" hidden>
          <label>Nova capa<input name="coverFile" type="file" accept="image/png,image/jpeg"></label>
          <label><input name="removeCover" type="checkbox"> Remover capa atual</label>
        </fieldset>
      </section>
      <section id="music-tags-lyrics" role="tabpanel" aria-labelledby="music-lyrics-tab" hidden>
        <label>Letra da faixa<textarea name="lyrics" rows="12" maxlength="65536"></textarea></label>
      </section>
      <p data-tags-status role="status"></p>
      <div class="music-tags-actions"><button class="btn" type="button" data-tags-cancel>Cancelar</button><button class="btn primary" type="submit">Salvar tags</button></div>
    </form>
  </dialog>`;

  const mini = document.getElementById('musicMiniPlayer');
  const audio = panel.querySelector('audio');
  const find = selector => panel.querySelector(selector);
  const tagDialog = find('[data-music-tag-editor]');
  const editTags = bindMusicTagEditor(tagDialog, () => reloadLibrary(false));
  const list = find('[data-tracks]'), search = find('[data-search]'), status = find('[data-status]');
  const seek = find('[data-seek]'), playbackStatus = find('[data-playback-status]');
  const visualizer = createMusicVisualizer(audio, find('[data-meter]'));
  const meterSlot = find('[data-meter-slot]'), meterStage = find('[data-meter-stage]');
  const meterWrap = find('[data-meter-wrap]'), meterExpand = find('[data-meter-expand]');
  function toggleMeterSize() {
    const expanded = meterStage.hidden;
    (expanded ? meterStage : meterSlot).append(meterWrap);
    meterStage.hidden = !expanded;
    panel.classList.toggle('music-visual-only', expanded);
    meterExpand.title = expanded ? 'Voltar à biblioteca' : 'Ampliar visualizador';
    meterExpand.setAttribute('aria-label', meterExpand.title);
    meterExpand.setAttribute('aria-pressed', String(expanded));
    meterExpand.focus({preventScroll:true});
    visualizer.refresh();
  }
  meterExpand.setAttribute('aria-pressed', 'false');
  meterExpand.onclick = toggleMeterSize;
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
  let collection = {favorites:[], playlists:[]}, collectionBusy = false, collectionVersion = 0;
  let lyricRequest = 0, lyricLines = [], lyricNodes = [], activeLyric = -1;
  const toolsDialog = find('[data-music-tools]');
  const toolBody = find('[data-music-tool-content]');
  let tool = '';
  find('[data-close-music-tool]').onclick = () => toolsDialog.close();
  let parkedMusicDialog;
  toolsDialog.onclose = () => { if (parkedMusicDialog !== toolsDialog) { tool = ''; lyricRequest++; } };
  function openTool(kind, title) {
    tool = kind;
    if (!toolsDialog.open) toolsDialog.showModal();
    toolsDialog.querySelector('h2').textContent = title;
    toolBody.replaceChildren();
    return toolBody;
  }

  const itemButton = (text, click, title = text) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn';
    button.textContent = text;
    button.title = title;
    button.setAttribute('aria-label', title);
    button.onclick = click;
    return button;
  };
  function selectedPlaylist() { return playlists.find(item => musicItemKey(item) === selected); }
  function privatePlaylist() { return collection.playlists.find(item => 'personal:' + item.id === selected); }

  async function changeCollection(operation, details = {}) {
    if (collectionBusy) return false;
    collectionBusy = true;
    collectionVersion++;
    try {
      const {favorites, playlists} = await api('musicCollection', {method:'POST', data:{operation, ...details}});
      if (closed) return false;
      collection = {favorites, playlists};
      if (selected.startsWith('personal:') && !privatePlaylist()) selected = 'favorites';
      renderPlaylists();
      renderTracks();
      return true;
    } catch (error) { toast(error.message, true); return false; }
    finally { collectionBusy = false; }
  }

  function managePlaylist(playlist) {
    const body = openTool('playlist', playlist ? 'Editar playlist' : 'Nova playlist');
    const form = document.createElement('form');
    const label = document.createElement('label');
    const input = document.createElement('input');
    input.value = playlist?.name || '';
    input.maxLength = 120;
    input.required = true;
    label.append('Nome ', input);
    const save = itemButton('Salvar', null);
    save.type = 'submit';
    form.append(label, save);
    form.onsubmit = async event => {
      event.preventDefault();
      const data = {name:input.value.trim()};
      if (playlist) data.id = playlist.id;
      if (await changeCollection(playlist ? 'rename' : 'create', data)) {
        selected = 'personal:' + (playlist?.id || collection.playlists.at(-1).id);
        clearCover();
        renderPlaylists();
        renderTracks();
        toolsDialog.close();
      }
    };
    body.append(form);
    if (playlist) {
      body.append(itemButton('Excluir playlist', async () => {
        if (!window.confirm('Excluir esta playlist pessoal? Os arquivos serão mantidos.')) return;
        if (await changeCollection('delete', {id:playlist.id})) toolsDialog.close();
      }));
    }
    input.focus();
  }

  function addToPlaylist(track) {
    const body = openTool('add', 'Adicionar à playlist');
    if (!collection.playlists.length) {
      body.append('Crie uma playlist pessoal primeiro. ', itemButton('Nova playlist', () => managePlaylist()));
      return;
    }
    const select = document.createElement('select');
    select.setAttribute('aria-label', 'Playlist pessoal');
    for (const playlist of collection.playlists) select.add(new Option(playlist.name, playlist.id));
    body.append(select, itemButton('Adicionar', async () => {
      if (await changeCollection('addTrack', {id:select.value, root:track.root, path:track.path})) toolsDialog.close();
    }));
  }

  async function configurePersonalFolder() {
    const body = openTool('folder', 'Minha pasta de música');
    body.textContent = 'Carregando…';
    try {
      let {folder} = await api('musicPersonalFolder');
      if (!toolsDialog.open || tool !== 'folder') return;
      body.innerHTML = '<p>Escolha uma subpasta de Minha pasta. Apenas ela e as descendentes serão incluídas.</p><fieldset><legend>Pasta pessoal</legend></fieldset>';
      bindLibraryFolderPicker(body.querySelector('fieldset'), 'musicPersonalFolders', 'Música', () => folder,
        value => { folder = value; }, path => path.split('/').length > 2);
      const save = itemButton('Salvar', async () => {
        save.disabled = true;
        try {
          await api('musicPersonalFolder', {method:'POST', data:{folder}});
          if (toolsDialog.open && tool === 'folder') toolsDialog.close();
          if (!closed) { toast('Pasta pessoal salva.'); reloadLibrary(); }
        } catch (error) { toast(error.message, true); }
        finally { save.disabled = false; }
      });
      body.append(save);
    } catch (error) { if (toolsDialog.open && tool === 'folder') body.textContent = error.message; }
  }

  function renderQueue() {
    const body = openTool('queue', 'Fila de reprodução');
    if (!queue.length) { body.textContent = 'A fila está vazia.'; return; }
    const entries = document.createElement('ol');
    entries.start = Math.max(current, 0) + 1;
    for (let index = Math.max(0,current); index < queue.length; index++) {
      const row = document.createElement('li');
      row.append((index === current ? 'Tocando · ' : '') + queue[index].name + ' ');
      if (index > current) {
        const shift = step => {
          if (moveMusicQueue(queue, current, index, step)) { naturalOrder = queue.slice(); renderQueue(); }
        };
        const up = itemButton('↑', () => shift(-1), 'Subir na fila');
        const down = itemButton('↓', () => shift(1), 'Descer na fila');
        up.disabled = index === current + 1;
        down.disabled = index === queue.length - 1;
        row.append(up, down, itemButton('×', () => {
          queue.splice(index, 1);
          naturalOrder = queue.slice();
          updatePlayback();
          renderQueue();
        }, 'Remover da fila'));
      }
      entries.append(row);
    }
    body.append(entries);
  }

  function playNext(track) {
    if (current < 0) { naturalOrder = [track]; queue = [track]; playTrack(0); return; }
    queue.splice(current + 1, 0, track);
    naturalOrder = queue.slice();
    updatePlayback();
    toast('Faixa adicionada para tocar a seguir.');
  }

  function syncLyrics() {
    if (!toolsDialog.open || tool !== 'lyrics' || !lyricLines.length) return;
    let low = 0, high = lyricLines.length;
    while (low < high) {
      const middle = Math.floor((low + high) / 2);
      if (lyricLines[middle].time <= audio.currentTime) low = middle + 1;
      else high = middle;
    }
    const index = low - 1;
    if (index === activeLyric) return;
    lyricNodes[activeLyric]?.removeAttribute('aria-current');
    activeLyric = index;
    lyricNodes[index]?.setAttribute('aria-current', 'true');
    lyricNodes[index]?.scrollIntoView({block:'nearest'});
  }

  async function showLyrics() {
    const track = queue[current];
    const body = openTool('lyrics', track ? 'Letra · ' + track.name : 'Letra');
    lyricLines = [];
    lyricNodes = [];
    activeLyric = -1;
    const request = ++lyricRequest;
    body.textContent = track ? 'Carregando letra…' : 'Reproduza uma faixa para ver a letra.';
    if (!track) return;
    try {
      const params = new URLSearchParams({action:'musicLyrics', root:track.root, path:track.path});
      const {format, text} = await fetchJson('?' + params);
      if (request !== lyricRequest || tool !== 'lyrics' || !toolsDialog.open) return;
      lyricLines = format === 'lrc' ? parseMusicLyrics(text) : [];
      const content = document.createElement('div');
      content.className = 'music-lyrics-view';
      if (lyricLines.length) {
        lyricNodes = lyricLines.map(line => {
          const node = document.createElement('p');
          node.textContent = line.text;
          return node;
        });
        content.append(...lyricNodes);
      } else {
        content.textContent = text || 'Esta faixa não tem letra disponível.';
      }
      body.replaceChildren(content);
      syncLyrics();
    } catch (error) { if (request === lyricRequest && tool === 'lyrics' && toolsDialog.open) body.textContent = error.message; }
  }

  let libraryRequest = 0, closed = false, trackAnimating = false;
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
    for (const button of list.querySelectorAll('button[data-path]')) {
      const playing = button.dataset.path === musicItemKey(queue[current]);
      if (playing) button.setAttribute('aria-current', 'true');
      else button.removeAttribute('aria-current');
      const row = button.closest('tr');
      row.classList.toggle('music-current-track', playing);
      row.classList.toggle('music-playing-track', playing && trackAnimating);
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
    trackAnimating = false;
    audio.src = API + '?' + new URLSearchParams({action:'musicStream', root:track.root, path:track.path});
    if (tool === 'lyrics') showLyrics();
    if (tool === 'queue') renderQueue();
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
  function musicKeyboard(event) {
    if (event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey) return;
    const scope = event.currentTarget;
    if (scope.hidden || !document.querySelector('#modal').classList.contains('hidden')) return;
    const modal = [toolsDialog,tagDialog].find(dialog => dialog.open);
    const editing = event.target.matches('input:not([type="range"]), textarea, select, [contenteditable]');
    if (isPlayerBackKey(event.key) && !(editing && event.key === 'Backspace')) {
      event.preventDefault();
      if (event.repeat) return;
      if (modal) modal.close();
      else if (scope === mini) miniRestore.click();
      else if (!meterStage.hidden) toggleMeterSize();
      else find('[data-window-minimize]').click();
      return;
    }
    if (navigatePlayerControls(modal || scope,event) || editing || modal) return;
    const volume = find('[data-volume]');
    const changeVolume = step => {
      audio.volume = Math.max(0,Math.min(1,audio.volume + step));
      volume.value = audio.volume;
    };
    const jump = step => {
      if (Number.isFinite(audio.duration)) audio.currentTime = Math.max(0,Math.min(audio.duration,audio.currentTime + step));
    };
    const transport = selector => scope.querySelector(selector).click();
    const shortcuts = {
      k:()=>transport('[data-play]'), mediaplaypause:()=>transport('[data-play]'),
      mediaplay:()=>{ if (audio.paused || audio.ended) transport('[data-play]'); },
      mediapause:()=>audio.pause(),
      s:()=>{ audio.pause(); if (Number.isFinite(audio.duration)) audio.currentTime = 0; },
      '[':()=>transport('[data-prev]'), mediatrackprevious:()=>transport('[data-prev]'),
      ']':()=>transport('[data-next]'), mediatracknext:()=>transport('[data-next]'),
      j:()=>jump(-10), mediarewind:()=>jump(-10), l:()=>jump(10), mediafastforward:()=>jump(10),
      '+':()=>changeVolume(.05), '=':()=>changeVolume(.05), audiovolumeup:()=>changeVolume(.05),
      '-':()=>changeVolume(-.05), audiovolumedown:()=>changeVolume(-.05),
      audiovolumemute:()=>{ audio.muted = !audio.muted; },
    };
    shortcuts.mediastop = shortcuts.s;
    if (scope === panel) Object.assign(shortcuts,{
      a:()=>shuffleButton.click(), r:()=>repeatButton.click(), q:()=>renderQueue(),
      c:()=>showLyrics(), v:toggleMeterSize, t:()=>find('[data-window-fullscreen]').click(),
    });
    const key = event.key.toLowerCase();
    if (!Object.hasOwn(shortcuts,key)) return;
    event.preventDefault();
    if (!event.repeat || ['j','l','+','=','-','mediarewind','mediafastforward','audiovolumeup','audiovolumedown'].includes(key)) shortcuts[key]();
  }
  panel.addEventListener('keydown',musicKeyboard);
  mini.addEventListener('keydown',musicKeyboard);

  shuffleButton.onclick = () => {
    shuffle = !shuffle;
    shuffleButton.setAttribute('aria-pressed', String(shuffle));
    if (current >= 0) {
      const rest = queue.slice(current + 1);
      if (shuffle) {
        naturalOrder = queue.slice();
        queue = queue.slice(0, current + 1).concat(shuffleMusicTracks(rest));
      } else {
        const order = new Map(naturalOrder.map((track, index) => [musicItemKey(track), index]));
        rest.sort((a,b) => (order.get(musicItemKey(a)) ?? 0) - (order.get(musicItemKey(b)) ?? 0));
        queue = queue.slice(0, current + 1).concat(rest);
      }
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
  for (const event of ['playing','pause','ended','waiting','seeking','seeked','emptied','error']) {
    audio.addEventListener(event, () => {
      trackAnimating = event === 'playing' || (event === 'seeked' && !audio.paused && !audio.ended && audio.readyState >= 3);
      if (!closed) markTrack();
    });
  }
  audio.addEventListener('ended', () => {
    const next = nextMusicTrack(queue.length, current, repeat, true);
    if (next < 0) updatePlayback();
    else if (next === current) { audio.currentTime = 0; play(); }
    else playTrack(next);
  });
  for (const event of ['play','pause','timeupdate','durationchange','emptied']) {
    audio.addEventListener(event, () => { if (!closed) { updatePlayback(); syncLyrics(); } });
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
    const playlist = selectedPlaylist();
    const personal = privatePlaylist();
    if (selected === 'favorites' || personal) {
      const available = new Map(tracks.map(track => [musicItemKey(track), track]));
      playlistTracks = (personal?.tracks || collection.favorites).map(key => available.get(key)).filter(Boolean);
    } else {
      playlistTracks = musicPlaylistTracks(tracks, playlist);
    }
    find('[data-edit-playlist]').hidden = !personal;
    const query = search.value.trim().toLocaleLowerCase('pt-BR');
    const visibleTracks = playlistTracks.filter(track =>
      [track.path, track.name, track.artist, track.album, track.year].some(value => value?.toLocaleLowerCase('pt-BR').includes(query)));
    find('[data-title]').textContent = personal?.name || (selected === 'favorites' ? 'Favoritos' : playlist?.name || 'Biblioteca');
    find('[data-count]').textContent = (playlist || personal || selected === 'favorites') ? `${visibleTracks.length} de ${playlistTracks.length} faixas` : '';
    find('[data-playlist-play]').disabled = !playlistTracks.length;
    const rows = document.createDocumentFragment();
    const favorites = new Set(collection.favorites);
    for (const [index, track] of visibleTracks.entries()) {
      const row = document.createElement('tr');
      row.insertCell().textContent = String(index + 1);
      const art = row.insertCell();
      art.className = 'music-art-cell';
      art.append(musicTrackArtwork(track));
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.path = musicItemKey(track);
      button.textContent = track.name;
      row.insertCell().append(button);
      for (const value of [track.artist, track.album, track.year]) row.insertCell().textContent = value || '';
      const actions = row.insertCell();
      actions.className = 'music-track-actions';
      if (/\.mp3$/i.test(track.path)) {
        const edit = document.createElement('button');
        edit.type = 'button';
        edit.className = 'btn';
        edit.textContent = '✎';
        edit.title = track.canEditTags ? 'Editar tags' : 'Tags indisponíveis para edição neste local';
        edit.setAttribute('aria-label', edit.title);
        edit.disabled = !track.canEditTags;
        edit.onclick = event => { event.stopPropagation(); editTags(track); };
        actions.append(edit);
      }
      const download = document.createElement('a');
      download.className = 'btn';
      download.textContent = '↓';
      download.title = 'Baixar faixa';
      download.setAttribute('aria-label', 'Baixar ' + track.name);
      download.href = API + '?' + new URLSearchParams({action:'musicDownload', root:track.root, path:track.path});
      download.onclick = event => event.stopPropagation();
      const star = itemButton(favorites.has(musicItemKey(track)) ? '★' : '☆', event => {
        event.stopPropagation();
        changeCollection('favorite', {root:track.root, path:track.path});
      }, 'Alternar favorito');
      star.setAttribute('aria-pressed', String(favorites.has(musicItemKey(track))));
      const nextButton = itemButton('⏭', event => { event.stopPropagation(); playNext(track); }, 'Tocar a seguir');
      const add = itemButton('＋', event => { event.stopPropagation(); addToPlaylist(track); }, 'Adicionar à playlist pessoal');
      actions.append(nextButton, star, add, download);
      if (personal) actions.append(itemButton('×', event => {
        event.stopPropagation();
        changeCollection('removeTrack', {id:personal.id, root:track.root, path:track.path});
      }, 'Remover desta playlist'));
      row.onclick = event => { if (!actions.contains(event.target)) startPlaylist(track); };
      rows.append(row);
    }
    list.replaceChildren(rows);
    markTrack();
    updatePlayback();
  }

  function renderPlaylists() {
    const nav = find('[data-playlists]');
    const links = [
      ...playlists.map(item => ({id:musicItemKey(item), title:item.path ? item.path.split('/').join(' / ') : item.name, nested:!!item.path})),
      {id:'favorites', title:'★ Favoritos', nested:false},
      ...collection.playlists.map(item => ({id:'personal:' + item.id, title:item.name, nested:false}))
    ];
    nav.replaceChildren(...links.map(link => {
      const button = itemButton(link.title, () => {
        selected = link.id;
        search.value = '';
        loadCover(selectedPlaylist());
        renderPlaylists();
        renderTracks();
        [...nav.children].find(item => item.hasAttribute('aria-current'))?.focus();
      });
      button.classList.toggle('music-root-playlist', !link.nested);
      if (link.nested) button.style.paddingInlineStart = '1.3rem';
      if (selected === link.id) button.setAttribute('aria-current', 'true');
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
      const latest = new Map(tracks.map(track => [musicItemKey(track), track]));
      queue = queue.map(track => latest.get(musicItemKey(track)) ?? track);
      naturalOrder = naturalOrder.map(track => latest.get(musicItemKey(track)) ?? track);
      if (selected !== 'favorites' && !privatePlaylist() && !selectedPlaylist()) selected = musicItemKey(playlists[0]);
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
  find('[data-personal-folder]').onclick = configurePersonalFolder;
  find('[data-manage-playlists]').onclick = () => managePlaylist();
  find('[data-edit-playlist]').onclick = () => managePlaylist(privatePlaylist());
  find('[data-show-queue]').onclick = renderQueue;
  find('[data-show-lyrics]').onclick = showLyrics;
  find('[data-playlist-play]').onclick = () => startPlaylist();
  find('[data-reload]').onclick = () => reloadLibrary(false);
  state.reloadLibrary = reloadLibrary;
  state.remoteHome = true;
  state.onHide = () => {
    parkedMusicDialog = [tagDialog,toolsDialog].find(dialog => dialog.open);
    parkedMusicDialog?.close();
    syncTaskbar(true);
    visualizer.setVisible(false);
  };
  state.onShow = () => {
    syncTaskbar(false);
    visualizer.setVisible(true);
    if (parkedMusicDialog) {
      const dialog = parkedMusicDialog;
      dialog.showModal();
      parkedMusicDialog = null;
    } else (meterStage.hidden ? search : meterExpand).focus({preventScroll:true});
    loadCover(playlists.find(item => musicItemKey(item) === selected));
  };
  state.onClose = () => {
    closed = true;
    if (tagDialog.open) tagDialog.close();
    if (toolsDialog.open) toolsDialog.close();
    clearCover();
    visualizer.close();
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    mini.hidden = true;
    mini.removeEventListener('keydown',musicKeyboard);
    mini.replaceChildren();
  };
  visualizer.setVisible(!panel.hidden);
  updatePlayback();
  reloadLibrary(false);
  api('musicCollection').then(({favorites, playlists}) => {
    if (closed || collectionVersion) return;
    collection = {favorites, playlists};
    renderPlaylists();
    renderTracks();
  }).catch(error => { if (!closed) toast(error.message, true); });
}

document.querySelector('[data-open-music]').onclick = () => {
  try { openMusic(); }
  catch (error) { toast(error.message, true); }
};
