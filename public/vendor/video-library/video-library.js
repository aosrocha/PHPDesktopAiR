'use strict';

const videoKinds = {
  movies:{name:'Filmes', symbol:'🎬', intro:'Cinema em casa', placeholder:'Filme (ano).mp4'},
  series:{name:'Séries', symbol:'▤', intro:'Séries, temporadas e episódios', placeholder:'Série / Temporada 01 / Episódio 01.mp4'},
  anime:{name:'Animes', symbol:'✦', intro:'Animação e temporadas', placeholder:'Anime / Temporada 01 / Episódio 01.mp4'},
  clips:{name:'Clipes', symbol:'♫', intro:'Vídeos musicais', placeholder:'Artista / Clipe.mp4'},
  vod:{name:'VOD', symbol:'▷', intro:'Filmes e séries sob demanda', remote:true},
  tv:{name:'TV', symbol:'▣', intro:'Canais ao vivo', remote:true},
  private:{name:'XXX', symbol:'🔒', intro:'Biblioteca de acesso restrito', placeholder:'Coleção / Vídeo.mp4'},
  'home-videos':{name:'Vídeos Caseiros', symbol:'⌂', intro:'Gravações pessoais e de família', placeholder:'Ano / Evento.mp4'}
};

function videoButton(label, callback, primary = false) {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = primary ? 'btn primary' : 'btn';
  button.textContent = label;
  button.onclick = callback;
  return button;
}

function videoUrl(action, kind, path) {
  return API + '?' + new URLSearchParams({action,kind,path});
}

async function renderVideoSettings(host) {
  host.textContent = 'Carregando pastas…';
  let folders;
  try { ({folders} = await api('videoSettings')); }
  catch (error) { host.textContent = error.message; return; }
  if (!host.isConnected) return;
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<form class="karaoke-admin-form">
    <p>Escolha uma pasta por biblioteca. Em Grupos, permita o local e a Central de Vídeos no mesmo grupo.</p>
    <div class="karaoke-folders" data-video-folders></div>
    <div class="admin-group-actions"><button class="btn primary" type="submit">Salvar</button></div>
  </form>`;
  const form = host.querySelector('form'), save = form.querySelector('[type=submit]');
  for (const [kind, info] of Object.entries(videoKinds).filter(([,info]) => !info.remote)) {
    const field = document.createElement('fieldset');
    const label = document.createElement('legend');
    label.textContent = info.name;
    field.append(label);
    form.querySelector('[data-video-folders]').append(field);
    bindLibraryFolderPicker(field, 'videoFolders', 'Central de Vídeos', () => folders[kind], path => { folders[kind] = path; });
  }
  form.onsubmit = async event => {
    event.preventDefault();
    if (save.disabled) return;
    save.disabled = true;
    try {
      await api('videoSettings', {method:'POST', data:{folders}});
      toast('Pastas da Central de Vídeos salvas.');
      fileWindows.get('app:video-library')?.reload();
    } catch (error) { toast(error.message, true); }
    finally { save.disabled = false; }
  };
}

async function renderVideoVodSettings(host) {
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<p role="status" data-vod-status>Carregando lista…</p>
    <form data-vod-online>
      <label>URL HTTP ou HTTPS da lista <input name="url" type="url" maxlength="2048" required></label>
      <label>Atualizar a cada (dias) <input name="intervalDays" type="number" min="1" max="365" value="20" required></label>
      <button type="submit" class="btn primary">Importar URL</button>
      <button type="button" class="btn" data-vod-refresh hidden>Atualizar lista online</button>
      <button type="button" class="btn" data-vod-interval>Salvar intervalo</button>
    </form>
    <form data-vod-upload>
      <label>Arquivo local <input name="file" type="file" accept=".m3u,.m3u8" required></label>
      <button type="submit" class="btn primary">Importar arquivo</button>
    </form>
    <form data-tv-engine>
      <label>Motor HLS padrão da TV <select name="engine"><option value="hlsjs">hls.js</option><option value="videojs">Video.js</option></select></label>
      <button type="submit" class="btn">Salvar motor</button>
    </form>
    <details>
      <summary>Servidores Xtream Codes</summary>
      <form data-xtream-servers>
        <label>Um servidor por linha. Informe a URL ou use Nome | URL para dar um nome ao servidor.
          <textarea name="servers" rows="4" placeholder="Provedor | https://tv.exemplo.com:8443"></textarea>
        </label>
        <button type="submit" class="btn">Salvar servidores</button>
      </form>
    </details>
    <form data-xtream-import>
      <label>Servidor Xtream Codes <select name="server" required></select></label>
      <label>Usuário <input name="username" autocomplete="off" maxlength="256" required></label>
      <label>Senha <input name="password" type="password" autocomplete="new-password" maxlength="256" required></label>
      <button type="submit" class="btn primary">Importar Xtream Codes</button>
    </form>
    <p>Uma importação válida substitui os catálogos de VOD e TV da lista anterior.</p>
    <button type="button" class="btn danger" data-vod-clear>Limpar lista importada</button>`;
  const status = host.querySelector('[data-vod-status]');
  const online = host.querySelector('[data-vod-online]');
  const upload = host.querySelector('[data-vod-upload]');
  const refresh = host.querySelector('[data-vod-refresh]');
  const engineForm = host.querySelector('[data-tv-engine]');
  engineForm.onsubmit = async event => {
    event.preventDefault();
    try {
      const {tvEngine} = await api('videoTvEngine',{method:'POST',data:{engine:engineForm.elements.engine.value}});
      fileWindows.get('app:video-library')?.setTvEngine(tvEngine);
      toast('Motor HLS padrão da TV salvo.');
    } catch (error) { toast(error.message,true); }
  };
  let busy = false;
  function display(result) {
    refresh.hidden = !result.online;
    if (result.tvEngine) engineForm.elements.engine.value = result.tvEngine;
    online.elements.intervalDays.value = result.intervalDays ?? 20;
    const date = result.updated ? new Date(result.updated * 1000).toLocaleString('pt-BR') : '';
    status.textContent = result.count || result.channels ? `${result.count} vídeos VOD · ${result.channels || 0} canais de TV · ${result.ignored} entradas ignoradas · ${date}` : 'Nenhuma lista importada.';
  }
  async function updateList(run, message = 'Validando e importando a lista…') {
    if (busy) return;
    busy = true;
    const controls = [...host.querySelectorAll('button')];
    controls.forEach(button => { button.disabled = true; });
    status.textContent = message;
    try {
      display(await run());
      online.elements.url.value = '';
      upload.reset();
      fileWindows.get('app:video-library')?.reload();
    } catch (error) { status.textContent = error.message; }
    finally {
      busy = false;
      controls.forEach(button => { button.disabled = false; });
    }
  }
  online.onsubmit = event => {
    event.preventDefault();
    updateList(() => api('videoVodSettings',{method:'POST',data:{url:online.elements.url.value.trim(),intervalDays:online.elements.intervalDays.valueAsNumber}}));
  };
  upload.onsubmit = event => {
    event.preventDefault();
    const file = upload.elements.file.files[0];
    if (!file) return;
    updateList(() => uploadVideoLibraryFile(file,'videoVodSettings',message => { status.textContent = message; }));
  };
  refresh.onclick = () => updateList(() => api('videoVodSettings',{method:'POST',data:{refresh:true,intervalDays:online.elements.intervalDays.valueAsNumber}}));
  host.querySelector('[data-vod-interval]').onclick = () => {
    if (!online.elements.intervalDays.reportValidity()) return;
    updateList(() => api('videoVodSettings',{method:'POST',data:{saveInterval:true,intervalDays:online.elements.intervalDays.valueAsNumber}}));
  };
  const xtreamSettings = host.querySelector('[data-xtream-servers]');
  const xtreamImport = host.querySelector('[data-xtream-import]');
  function showServers({servers}) {
    xtreamSettings.elements.servers.value = Object.values(servers).map(server => server.name + ' | ' + server.url).join('\n');
    xtreamImport.elements.server.replaceChildren(new Option('Selecione um servidor',''),
      ...Object.entries(servers).map(([id,server]) => new Option(server.name,id)));
  }
  api('videoXtreamServers').then(showServers).catch(error => toast(error.message,true));
  xtreamSettings.onsubmit = async event => {
    event.preventDefault();
    if (busy) return;
    const button = xtreamSettings.querySelector('button');
    button.disabled = true;
    try {
      const servers = xtreamSettings.elements.servers.value.split(/\r?\n/).filter(line => line.trim()).map(line => {
        const separator = line.indexOf('|');
        if (separator === -1) return {url:line.trim()};
        return {name:line.slice(0,separator).trim(),url:line.slice(separator+1).trim()};
      });
      showServers(await api('videoXtreamServers',{method:'POST',data:{servers}}));
      toast('Servidores Xtream Codes salvos.');
    } catch (error) { toast(error.message,true); }
    finally { button.disabled = false; }
  };
  xtreamImport.onsubmit = event => {
    event.preventDefault();
    if (busy) return;
    const {server,username,password} = xtreamImport.elements;
    const data = {server:server.value,username:username.value,password:password.value};
    password.value = '';
    updateList(async () => {
      const result = await api('videoXtreamImport',{method:'POST',data});
      return waitVideoImport(result.job);
    },'Importando e indexando lista Xtream Codes…');
  };
  host.querySelector('[data-vod-clear]').onclick = () => {
    if (busy || !window.confirm('Apagar a lista importada? Serão removidos os canais de TV, os vídeos VOD e a fonte de atualização dessa lista.')) return;
    updateList(() => api('videoVodSettings',{method:'POST',data:{clear:true}}), 'Limpando lista importada…');
  };
  try {
    const result = await api('videoVodSettings');
    if (host.isConnected && !busy) display(result);
  } catch (error) { if (host.isConnected && !busy) status.textContent = error.message; }
}

async function uploadVideoLibraryFile(file, action, onProgress) {
  const {token,chunkSize} = await api('videoVodUploadStart',{method:'POST',data:{size:file.size}});
  let offset = 0;
  try {
    while (offset < file.size) {
      const end = Math.min(offset + chunkSize,file.size);
      onProgress('Enviando arquivo… ' + Math.floor(offset * 100 / file.size) + '%');
      const data = new FormData();
      data.append('token',token);
      data.append('offset',String(offset));
      data.append('file',file.slice(offset,end),'arquivo.bloco');
      const result = await api('videoVodUploadChunk',{method:'POST',formData:data});
      if (result.offset !== end) throw new Error('O servidor recebeu um bloco incompleto.');
      offset = end;
    }
    onProgress('Upload concluído. Indexando…');
    const submitted = await api(action,{method:'POST',data:{upload:token}});
    if (!submitted.job) return submitted;
    onProgress('Indexando lista em segundo plano…');
    return await waitVideoImport(submitted.job);
  } catch (error) {
    await api('videoVodUploadCancel',{method:'POST',data:{token}}).catch(() => {});
    throw error;
  }
}

async function waitVideoImport(job) {
  for (;;) {
    await new Promise(resolve => setTimeout(resolve,1500));
    const result = await api('videoVodImportStatus',{method:'POST',data:{job}});
    if (result.error) throw new Error(result.error);
    if (!result.pending) return result;
  }
}

async function renderVideoTvGuideSettings(host) {
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<p>Use uma URL online ou envie um XMLTV simples, GZ ou ZIP. Uma importação válida substitui o guia anterior.</p>
    <form data-guide-online>
      <label>URL HTTP ou HTTPS <input name="url" type="url" maxlength="2048"></label>
      <label>Atualizar a cada (dias) <input name="intervalDays" type="number" min="1" max="365" value="7" required></label>
      <button type="submit" class="btn primary">Salvar fonte</button>
      <button type="button" class="btn" data-guide-refresh disabled>Atualizar agora</button>
      <small>Deixe a URL em branco para desativar as atualizações automáticas.</small>
    </form>
    <p data-guide-last></p>
    <form data-guide-file>
      <label>Arquivo XMLTV <input name="guide" type="file" accept=".xml,.xmltv,.gz,.zip" required></label>
      <button type="submit" class="btn">Importar arquivo</button>
    </form>
    <p role="status"></p>`;
  const online = host.querySelector('[data-guide-online]');
  const upload = host.querySelector('[data-guide-file]');
  const refresh = host.querySelector('[data-guide-refresh]');
  const last = host.querySelector('[data-guide-last]');
  const status = host.querySelector('[role=status]');
  const controls = [...host.querySelectorAll('button,input')];
  let settings;
  function display(value) {
    settings = value;
    online.elements.url.value = value.url;
    online.elements.intervalDays.value = value.intervalDays;
    const date = value.lastSuccess ? new Date(value.lastSuccess * 1000).toLocaleString('pt-BR') : '';
    last.textContent = (date ? 'Última atualização online · ' + date : 'Nenhuma atualização online registrada.')
      + (value.failed ? ' A última tentativa falhou.' : '');
  }
  async function run(work, message) {
    controls.forEach(control => { control.disabled = true; });
    status.textContent = message;
    try {
      const result = await work();
      if (result.settings) display(result.settings);
      status.textContent = result.programs ? `Guia importado · ${result.channels} canais · ${result.programs} programas` : 'Configuração salva.';
      fileWindows.get('app:video-library')?.refreshGuide?.();
    } catch (error) {
      status.textContent = error.message;
    } finally {
      controls.forEach(control => { control.disabled = false; });
      refresh.disabled = !settings?.url;
    }
  }
  online.onsubmit = event => {
    event.preventDefault();
    const data = {url:online.elements.url.value.trim(),intervalDays:online.elements.intervalDays.valueAsNumber};
    run(() => api('videoTvGuideSource',{method:'POST',data}), 'Salvando fonte do guia…');
  };
  refresh.onclick = () => run(() => api('videoTvGuideSource',{method:'POST',data:{refresh:true}}), 'Baixando e indexando o guia…');
  upload.onsubmit = event => {
    event.preventDefault();
    const file = upload.elements.guide.files[0];
    if (!file) return;
    run(async () => {
      const result = await uploadVideoLibraryFile(file,'videoTvGuideImport',message => { status.textContent = message; });
      upload.reset();
      return result;
    },'Preparando importação…');
  };
  controls.forEach(control => { control.disabled = true; });
  try {
    display((await api('videoTvGuideSource')).settings);
  } catch (error) {
    status.textContent = error.message;
  } finally {
    controls.forEach(control => { control.disabled = false; });
    refresh.disabled = !settings?.url;
  }
}

function tvBufferAhead(media) {
  for (let index = 0; index < media.buffered.length; index++) {
    if (media.buffered.start(index) <= media.currentTime && media.buffered.end(index) >= media.currentTime) {
      return media.buffered.end(index) - media.currentTime;
    }
  }
  return 0;
}

const videoLibraries = {};
function loadVideoLibrary(globalName, url, label) {
  if (window[globalName]) return Promise.resolve(window[globalName]);
  if (!videoLibraries[globalName]) {
    videoLibraries[globalName] = new Promise((resolve,reject) => {
      const script = document.createElement('script');
      script.src = url;
      script.crossOrigin = 'anonymous';
      script.referrerPolicy = 'no-referrer';
      script.onload = () => window[globalName] ? resolve(window[globalName]) : reject(new Error('O módulo ' + label + ' não foi inicializado.'));
      script.onerror = () => reject(new Error('Não foi possível carregar o módulo ' + label + '.'));
      document.head.append(script);
    }).catch(error => { delete videoLibraries[globalName]; throw error; });
  }
  return videoLibraries[globalName];
}

function loadVideoHls() {
  return loadVideoLibrary('Hls','https://cdnjs.cloudflare.com/ajax/libs/hls.js/1.6.13/hls.min.js','HLS');
}

function loadVideoMpegTs() {
  return loadVideoLibrary('mpegts','https://cdnjs.cloudflare.com/ajax/libs/mpegts.js/1.8.2/mpegts.js','MPEG-TS');
}

function loadTvVideoJs() {
  const root = 'https://cdnjs.cloudflare.com/ajax/libs/video.js/8.24.0/';
  if (!document.querySelector('[data-tv-videojs-style]')) {
    const style = document.createElement('link');
    style.rel = 'stylesheet';
    style.href = root + 'video-js.min.css';
    style.crossOrigin = 'anonymous';
    style.referrerPolicy = 'no-referrer';
    style.dataset.tvVideojsStyle = '';
    document.head.append(style);
  }
  return loadVideoLibrary('videojs',root + 'video.min.js','Video.js');
}

function videoLiveStart(buffered, seekable, current, liveSyncPosition) {
  if (!buffered.length) return null;
  let candidate = null;
  for (let index = buffered.length - 1; index >= 0; index--) {
    for (let window = Math.max(0,seekable.length - 1); window >= 0; window--) {
      const start = seekable.length ? Math.max(buffered.start(index),seekable.start(window)) : buffered.start(index);
      const end = seekable.length ? Math.min(buffered.end(index),seekable.end(window)) : buffered.end(index);
      if (end - start < .15) continue;
      if (current >= start && current < end) return null;
      if (candidate === null) {
        const preferred = Number.isFinite(liveSyncPosition) ? liveSyncPosition : end - 2;
        const margin = Math.min(.15,(end - start) / 4);
        candidate = Math.max(start + margin,Math.min(end - margin,preferred));
      }
    }
  }
  return candidate;
}

function videoArtwork(kind, item) {
  const cover = document.createElement('span');
  cover.className = 'video-art';
  cover.setAttribute('aria-hidden','true');
  const fallback = document.createElement('span');
  fallback.textContent = videoKinds[kind].symbol;
  cover.append(fallback);
  const url = item.cover ? videoUrl('videoArtwork',kind,item.path)
    : item.relayArtwork ? videoUrl('videoVodArtwork',kind,item.path)
    : item.artwork || item.details?.poster;
  if (url && kind === 'tv') cover.classList.add('video-channel-logo');
  if (url) {
    const image = document.createElement('img');
    image.alt = '';
    image.loading = 'lazy';
    image.referrerPolicy = 'no-referrer';
    image.onerror = () => image.remove();
    image.src = url;
    cover.append(image);
  }
  return cover;
}

function bindVideoMetadata(dialog, selected, onSave) {
  const form = dialog.querySelector('form');
  const status = dialog.querySelector('[role=status]');
  const save = form.querySelector('[type=submit]');
  let current = null;
  const fields = ['title','year','genre','plot','artist','imdb','anidb','poster'];
  const apply = details => {
    for (const key of fields) if (key in details) form.elements[key].value = details[key];
  };

  form.querySelector('[data-import]').onclick = async event => {
    const button = event.currentTarget;
    const target = current;
    const {kind,item} = target;
    const provider = form.elements.provider.value;
    const query = form.elements.query.value.trim();
    if (!query) { status.textContent = 'Digite um título ou identificador.'; return; }
    button.disabled = true;
    save.disabled = true;
    status.textContent = 'Consultando…';
    try {
      const {details} = await api('videoMetadataLookup', {method:'POST', data:{kind,path:item.path,provider,query,
        season:form.elements.season.value,episode:form.elements.episode.value}});
      if (!dialog.open || current !== target) return;
      apply(details);
      status.textContent = 'Confira os dados e clique em Salvar.';
    } catch (error) {
      if (dialog.open && current === target) status.textContent = error.message;
    } finally {
      if (current === target) { button.disabled = false; save.disabled = false; }
    }
  };
  form.elements.provider.onchange = () => {
    form.elements.query.value = form.elements.provider.value === 'anidb' ? form.elements.anidb.value || ''
      : form.elements.imdb.value || form.elements.title.value;
    form.querySelector('[data-episode-lookup]').hidden = current.kind === 'movies' || form.elements.provider.value !== 'imdb';
    form.elements.query.placeholder = form.elements.provider.value === 'anidb' ? 'Número AniDB' : 'Título ou ID IMDb';
  };
  form.querySelector('[data-cancel]').onclick = () => dialog.close();
  form.onsubmit = async event => {
    event.preventDefault();
    if (save.disabled || !current) return;
    const target = current;
    const {kind,item} = target;
    const data = {kind,path:item.path};
    for (const field of fields) data[field] = form.elements[field].value;
    save.disabled = true;
    try {
      const {details} = await api('videoMetadataSave', {method:'POST', data});
      if (!dialog.open || current !== target || selected() !== kind) return;
      item.details = details;
      dialog.close();
      onSave();
    } catch (error) { if (dialog.open && current === target) status.textContent = error.message; }
    finally { if (current === target) save.disabled = false; }
  };
  return (kind,item) => {
    current = {kind,item};
    form.reset();
    save.disabled = false;
    form.querySelector('[data-import]').disabled = false;
    dialog.querySelector('h2').textContent = 'Informações · ' + item.name;
    form.querySelector('[data-lookup]').hidden = !['movies','series','anime'].includes(kind);
    form.querySelector('[data-anidb-field]').hidden = kind !== 'anime';
    form.elements.provider.querySelector('[value=anidb]').hidden = kind !== 'anime';
    status.textContent = '';
    apply({title:item.name,...item.details});
    form.elements.provider.onchange();
    if (kind === 'series' || kind === 'anime') {
      const season = item.path.match(/(?:temporada|season)[ ._-]*(\d{1,4})/i);
      const episode = item.path.match(/(?:episódio|episodio|episode)[ ._-]*(\d{1,4})/i);
      if (season) {
        form.elements.season.value = season[1];
        form.elements.query.value = item.path.split('/')[0];
      }
      if (episode) form.elements.episode.value = episode[1];
    }
    dialog.showModal();
  };
}

function openVideoLibrary(category = '') {
  const key = 'app:video-library';
  if (!appAvailable('video-library')) return;
  if (fileWindows.has(key)) {
    const existing = fileWindows.get(key);
    if (showFileWindow(existing) && category) existing.openVideoCategory(category);
    return;
  }
  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document native-app video-library';
  panel.setAttribute('role','dialog');
  panel.setAttribute('aria-label','Central de Vídeos');
  panel.innerHTML = `
    <header class="office-titlebar">
      <span class="office-brand"><span aria-hidden="true">▶</span><strong>Central de Vídeos</strong></span><span class="office-filename"></span>
      <button class="btn office-window-button" type="button" data-window-minimize aria-label="Minimizar">−</button>
      <button class="btn office-window-button office-expand" type="button" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
      <button class="btn office-window-button office-close" type="button" data-window-close aria-label="Fechar">×</button>
    </header>
    <main class="video-library-main">
      <div class="video-home-backdrop" data-home-backdrop aria-hidden="true"><img alt="" referrerpolicy="no-referrer" hidden><span></span></div>
      <nav class="video-home" aria-label="Bibliotecas de vídeo" data-home></nav>
      <section class="video-browser" data-browser hidden>
        <div class="video-bar"><nav aria-label="Local atual" data-route></nav><button type="button" class="btn" data-refresh>Atualizar biblioteca</button></div>
        <div class="tv-workspace" data-tv-workspace hidden>
          <aside class="tv-sidebar" aria-label="Navegação da TV">
            <section class="tv-groups" data-tv-group-list><h2>Grupos</h2><div data-tv-groups></div></section>
            <section class="tv-channels" aria-label="Canais" data-tv-channels hidden><button type="button" class="btn" data-tv-back>‹ Grupos</button></section>
          </aside>
          <div class="tv-center">
            <div class="tv-screen" data-tv-player-slot><p data-tv-placeholder><span aria-hidden="true">▶</span>Selecione um canal para assistir</p></div>
            <section class="tv-info" aria-label="Programação">
              <h2><span aria-hidden="true">▤</span> Programação</h2>
              <div class="tv-programs">
                <article><h3>Agora</h3><strong data-tv-now>Selecione um canal</strong><small data-tv-now-meta></small><p data-tv-description hidden></p></article>
                <article><h3>A seguir</h3><strong data-tv-next>—</strong><small data-tv-next-meta></small></article>
              </div>
            </section>
            <section class="tv-info" aria-label="Informações da transmissão">
              <h2><span aria-hidden="true">◉</span> Transmissão</h2>
              <dl class="tv-stats">
                <div><dt><span aria-hidden="true">◈</span> Formato</dt><dd data-tv-format>—</dd></div>
                <div><dt><span aria-hidden="true">▣</span> Qualidade</dt><dd data-tv-quality>—</dd></div>
                <div><dt><span aria-hidden="true">♫</span> Áudio</dt><dd data-tv-audio>—</dd></div>
                <div><dt><span aria-hidden="true">▰</span> Buffer</dt><dd><span data-tv-buffer>—</span><meter aria-label="Segundos disponíveis no buffer, referência de 20 segundos" max="20" value="0"></meter></dd></div>
              </dl>
            </section>
          </div>
        </div>
        <div data-video-list>
        <h2 data-title></h2>
        <label class="video-search">Buscar nesta pasta <input type="search" data-search></label>
        <p role="status" data-status></p>
        <div class="video-items" data-items></div>
        <nav class="video-transport" aria-label="Paginação" data-pages hidden></nav>
        </div>
      </section>
    </main>
    <dialog class="video-dialog video-player" aria-labelledby="video-track-title">
      <header><h2 id="video-track-title"></h2><div class="video-transport"><button type="button" class="btn" data-tv-fullscreen hidden>Tela cheia</button><button type="button" class="btn" data-close-player>Voltar</button></div></header>
      <video controls playsinline preload="metadata" data-primary-video></video>
      <div class="tv-videojs-host" data-tv-videojs-host hidden></div>
      <aside class="tv-fullscreen-channels" data-tv-overlay hidden aria-label="Canais">
        <h3>Canais</h3><div data-tv-overlay-list></div>
      </aside>
      <p data-player-message role="status"></p>
      <p data-tv-route hidden></p>
      <div class="video-transport">
        <button type="button" class="btn" data-vod-play hidden>Reproduzir</button>
        <button type="button" class="btn" data-prev-video>Anterior</button>
        <button type="button" class="btn" data-next-video>Próximo</button>
        <button type="button" class="btn" data-retry-video hidden>Tentar novamente</button>
        <button type="button" class="btn" data-switch-tv-player hidden>Motor HLS · Video.js</button>
        <button type="button" class="btn" data-random-video aria-pressed="false">Aleatório</button>
      </div>
    </dialog>
    <dialog class="video-dialog video-edit" aria-labelledby="video-edit-title">
      <h2 id="video-edit-title"></h2>
      <form>
        <div class="video-meta-grid">
          <label>Título<input name="title" maxlength="240"></label>
          <label>Ano<input name="year" maxlength="48"></label>
          <label>Gênero<input name="genre" maxlength="240"></label>
          <label>Artista<input name="artist" maxlength="240"></label>
          <label>ID IMDb<input name="imdb" maxlength="20" placeholder="tt…"></label>
          <label data-anidb-field>ID AniDB<input name="anidb" maxlength="10"></label>
          <label>URL da capa importada<input name="poster" type="url" maxlength="2048"></label>
        </div>
        <label>Sinopse<textarea name="plot" rows="4" maxlength="6000"></textarea></label>
        <fieldset data-lookup>
          <legend>Importar metadados</legend>
          <select name="provider" aria-label="Fonte"><option value="imdb">IMDb via OMDb</option><option value="anidb">AniDB</option></select>
          <input name="query" aria-label="Título ou identificador" maxlength="240">
          <div class="video-meta-grid" data-episode-lookup>
            <label>Temporada (opcional)<input name="season" inputmode="numeric" maxlength="4"></label>
            <label>Episódio (opcional)<input name="episode" inputmode="numeric" maxlength="4"></label>
          </div>
          <button type="button" class="btn" data-import>Buscar dados</button>
        </fieldset>
        <p role="status"></p>
        <div class="video-transport"><button type="button" class="btn" data-cancel>Cancelar</button><button type="submit" class="btn primary">Salvar</button></div>
      </form>
    </dialog>`;

  const find = selector => panel.querySelector(selector);
  const home = find('[data-home]'), browser = find('[data-browser]'), results = find('[data-items]');
  const search = find('[data-search]'), status = find('[data-status]');
  const dialog = find('.video-player'), media = find('[data-primary-video]');
  const videoJsHost = find('[data-tv-videojs-host]');
  const switchTvPlayer = find('[data-switch-tv-player]');
  let preferVideoJs = false;
  function setTvEngine(engine) {
    preferVideoJs = engine === 'videojs';
    switchTvPlayer.textContent = 'Motor HLS · ' + (preferVideoJs ? 'Video.js' : 'hls.js');
  }
  setTvEngine('hlsjs');
  const editor = find('.video-edit');
  const next = find('[data-next-video]'), prev = find('[data-prev-video]'), random = find('[data-random-video]');
  let kind = '', path = '', items = [], current = -1, queue = [], clipOrder = [], request = 0, closed = false, shuffle = false, lastFocus;
  let breadcrumbs = [], page = 1, searchTimer;
  const edit = bindVideoMetadata(editor, () => kind, renderItems);

  const retry = find('[data-retry-video]');
  const playerMessage = find('[data-player-message]');
  const tvRoute = find('[data-tv-route]');
  let playbackRequest = 0, hlsPlayer, tsPlayer, vhsPlayer, startupTimer, tvAttempt = 0, tvFailed, tvBufferChanged;

  const tvWorkspace = find('[data-tv-workspace]');
  const tvGroups = find('[data-tv-groups]');
  const tvGroupList = find('[data-tv-group-list]');
  const tvChannels = find('[data-tv-channels]');
  const tvBackButton = find('[data-tv-back]');
  const tvFullscreen = find('[data-tv-fullscreen]');
  const videoList = find('[data-video-list]');
  const tvClock = new Intl.DateTimeFormat('pt-BR',{hour:'2-digit',minute:'2-digit'});
  let tvChannel = '', tvFormat = '', guideVersion = 0, groupsVersion = 0, tvTimer, guideTimer;

  let lastTvGroup = '', tvFocusBeforeFullscreen, fullscreenPending = false;
  const tvIsFullscreen = () => document.fullscreenElement === dialog || dialog.hasAttribute('data-tv-expanded');
  const tvMedia = () => vhsPlayer?.el()?.querySelector('video') || media;

  const tvOverlay = find('[data-tv-overlay]');
  const tvOverlayList = find('[data-tv-overlay-list]');
  let overlayGroups = false, overlayGroup = '', overlayPage = 1, overlayRequest = 0;
  let overlaySelection = null;

  function focusOverlayButton(button) {
    if (!button?.matches('button')) return;
    overlaySelection?.removeAttribute('data-tv-focused');
    overlaySelection = button;
    button.setAttribute('data-tv-focused','');
    button.focus({preventScroll:true});
    button.scrollIntoView({block:'nearest',inline:'nearest'});
  }

  tvOverlayList.addEventListener('focusin',event => {
    if (!event.target.matches('button') || event.target === overlaySelection) return;
    overlaySelection?.removeAttribute('data-tv-focused');
    overlaySelection = event.target;
    overlaySelection.setAttribute('data-tv-focused','');
  });

  function hideTvOverlay() {
    overlayRequest++;
    tvOverlay.hidden = true;
    dialog.focus({preventScroll:true});
  }

  function showOverlayGroups() {
    overlayRequest++;
    overlayGroups = true;
    tvOverlay.querySelector('h3').textContent = 'Grupos';
    const groups = [...tvGroups.querySelectorAll('[data-group]')];
    tvOverlayList.replaceChildren(...groups.map(group => {
      const button = videoButton(group.textContent,() => showOverlayChannels(group.dataset.group,1));
      button.setAttribute('aria-current',String(group.dataset.group === overlayGroup));
      return button;
    }));
    if (!groups.length) tvOverlayList.append(videoButton('Todos os canais',() => showOverlayChannels('',1)));
    focusOverlayButton(tvOverlayList.querySelector('[aria-current="true"]') || tvOverlayList.firstElementChild);
  }

  async function showOverlayChannels(group = overlayGroup, requestedPage = overlayPage) {
    const version = ++overlayRequest;
    overlayGroups = false;
    overlayGroup = group;
    overlayPage = requestedPage;
    tvOverlay.hidden = false;
    tvOverlay.querySelector('h3').textContent = 'Canais';
    const back = videoButton('← Grupos',showOverlayGroups);
    tvOverlayList.replaceChildren(back,'Carregando canais…');
    focusOverlayButton(back);
    try {
      const data = await fetchJson('?' + new URLSearchParams({action:'videoVodCatalog',kind:'tv',path:group,page:requestedPage}));
      if (version !== overlayRequest || !tvIsFullscreen()) return;
      const channels = data.items.filter(item => !item.folder);
      const buttons = channels.map((item,index) => {
        const button = videoButton(item.name, () => {
          queue = channels;
          hideTvOverlay();
          if (item.path !== tvChannel || !retry.hidden) showVideo(index);
          else {
            current = index;
            prev.disabled = index === 0;
            next.disabled = index === queue.length - 1;
          }
        });
        button.setAttribute('aria-current',String(item.path === tvChannel));
        return button;
      });
      if (requestedPage > 1) buttons.unshift(videoButton('Página anterior',() => showOverlayChannels(group,requestedPage-1)));
      if (data.more) buttons.push(videoButton('Próxima página',() => showOverlayChannels(group,requestedPage+1)));
      tvOverlayList.replaceChildren(back,...buttons);
      focusOverlayButton(tvOverlayList.querySelector('[aria-current="true"]') || buttons[0] || back);
    } catch (error) {
      if (version === overlayRequest) tvOverlayList.replaceChildren(back,error.message);
    }
  }

  function syncTvFullscreen() {
    if (kind !== 'tv') return;
    const full = tvIsFullscreen();
    tvFullscreen.textContent = full ? 'Sair da tela cheia' : 'Tela cheia';
    media.controls = !full;
    vhsPlayer?.controls(!full);
    if (full) dialog.focus({preventScroll:true});
    else {
      overlayRequest++;
      tvOverlay.hidden = true;
    }
    if (!full && tvFocusBeforeFullscreen) {
      if (tvFocusBeforeFullscreen.isConnected && tvFocusBeforeFullscreen.getClientRects().length) tvFocusBeforeFullscreen.focus();
      tvFocusBeforeFullscreen = null;
    }
  }

  async function toggleTvFullscreen() {
    if (!dialog.open || fullscreenPending) return;
    fullscreenPending = true;
    try {
      if (tvIsFullscreen()) {
        if (document.fullscreenElement === dialog) await document.exitFullscreen();
        else dialog.removeAttribute('data-tv-expanded');
      } else {
        tvFocusBeforeFullscreen = document.activeElement;
        try { await dialog.requestFullscreen(); }
        catch { if (kind === 'tv' && dialog.open) dialog.setAttribute('data-tv-expanded',''); }
      }
      syncTvFullscreen();
    } finally {
      fullscreenPending = false;
    }
  }

  function showTvSidebar(channels, focus = false) {
    tvGroupList.hidden = channels;
    tvChannels.hidden = !channels;
    tvBackButton.hidden = !path;
    if (!focus) return;
    const target = channels
      ? results.querySelector('[aria-current="true"]') || results.querySelector('[data-channel]') || (path ? tvBackButton : search)
      : Array.from(tvGroups.querySelectorAll('[data-group]')).find(button => button.dataset.group === lastTvGroup) || tvGroups.querySelector('button');
    target?.focus();
  }

  function tvBack() {
    if (tvIsFullscreen()) toggleTvFullscreen();
    else if (path) {
      lastTvGroup = path;
      navigate('tv');
    } else if (dialog.open) {
      stopVideo();
    } else {
      loadHome(true);
    }
  }

  const vodPlayButton = find('[data-vod-play]');
  const vodSurface = document.createElement('div');
  vodSurface.className = 'vod-player-surface';
  function toggleVodPlayback() {
    if (media.paused) media.play().catch(() => {});
    else media.pause();
  }

  vodPlayButton.onclick = toggleVodPlayback;
  for (const event of ['play','pause','emptied']) {
    media.addEventListener(event,() => { vodPlayButton.textContent = media.paused ? 'Reproduzir' : 'Pausar'; });
  }

  function syncVodFullscreen() {
    if (!dialog.hasAttribute('data-vod-expanded')) return;
    if (document.fullscreenElement === vodSurface) dialog.setAttribute('data-vod-native','');
    else if (dialog.hasAttribute('data-vod-native') && dialog.open) stopVideo();
  }

  function vodBack() {
    if (dialog.open) stopVideo();
    else if (path) {
      const parent = breadcrumbs.slice(0,-1);
      navigate('vod',parent.at(-1)?.path || '',parent,false,breadcrumbs.at(-1)?.parentPage || 1,path);
    } else loadHome();
  }

  function fullscreenTvKey(event) {
    if (kind !== 'tv' || panel.hidden || !dialog.open || !tvIsFullscreen() ||
        event.altKey || event.ctrlKey || event.metaKey || event.defaultPrevented) return;
    const {key} = event;
    const back = ['Escape','Backspace','BrowserBack','GoBack','Back','NavigateBackward','ArrowLeft'].includes(key);
    const direction = key === 'ArrowUp' ? -1 : key === 'ArrowDown' ? 1 : 0;
    const confirm = ['Enter',' ','Select','Accept','OK'].includes(key);
    if (tvOverlay.hidden && !direction) return;
    if (!direction && !back && !confirm) return;

    event.preventDefault();
    event.stopImmediatePropagation();
    if (tvOverlay.hidden) {
      if (!event.repeat) showOverlayChannels();
    } else if (back) {
      if (!event.repeat) {
        if (overlayGroups) hideTvOverlay();
        else showOverlayGroups();
      }
    } else if (confirm) {
      if (!event.repeat && tvOverlayList.contains(overlaySelection)) overlaySelection.click();
    } else {
      const selected = tvOverlayList.contains(overlaySelection) ? overlaySelection : tvOverlayList.firstElementChild;
      const next = direction < 0 ? selected?.previousElementSibling : selected?.nextElementSibling;
      focusOverlayButton(next || selected);
    }
  }

  function videoRemoteKey(event) {
    if (!['tv','vod'].includes(kind) || panel.hidden || event.altKey || event.ctrlKey || event.metaKey || event.defaultPrevented) return;
    const {key,target} = event;
    const editing = target instanceof HTMLElement && target.matches('input,textarea,[contenteditable="true"]');
    const back = ['Escape','BrowserBack','GoBack','Back','NavigateBackward'].includes(key) || (!editing && key === 'Backspace');
    if (kind === 'tv' && dialog.open && !editing && (key === 'f' || key === 'F')) {
      event.preventDefault();
      if (!event.repeat) toggleTvFullscreen();
      return;
    }
    if (kind === 'tv' && dialog.open && !editing && (['AudioVolumeUp','AudioVolumeDown','AudioVolumeMute','+','-','m','M'].includes(key) ||
        (tvIsFullscreen() && tvOverlay.hidden && ['ArrowLeft','ArrowRight'].includes(key)))) {
      const video = tvMedia();
      event.preventDefault();
      if (['AudioVolumeMute','m','M'].includes(key)) {
        if (!event.repeat) video.muted = !video.muted;
      } else {
        video.muted = false;
        const direction = ['AudioVolumeUp','+','ArrowRight'].includes(key) ? 1 : -1;
        video.volume = Math.max(0,Math.min(1,video.volume + direction * 0.05));
      }
      return;
    }
    if (kind === 'tv' && dialog.open && tvOverlay.hidden && [dialog,tvMedia()].includes(target) &&
        ['Enter',' ','Select','Accept','OK'].includes(key)) {
      event.preventDefault();
      const video = tvMedia();
      if (!event.repeat) {
        if (video.paused) video.play().catch(() => {});
        else video.pause();
      }
      return;
    }
    if (back) {
      event.preventDefault();
      if (!event.repeat) {
        if (kind === 'vod') vodBack();
        else tvBack();
      }
      return;
    }
    if (key === 'MediaPlayPause' || key === 'MediaPlay' || key === 'MediaPause') {
      if (!dialog.open) return;
      event.preventDefault();
      if (event.repeat) return;
      const video = tvMedia();
      if (key === 'MediaPlay' || (key === 'MediaPlayPause' && video.paused)) video.play().catch(() => {});
      else video.pause();
      return;
    }
    if (key === 'MediaStop' && dialog.open) {
      event.preventDefault();
      if (!event.repeat) stopVideo();
      return;
    }
    if (kind === 'vod' && !dialog.open && ['PageUp','PageDown'].includes(key) && !editing) {
      const control = find(key === 'PageUp' ? '[data-page-previous]' : '[data-page-next]');
      event.preventDefault();
      if (!event.repeat && control && !control.disabled) control.click();
      return;
    }
    if (kind === 'vod' && dialog.open && (['MediaRewind','MediaFastForward'].includes(key) ||
        (target === media && ['ArrowLeft','ArrowRight'].includes(key)))) {
      event.preventDefault();
      if (Number.isFinite(media.duration)) {
        const direction = ['MediaRewind','ArrowLeft'].includes(key) ? -1 : 1;
        media.currentTime = Math.max(0,Math.min(media.duration,media.currentTime + direction * 10));
      }
      return;
    }
    if (kind === 'vod' && dialog.open && target === media && ['Enter',' ','Select','Accept','OK'].includes(key)) {
      event.preventDefault();
      if (!event.repeat) toggleVodPlayback();
      return;
    }
    if (['ChannelUp','ChannelDown','MediaTrackNext','MediaTrackPrevious'].includes(key) && dialog.open) {
      event.preventDefault();
      if (!event.repeat) showVideo(current + (['ChannelUp','MediaTrackNext'].includes(key) ? 1 : -1));
      return;
    }
    if (['Select','Accept','OK'].includes(key) || (event.repeat && key === 'Enter' && !editing)) {
      event.preventDefault();
      if (!event.repeat && target instanceof HTMLElement) target.click();
      return;
    }
    const directions = {ArrowLeft:[-1,0],ArrowRight:[1,0],ArrowUp:[0,-1],ArrowDown:[0,1]};
    if (!Object.hasOwn(directions,key) || (editing && (key === 'ArrowLeft' || key === 'ArrowRight'))) return;
    const region = (kind === 'vod' && dialog.open) || tvIsFullscreen() ? dialog : panel;
    const nodes = Array.from(region.querySelectorAll('button:not(:disabled), input:not(:disabled), video[controls], a[href], [tabindex="0"]'))
      .filter(node => !node.closest('[hidden]') && node.getClientRects().length);
    const rect = target instanceof HTMLElement ? target.getBoundingClientRect() : null;
    if (!rect || !region.contains(target)) {
      if (nodes.length) { event.preventDefault(); nodes[0].focus(); }
      return;
    }
    const [dx,dy] = directions[key];
    let best, distance = Infinity;
    for (const node of nodes) {
      if (node === target) continue;
      const candidate = node.getBoundingClientRect();
      const x = (candidate.left + candidate.right - rect.left - rect.right) / 2;
      const y = (candidate.top + candidate.bottom - rect.top - rect.bottom) / 2;
      const forward = x * dx + y * dy;
      const sideways = Math.abs(x * dy + y * dx);
      if (forward <= 1) continue;
      const score = forward + sideways * 3;
      if (score < distance) { distance = score; best = node; }
    }
    if (best) { event.preventDefault(); best.focus(); }
  }

  tvBackButton.onclick = tvBack;
  tvFullscreen.onclick = toggleTvFullscreen;
  window.addEventListener('keydown',fullscreenTvKey,true);
  panel.addEventListener('keydown',videoRemoteKey,true);
  document.addEventListener('fullscreenchange',syncVodFullscreen);
  document.addEventListener('fullscreenchange',syncTvFullscreen);

  function tvLayout(enabled) {
    if (enabled === !tvWorkspace.hidden) return;
    if (!enabled) {
      groupsVersion++;
      stopVideo();
      browser.append(videoList);
      panel.append(dialog);
    } else {
      tvChannels.append(videoList);
      find('[data-tv-player-slot]').append(dialog);
      tvGroups.textContent = 'Carregando grupos…';
    }
    tvWorkspace.hidden = !enabled;
    panel.toggleAttribute('data-tv-mode',enabled);
    tvFullscreen.hidden = !enabled;
  }

  function markTvSelection() {
    for (const button of tvGroups.querySelectorAll('[data-group]')) {
      button.setAttribute('aria-current',String(button.dataset.group === path));
    }
    for (const button of results.querySelectorAll('[data-channel]')) {
      button.setAttribute('aria-current',String(button.dataset.channel === tvChannel));
    }
  }

  async function loadTvGroups() {
    const version = ++groupsVersion;
    try {
      const groups = [];
      let page = 1, more;
      do {
        const data = await fetchJson('?' + new URLSearchParams({action:'videoVodCatalog',kind:'tv',page}));
        if (closed || kind !== 'tv' || version !== groupsVersion) return;
        groups.push(...data.items.filter(item => item.folder));
        more = data.more && data.items.every(item => item.folder);
        page++;
      } while (more);
      tvGroups.replaceChildren();
      for (const group of groups) {
        const button = videoButton(group.name,() => {
          lastTvGroup = group.path;
          navigate('tv',group.path,[{path:group.path,title:group.name}]);
        });
        button.dataset.group = group.path;
        tvGroups.append(button);
      }
      if (!groups.length) tvGroups.textContent = 'Todos os canais';
      markTvSelection();
      if (!path) showTvSidebar(!groups.length,true);
    } catch (error) {
      if (version === groupsVersion) tvGroups.textContent = error.message;
    }
  }

  function displayGuide({current, next: upcoming} = {}, empty = 'Sem programação disponível') {
    const format = program => {
      if (!program) return '';
      const start = tvClock.format(Number(program.starts) * 1000);
      const end = program.ends ? tvClock.format(Number(program.ends) * 1000) : '';
      return [end ? start + '–' + end : start, program.category].filter(Boolean).join(' · ');
    };
    find('[data-tv-now]').textContent = current?.title || empty;
    find('[data-tv-now-meta]').textContent = format(current);
    find('[data-tv-next]').textContent = upcoming?.title || '—';
    find('[data-tv-next-meta]').textContent = format(upcoming);
    const description = find('[data-tv-description]');
    description.textContent = current?.description || '';
    description.hidden = !description.textContent;
  }

  async function refreshTvGuide() {
    if (!tvChannel) return;
    const version = ++guideVersion;
    try {
      const guide = await fetchJson('?' + new URLSearchParams({action:'videoTvSchedule',id:tvChannel}));
      if (version === guideVersion) displayGuide(guide);
    } catch {
      if (version === guideVersion) displayGuide({},'Não foi possível consultar o guia');
    }
  }

  function updateTvStats() {
    const active = Boolean(tvChannel);
    const video = tvMedia();
    const height = active ? video.videoHeight : 0;
    const quality = height >= 2160 ? 'UHD' : height >= 1080 ? 'Full HD' : height >= 720 ? 'HD' : 'SD';
    const seconds = active ? tvBufferAhead(video) : 0;
    const tracks = active ? vhsPlayer?.audioTracks() || hlsPlayer?.audioTracks || video.audioTracks : null;
    const labels = tracks ? Array.from(tracks).filter(Boolean).map(track => [track.lang || track.language, track.label || track.name].filter(Boolean).join(' · ')).filter(Boolean) : [];
    const codec = active ? hlsPlayer?.levels?.[hlsPlayer.currentLevel]?.audioCodec || tsPlayer?.mediaInfo?.audioCodec : '';
    find('[data-tv-format]').textContent = active ? tvFormat || 'Aguardando dados' : '—';
    find('[data-tv-quality]').textContent = height ? `${quality} · ${video.videoWidth} × ${height}` : '—';
    find('[data-tv-audio]').textContent = [...new Set(labels),codec].filter(Boolean).join(' / ') || '—';
    find('[data-tv-buffer]').textContent = active ? seconds.toFixed(1).replace('.',',') + ' s disponíveis' : '—';
    tvWorkspace.querySelector('meter').value = seconds;
  }

  function tvErrorCode(value) {
    const code = Number(value);
    return Number.isInteger(code) && code >= 400 && code <= 599 ? ' (HTTP ' + code + ')' : '';
  }

  function clearVideoSource() {
    clearTimeout(startupTimer);
    tvAttempt++;
    tvFailed = null;
    tvBufferChanged = null;
    vhsPlayer?.dispose();
    vhsPlayer = null;
    videoJsHost.hidden = true;
    videoJsHost.replaceChildren();
    media.hidden = false;
    hlsPlayer?.destroy();
    hlsPlayer = null;
    tsPlayer?.destroy();
    tsPlayer = null;
    media.pause();
    media.removeAttribute('src');
    media.load();
  }

  function describeTvProbe(result) {
    const status = result.status ? 'HTTP ' + result.status : 'sem resposta HTTP';
    if (result.status >= 400) return 'Origem: ' + status + '.';
    if (result.format === 'mpegts') return 'Origem: ' + status + ', pacotes MPEG-TS recebidos pelo servidor.';
    if (result.format === 'hls') return 'Origem: ' + status + ', manifesto HLS recebido pelo servidor.';
    if (result.format === 'text') return 'Origem: ' + status + ', enviou uma página em vez de vídeo.';
    if (!result.bytes) return 'Origem: ' + status + ', nenhum dado de vídeo recebido' + (result.timeout ? ' no tempo esperado.' : '.');
    return 'Origem: ' + status + ', dados recebidos em um formato não reconhecido.';
  }

  async function diagnoseTv(sources, version, attempt, previous) {
    const source = sources.find(item => item.relay && item.transport === 'mpegts') || sources.find(item => item.relay);
    if (!source) return;
    const params = new URLSearchParams(source.relay.slice(1));
    params.set('action','videoTvProbe');
    const active = () => dialog.open && version === playbackRequest && attempt === tvAttempt;
    playerMessage.textContent = previous + ' Verificando a resposta da origem…';
    try {
      const probe = await fetchJson('?' + params);
      if (active()) playerMessage.textContent = previous + ' ' + describeTvProbe(probe);
    } catch (error) {
      if (active()) playerMessage.textContent = previous + ' Diagnóstico: ' + error.message;
    }
  }

  function startTvVideoJs(videojs, url, active, fail) {
    media.hidden = true;
    const video = document.createElement('video');
    video.className = 'video-js vjs-default-skin';
    video.playsInline = true;
    videoJsHost.hidden = false;
    videoJsHost.append(video);
    const player = videojs(video,{
      controls:!tvIsFullscreen(), autoplay:true, muted:false, liveui:true, preload:'auto', responsive:true, fluid:true,
      html5:{vhs:{overrideNative:true},nativeAudioTracks:false,nativeVideoTracks:false}
    });
    vhsPlayer = player;
    const align = () => {
      if (!active() || player.seeking() || player.error()) return;
      const nextTime = videoLiveStart(player.buffered(),player.seekable(),player.currentTime());
      if (nextTime !== null) player.currentTime(nextTime);
    };
    player.on('progress',align);
    player.on('loadeddata',align);
    player.on('waiting',align);
    player.on('playing',() => {
      if (!active()) return;
      clearTimeout(startupTimer);
      playerMessage.textContent = '';
    });
    player.on('error',() => {
      if (!active()) return;
      const code = player.error()?.code;
      if (code === 2) fail('O Video.js encontrou uma falha de rede ao carregar o HLS.');
      else if (code === 3) fail('O Video.js recebeu mídia, mas não conseguiu decodificá-la.');
      else fail('O Video.js não conseguiu iniciar este canal HLS.');
    });
    player.src({src:url,type:'application/x-mpegURL'});
    player.play()?.catch(error => {
      if (active() && error.name === 'NotAllowedError') {
        clearTimeout(startupTimer);
        playerMessage.textContent = 'Pressione ▶ para iniciar com som.';
      }
    });
  }

  async function startTv(sources, version, index = 0, previous = '') {
    clearVideoSource();
    const attempt = tvAttempt;
    const source = sources[index];
    if (!source) {
      playerMessage.textContent = previous || 'Nenhuma fonte foi disponibilizada para este canal.';
      retry.hidden = false;
      tvRoute.hidden = true;
      if (previous) diagnoseTv(sources,version,attempt,previous);
      return;
    }
    const active = () => dialog.open && version === playbackRequest && attempt === tvAttempt;
    let url;
    if (source.direct) {
      const original = new URL(source.direct);
      if (!['http:','https:'].includes(original.protocol) ||
          (original.protocol === 'http:' && location.protocol !== 'http:')) {
        await startTv(sources,version,index+1,previous);
        return;
      }
      url = original.href;
    } else {
      url = new URL(API + source.relay, location.href).href;
    }
    tvRoute.hidden = false;
    tvRoute.textContent = source.direct ? 'Conexão direta com a origem' : 'Conexão pela retransmissão do PHPDesktopAiR';
    tvFormat = [source.transport === 'mpegts' ? 'MPEG-TS' : source.transport === 'hls' ? 'HLS' : 'Vídeo', source.direct ? 'Direto' : 'Retransmissão'].join(' · ');
    updateTvStats();
    const label = source.transport === 'mpegts' ? 'MPEG-TS' : source.transport === 'hls'
      ? (preferVideoJs ? 'HLS via Video.js' : 'HLS via hls.js') : 'vídeo';
    playerMessage.textContent = 'Aguardando transmissão (' + label + ')…';
    let received = false, mediaFailed = false;
    let isLive = source.transport === 'mpegts';
    const alignLive = () => {
      if (!active() || !isLive || media.seeking || media.error) return;
      const nextTime = videoLiveStart(media.buffered,media.seekable,media.currentTime,hlsPlayer?.liveSyncPosition);
      if (nextTime !== null) {
        try { media.currentTime = nextTime; }
        catch { return; } // Retry on the next buffered segment.
      }
    };
    const fail = message => {
      if (!active()) return;
      const detail = [previous, source.direct ? 'Conexão direta: ' + message : message].filter(Boolean).join(' ');
      startTv(sources,version,index + 1,detail);
    };
    tvFailed = () => {
      if (!active()) return;
      if (hlsPlayer || tsPlayer) mediaFailed = true;
      else fail('O navegador não decodificou a transmissão ' + label + '.');
    };
    startupTimer = setTimeout(() => {
      fail(received || mediaFailed ? 'O player ' + label + ' abriu a transmissão, mas nenhuma imagem foi decodificada.'
        : 'Nenhuma imagem chegou por ' + label + ' no tempo esperado.');
    },15000);
    const play = () => media.play().catch(error => {
      if (!active() || error.name !== 'NotAllowedError') return;
      if (media.readyState >= 2) clearTimeout(startupTimer);
      playerMessage.textContent = 'Pressione ▶ para iniciar o canal.';
    });
    tvBufferChanged = alignLive;
    try {
      if (source.transport === 'mpegts') {
        const mpegts = await loadVideoMpegTs();
        if (!active()) return;
        if (!mpegts.getFeatureList().mseLivePlayback) throw new Error('O navegador não oferece suporte a MPEG-TS ao vivo.');
        tsPlayer = mpegts.createPlayer({type:'mpegts',isLive:true,url},{enableWorker:false,enableStashBuffer:false,lazyLoad:false});
        tsPlayer.on(mpegts.Events.ERROR, (type,detail,info) => {
          if (!active()) return;
          const code = tvErrorCode(info?.code);
          const network = /network/i.test(String(type));
          fail(network ? 'A origem MPEG-TS não entregou o canal' + code + '.'
            : 'O navegador não decodificou MPEG-TS; confira o codec da faixa.');
        });
        if (mpegts.Events.MEDIA_INFO) tsPlayer.on(mpegts.Events.MEDIA_INFO, () => { received = true; });
        tsPlayer.attachMediaElement(media);
        tsPlayer.load();
        play();
      } else if (source.transport === 'hls') {
        if (preferVideoJs) {
          const videojs = await loadTvVideoJs();
          if (active()) startTvVideoJs(videojs,url,active,fail);
          return;
        }
        const native = !!media.canPlayType('application/vnd.apple.mpegurl');
        let Hls;
        try { Hls = await loadVideoHls(); }
        catch (error) { if (!native) throw error; }
        if (!active()) return;
        if (!Hls?.isSupported()) {
          if (!native) throw new Error('O navegador não oferece suporte a HLS.');
          isLive = true;
          media.src = url;
          play();
          return;
        }
        hlsPlayer = new Hls({enableWorker:false,lowLatencyMode:false,liveDurationInfinity:true,startPosition:-1});
        hlsPlayer.on(Hls.Events.ERROR, (_,data) => {
          if (data.fatal) fail('A origem HLS não entregou um fluxo reproduzível' + tvErrorCode(data.response?.code) + '.');
        });
        hlsPlayer.on(Hls.Events.MANIFEST_PARSED, () => { if (active()) play(); });
        hlsPlayer.on(Hls.Events.LEVEL_LOADED, (_,data) => {
          if (active()) isLive = data.details?.live === true;
        });
        hlsPlayer.on(Hls.Events.FRAG_LOADED, () => { received = true; });
        hlsPlayer.on(Hls.Events.BUFFER_APPENDED, alignLive);
        hlsPlayer.on(Hls.Events.MEDIA_ATTACHED, () => { if (active()) hlsPlayer.loadSource(url); });
        hlsPlayer.attachMedia(media);
      } else {
        media.src = url;
        play();
      }
    } catch (error) { fail(error.message); }
  }

  async function showVideo(index) {
    const item = queue[index];
    if (!item) return;
    const version = ++playbackRequest;
    clearVideoSource();
    current = index;
    find('#video-track-title').textContent = item.details?.title || item.name;
    playerMessage.textContent = '';
    tvRoute.hidden = true;
    retry.hidden = true;
    const target = kind;
    if (target === 'tv') {
      media.muted = false;
      tvOverlay.hidden = true;
      media.controls = !tvIsFullscreen();
    } else media.controls = true;
    switchTvPlayer.hidden = target !== 'tv';
    vodPlayButton.hidden = target !== 'vod';
    prev.disabled = index === 0;
    next.disabled = index >= queue.length - 1;
    random.hidden = kind !== 'clips';
    if (target === 'tv') {
      if (tvChannel !== item.path) {
        tvChannel = item.path;
        displayGuide({},'Consultando programação…');
        refreshTvGuide();
      }
      tvFormat = '';
      markTvSelection();
      updateTvStats();
      clearInterval(tvTimer);
      clearInterval(guideTimer);
      tvTimer = setInterval(updateTvStats,1000);
      guideTimer = setInterval(refreshTvGuide,60000);
      find('[data-tv-placeholder]').hidden = true;
    }
    if (!dialog.open) {
      lastFocus = document.activeElement;
      if (target === 'tv') dialog.show();
      else {
        if (target === 'vod') {
          dialog.setAttribute('data-vod-expanded','');
          vodSurface.append(...dialog.childNodes);
          dialog.append(vodSurface);
        }
        dialog.showModal();
        if (target === 'vod') {
          vodSurface.requestFullscreen?.().catch(() => {});
          vodPlayButton.focus();
        }
      }
    }
    try {
      if (!videoKinds[target].remote) {
        media.src = videoUrl('videoStream',target,item.path);
      } else {
        const source = await fetchJson('?' + new URLSearchParams({action:'videoVodSource',kind:target,path:item.path,
          directHttp:target === 'tv' && location.protocol === 'http:' ? '1' : '0'}));
        if (!dialog.open || version !== playbackRequest) return;
        if (target === 'tv') {
          await startTv(source.sources ?? [],version);
          return;
        }
        const {url,hls} = source;
        if (new URL(url).protocol === 'http:' && location.protocol === 'https:') {
          const message = find('[data-player-message]');
          const link = document.createElement('a');
          link.href = url;
          link.target = '_blank';
          link.rel = 'noopener noreferrer';
          link.textContent = 'Abrir endereço original';
          message.replaceChildren('A origem deste vídeo usa HTTP. Abra o endereço original em outra aba ou use uma fonte HTTPS para reproduzir aqui. ',link);
          return;
        }
        if (hls && !media.canPlayType('application/vnd.apple.mpegurl')) {
          const Hls = await loadVideoHls();
          if (!dialog.open || version !== playbackRequest) return;
          if (!Hls.isSupported()) throw new Error('Este navegador não dispõe de reprodução HLS.');
          hlsPlayer = new Hls({enableWorker:false,lowLatencyMode:target !== 'tv'});
          hlsPlayer.on(Hls.Events.ERROR, (_,data) => {
            if (data.fatal && version === playbackRequest) {
              find('[data-player-message]').textContent = 'A reprodução HLS falhou. Confira a disponibilidade, os codecs e o CORS da origem.';
            }
          });
          hlsPlayer.on(Hls.Events.MANIFEST_PARSED, () => {
            if (version === playbackRequest) media.play().catch(() => {});
          });
          hlsPlayer.loadSource(url);
          hlsPlayer.attachMedia(media);
          return;
        }
        media.src = url;
      }
      media.play().catch(() => {});
    } catch (error) {
      if (dialog.open && version === playbackRequest) {
        playerMessage.textContent = error.message;
        retry.hidden = target !== 'tv';
      }
    }
  }
  function stopVideo() {
    dialog.removeAttribute('data-vod-native');
    dialog.removeAttribute('data-vod-expanded');
    if (document.fullscreenElement === dialog || document.fullscreenElement === vodSurface) document.exitFullscreen().catch(() => {});
    dialog.removeAttribute('data-tv-expanded');
    tvFocusBeforeFullscreen = null;
    tvFullscreen.textContent = 'Tela cheia';
    playbackRequest++;
    clearVideoSource();
    if (dialog.open) dialog.close();
    if (vodSurface.parentNode === dialog) vodSurface.replaceWith(...vodSurface.childNodes);
    if (tvChannel) {
      tvChannel = '';
      tvFormat = '';
      guideVersion++;
      clearInterval(tvTimer);
      clearInterval(guideTimer);
      find('[data-tv-placeholder]').hidden = false;
      displayGuide({},'Selecione um canal');
      markTvSelection();
      updateTvStats();
    }
  }
  find('[data-close-player]').onclick = stopVideo;
  dialog.oncancel = event => { if (kind === 'tv' || kind === 'vod') { event.preventDefault(); stopVideo(); } };
  dialog.onclose = () => {
    if (!dialog.open) { playbackRequest++; clearVideoSource(); }
    if (lastFocus?.isConnected) lastFocus.focus();
  };
  for (const event of ['progress','loadeddata','waiting']) {
    media.addEventListener(event, () => tvBufferChanged?.());
  }
  media.onplaying = () => {
    clearTimeout(startupTimer);
    if (kind === 'tv') playerMessage.textContent = '';
  };
  retry.onclick = () => showVideo(current);
  switchTvPlayer.onclick = () => {
    setTvEngine(preferVideoJs ? 'hlsjs' : 'videojs');
    showVideo(current);
  };
  media.onerror = () => {
    if (kind === 'tv' && tvFailed && media.error?.code !== 1) { tvFailed(); return; }
    if (kind !== 'tv' && media.hasAttribute('src')) find('[data-player-message]').textContent = 'O navegador não conseguiu reproduzir o formato ou codec deste vídeo.';
  };
  media.onended = () => { if (kind === 'clips') showVideo(current + 1); };
  prev.onclick = () => showVideo(current - 1);
  next.onclick = () => showVideo(current + 1);
  random.onclick = () => {
    shuffle = !shuffle;
    random.setAttribute('aria-pressed',String(shuffle));
    if (shuffle) queue = queue.slice(0,current + 1).concat(shuffleMusicTracks(queue.slice(current + 1)));
    else {
      const currentPath = queue[current]?.path;
      queue = clipOrder.slice();
      current = queue.findIndex(item => item.path === currentPath);
    }
    next.disabled = current >= queue.length - 1;
    prev.disabled = current <= 0;
  };

  function renderItems() {
    const query = search.value.trim().toLocaleLowerCase('pt-BR');
    if (!kind) return;
    const matches = videoKinds[kind].remote ? items : items.filter(item => [item.name,item.details?.title,item.details?.genre,item.details?.artist]
      .some(value => value?.toLocaleLowerCase('pt-BR').includes(query)));
    const fragment = document.createDocumentFragment();
    for (const item of matches) {
      const card = document.createElement('article');
      card.className = 'video-card';
      if (kind === 'movies' || (kind === 'vod' && (path === 'movies' || path.startsWith('movies/'))) || (!['clips','tv','home-videos','private'].includes(kind) && item.folder)) card.dataset.dvd = '';
      const title = document.createElement('strong');
      title.textContent = item.details?.title || item.name;
      const hint = document.createElement('small');
      hint.textContent = [item.details?.year,item.details?.genre,item.details?.artist].filter(Boolean).join(' · ');
      const open = videoButton('', () => {
        if (item.folder) {
          navigate(kind,item.path,[...breadcrumbs,{path:item.path,title:title.textContent,parentPage:page}]);
        } else {
          if (kind === 'tv' && item.path === tvChannel && dialog.open) {
            toggleTvFullscreen();
            return;
          }
          if (kind === 'tv') {
            overlayGroup = path;
            overlayPage = page;
          }
          clipOrder = matches.filter(entry => !entry.folder);
          queue = clipOrder.slice();
          if (kind === 'clips' && shuffle) queue = [item,...shuffleMusicTracks(queue.filter(entry => entry !== item))];
          showVideo(queue.indexOf(item));
        }
      });
      open.classList.add('video-card-open');
      if (kind === 'vod') open.dataset.vodPath = item.path;
      if (kind === 'tv' && !item.folder) {
        open.dataset.channel = item.path;
        open.setAttribute('aria-current',String(item.path === tvChannel));
      }
      open.append(videoArtwork(kind,item),title,hint);
      card.append(open);
      if (item.details?.plot) {
        const about = document.createElement('details'), summary = document.createElement('summary'), plot = document.createElement('p');
        summary.textContent = 'Sinopse';
        plot.textContent = item.details.plot;
        about.append(summary,plot);
        card.append(about);
      }
      if (item.canEdit) card.append(videoButton('Editar informações',() => edit(kind,item)));
      fragment.append(card);
    }
    results.replaceChildren(fragment);
    if (!matches.length && items.length) status.textContent = 'Nenhum resultado para a busca.';
    else status.textContent = status.dataset.feedback || '';
  }

  async function navigate(target, directory = '', route = [], keepSearch = false, requestedPage = 1, focusPath = '') {
    const focusPage = target === 'vod' && Boolean(document.activeElement?.closest('[data-pages]'));
    clearTimeout(searchTimer);
    const version = ++request;
    const enteringTv = target === 'tv' && tvWorkspace.hidden;
    tvLayout(target === 'tv');
    kind = target;
    path = directory;
    if (target === 'tv') markTvSelection();
    breadcrumbs = route;
    page = requestedPage;
    const pages = find('[data-pages]');
    pages.hidden = true;
    const fromHome = !home.hidden;
    browser.hidden = false;
    browser.dataset.videoKind = kind;
    if (!keepSearch) search.value = '';
    if (target === 'tv') {
      if (enteringTv || (!directory && !keepSearch)) loadTvGroups();
      showTvSidebar(Boolean(directory) || (!enteringTv && keepSearch && !tvChannels.hidden));
      if (directory && !keepSearch) tvBackButton.focus();
    }
    find('[data-title]').textContent = route.at(-1)?.title || videoKinds[kind].name;
    find('[data-route]').replaceChildren(videoButton('Bibliotecas',loadHome),
      videoButton(videoKinds[kind].name,() => navigate(kind)),
      ...route.slice(0,-1).map((parent,index) => videoButton(parent.title,() => navigate(kind,parent.path,route.slice(0,index+1)))));
    home.hidden = true;
    if (fromHome && target !== 'tv') find('[data-route] button')?.focus();
    results.replaceChildren();
    items = [];
    status.dataset.feedback = 'Carregando…';
    status.textContent = status.dataset.feedback;
    try {
      const remote = videoKinds[target].remote;
      const params = new URLSearchParams({action:remote ? 'videoVodCatalog' : 'videoCatalog',kind:target,path:directory});
      if (remote) {
        params.set('q',search.value.trim());
        params.set('page',String(requestedPage));
      }
      const data = await fetchJson('?' + params);
      if (closed || version !== request) return;
      items = target === 'tv' ? data.items.filter(item => !item.folder) : data.items;
      status.dataset.feedback = data.partial ? 'A pasta excedeu o limite de leitura.' : !items.length ? (remote ? 'Nenhuma entrada encontrada.' : 'Nenhum vídeo ou subpasta encontrado. Exemplo: ' + videoKinds[target].placeholder) : '';
      renderItems();
      if (remote && (requestedPage > 1 || data.more)) {
        const previousPage = videoButton('Página anterior',() => navigate(target,directory,route,true,requestedPage-1));
        const nextPage = videoButton('Próxima página',() => navigate(target,directory,route,true,requestedPage+1));
        previousPage.dataset.pagePrevious = '';
        nextPage.dataset.pageNext = '';
        previousPage.disabled = requestedPage <= 1;
        nextPage.disabled = !data.more;
        pages.replaceChildren(previousPage,'Página ' + requestedPage,nextPage);
        pages.hidden = false;
      }
      if (target === 'vod' && !panel.hidden && document.activeElement !== search) {
        const cards = [...results.querySelectorAll('[data-vod-path]')];
        const selected = cards.find(card => card.dataset.vodPath === focusPath) || cards[0] || search;
        if (!keepSearch || focusPage || document.activeElement === document.body) selected.focus();
      }
      if (target === 'tv' && !tvChannels.hidden && (!keepSearch || document.activeElement === document.body)) showTvSidebar(true,true);
    } catch (error) {
      if (!closed && version === request) status.textContent = error.message;
    }
  }

  const homeBackdrop = find('[data-home-backdrop]');
  const backdropImage = homeBackdrop.querySelector('img');
  const backdropSymbol = homeBackdrop.querySelector('span');
  backdropImage.onload = () => { backdropImage.hidden = false; };
  backdropImage.onerror = () => { backdropImage.hidden = true; };

  function previewVideoCategory(button) {
    const category = button?.dataset.videoKind;
    if (category) homeBackdrop.dataset.videoKind = category;
    else delete homeBackdrop.dataset.videoKind;
    backdropSymbol.textContent = videoKinds[category]?.symbol || '';
    const cover = button?.querySelector('.video-art img')?.getAttribute('src');
    if (cover === backdropImage.getAttribute('src')) return;
    backdropImage.hidden = true;
    if (cover) backdropImage.src = cover;
    else backdropImage.removeAttribute('src');
  }

  let lastHomeCategory = '';
  function homeCategoryFocus(button) {
    if (!button) return;
    button.focus({preventScroll:true});
    button.scrollIntoView({block:'nearest',inline:'nearest'});
  }

  home.addEventListener('focusin', event => {
    const button = event.target.closest('.video-category');
    if (!button) return;
    lastHomeCategory = button.dataset.videoKind;
    previewVideoCategory(button);
    for (const category of home.querySelectorAll('.video-category')) category.tabIndex = category === button ? 0 : -1;
  });

  home.addEventListener('pointerover',event => {
    const button = event.target.closest('.video-category');
    if (button && event.pointerType === 'mouse') previewVideoCategory(button);
  });
  home.addEventListener('pointerleave',() => previewVideoCategory(home.querySelector('.video-category[tabindex="0"]')));

  panel.addEventListener('keydown', event => {
    if (home.hidden || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) return;
    const {key} = event;
    const buttons = [...home.querySelectorAll('.video-category')];
    const selected = buttons.indexOf(document.activeElement);
    if (['Escape','BrowserBack','GoBack','Back','NavigateBackward','Backspace'].includes(key)) {
      event.preventDefault();
      if (!event.repeat) closeFileWindow(state);
    } else if (['ArrowLeft','ArrowRight','Home','End'].includes(key) && buttons.length) {
      event.preventDefault();
      let next = Math.max(0,selected);
      if (key === 'Home') next = 0;
      else if (key === 'End') next = buttons.length - 1;
      else if (selected >= 0) next = Math.max(0, Math.min(buttons.length - 1,selected + (key === 'ArrowRight' ? 1 : -1)));
      else next = buttons.findIndex(button => button.tabIndex === 0);
      homeCategoryFocus(buttons[next]);
    } else if (selected >= 0 && (['Select','Accept','OK'].includes(key) || (key === 'Enter' && event.repeat))) {
      event.preventDefault();
      if (!event.repeat) buttons[selected].click();
    }
  });

  async function loadHome(focusTv = false) {
    clearTimeout(searchTimer);
    const version = ++request;
    tvLayout(false);
    kind = '';
    browser.hidden = true;
    home.hidden = false;
    home.textContent = 'Carregando bibliotecas…';
    previewVideoCategory();
    try {
      const {categories,tvEngine} = await api('videoHome');
      if (closed || version !== request) return;
      setTvEngine(tvEngine);
      const visible = categories.filter(entry => entry.available && Object.hasOwn(videoKinds,entry.kind));
      if (!visible.length) {
        home.textContent = 'Nenhuma biblioteca configurada e liberada para esta conta.';
        return;
      }
      home.replaceChildren(...visible.map(entry => {
        const info = videoKinds[entry.kind];
        const button = videoButton('',() => navigate(entry.kind));
        button.dataset.videoKind = entry.kind;
        button.classList.add('video-category');
        button.tabIndex = -1;
        const title = document.createElement('strong'), description = document.createElement('span');
        title.textContent = info.name;
        description.textContent = info.intro;
        const copy = document.createElement('span');
        copy.className = 'video-category-copy';
        copy.append(title,description);
        button.append(videoArtwork(entry.kind,{path:'',cover:entry.cover}),copy);
        return button;
      }));
      const buttons = [...home.querySelectorAll('.video-category')];
      const preferred = focusTv === true ? 'tv' : lastHomeCategory;
      const selected = buttons.find(button => button.dataset.videoKind === preferred) || buttons[0];
      selected.tabIndex = 0;
      previewVideoCategory(selected);
      if (!panel.hidden) homeCategoryFocus(selected);
    } catch (error) { if (!closed && version === request) home.textContent = error.message; }
  }

  search.oninput = () => {
    if (!kind || !videoKinds[kind].remote) { renderItems(); return; }
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => navigate(kind,path,breadcrumbs,true),250);
  };
  find('[data-refresh]').onclick = () => navigate(kind,path,breadcrumbs,true,page);
  const state = registerFileWindow(key,{name:'Central de Vídeos'},panel);
  state.remoteHome = true;
  state.openVideoCategory = target => {
    if (!Object.hasOwn(videoKinds,target)) return;
    if (dialog.open) stopVideo();
    lastHomeCategory = target;
    return navigate(target);
  };
  state.reload = loadHome;
  state.refreshGuide = refreshTvGuide;
  state.onHide = () => { if (dialog.open) stopVideo(); if (editor.open) editor.close(); };
  state.onShow = () => { if (kind) navigate(kind,path,breadcrumbs,true,page); else loadHome(); };
  state.setTvEngine = setTvEngine;
  state.onClose = () => { window.removeEventListener('keydown',fullscreenTvKey,true); document.removeEventListener('fullscreenchange',syncTvFullscreen); document.removeEventListener('fullscreenchange',syncVodFullscreen); closed = true; clearTimeout(searchTimer); stopVideo(); if (editor.open) editor.close(); };
  if (category) state.openVideoCategory(category);
  else loadHome();
}

document.querySelector('[data-open-video-library]').onclick = () => {
  try { openVideoLibrary(); } catch (error) { toast(error.message,true); }
};

let videoShortcutRequest = 0;

async function refreshVideoDesktopShortcuts() {
  const version = ++videoShortcutRequest;
  const group = desktopHome.querySelector('[data-app-group="Multimídia"] .desktop-grid');
  if (!appAvailable('video-library')) return;
  try {
    const {categories} = await api('videoHome');
    if (version !== videoShortcutRequest || !appAvailable('video-library')) return;
    const available = new Set(categories.filter(entry => entry.available).map(entry => entry.kind));
    const existing = new Map([...group.querySelectorAll('[data-video-shortcut]')].map(tile => [tile.dataset.videoShortcut,tile]));
    for (const [kind,info] of Object.entries(videoKinds)) {
      let tile = existing.get(kind);
      if (!tile && !available.has(kind)) continue;
      if (!tile) {
        tile = videoButton('',() => {
          try { openVideoLibrary(kind); }
          catch (error) { toast(error.message,true); }
        });
        tile.className = 'desktop-tile';
        tile.dataset.desktopApp = 'video-library';
        tile.dataset.videoShortcut = kind;
        const icon = document.createElement('span');
        icon.className = 'desktop-icon desktop-video-category';
        icon.setAttribute('aria-hidden','true');
        icon.textContent = info.symbol;
        tile.append(icon,info.name);
        formatDesktopTile(tile);
        group.append(tile);
      }
      tile.hidden = !available.has(kind);
      tile.dataset.categoryAvailable = String(available.has(kind));
    }
    refreshDesktopGroups();
  } catch {
    // The main Central de Vídeos shortcut can still show errors inside its own window.
  }
}
