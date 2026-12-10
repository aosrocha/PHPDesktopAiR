'use strict';

async function openKaraokeSettings() {
  const {settings}=await api('karaokeSettings');
  openModal('Pastas do Karaokê',`
    <p>Escolha um local ou uma subpasta. Para aparecer na lista, o local e o aplicativo Karaokê precisam estar permitidos no mesmo grupo em Painel de Controle → Grupos.</p>
    <div class="karaoke-folders">
      <fieldset data-karaoke-folder="songs"><legend>Músicas MIDI e KAR</legend></fieldset>
      <fieldset data-karaoke-folder="images"><legend>Imagens de fundo (opcional)</legend></fieldset>
    </div>`, async ()=>{
    try {
      await api('karaokeSettings',{method:'POST',data:settings});
      toast('Pastas do Karaokê salvas.');
    } catch (error) {
      toast(error.message,true);
      return true;
    }
  },'Salvar');
  for (const group of document.querySelectorAll('[data-karaoke-folder]')) {
    const kind=group.dataset.karaokeFolder;
    group.insertAdjacentHTML('beforeend',`
      <output aria-live="polite"></output><div class="karaoke-folder-actions">
      <button type="button" class="btn" data-up>Voltar</button>
      <select aria-label="Subpastas"></select>
      <button type="button" class="btn" data-use>Usar esta pasta</button>
      <button type="button" class="btn" data-clear>Limpar</button></div>
      <small data-current role="status"></small><ul data-unavailable hidden></ul>`);
    const select=group.querySelector('select'), chosen=group.querySelector('output');
    const current=group.querySelector('[data-current]'), use=group.querySelector('[data-use]');
    const up=group.querySelector('[data-up]');
    const notices=group.querySelector('[data-unavailable]');
    let path='', request=0;
    const update=()=>{ chosen.textContent=settings[kind] || 'Nenhuma pasta selecionada'; };
    async function browse(next) {
      const id=++request;
      use.disabled=select.disabled=up.disabled=true;
      current.textContent='Carregando pastas…';
      try {
        const {folders,unavailable=[]}=await fetchJson('?action=karaokeFolders&'+new URLSearchParams({path:next}));
        if (id!==request) return;
        path=next;
        select.replaceChildren(new Option(folders.length?'Abrir pasta…':'Sem subpastas',''));
        for (const folder of folders) select.add(new Option(folder.name,folder.path));
        current.textContent=path || (folders.length ? 'Raiz virtual' :
          unavailable.length ? 'Nenhum dos locais autorizados está disponível.' : 'Nenhum local autorizado para o Karaokê.');
        notices.replaceChildren(...unavailable.map(({name,reason})=>{
          const item=document.createElement('li');
          item.textContent=name+' — '+reason;
          return item;
        }));
        notices.hidden=!unavailable.length;
        use.disabled=!path;
        up.disabled=!path;
        select.disabled=!folders.length;
      } catch (error) {
        if (id!==request) return;
        current.textContent=error.message;
        up.disabled=!path;
        use.disabled=!path;
        select.disabled=select.options.length<2;
        select.selectedIndex=0;
      }
    }
    select.onchange=()=>{ if (select.value) browse(select.value); };
    up.onclick=()=>browse(path.slice(0,path.lastIndexOf('/')));
    use.onclick=()=>{ settings[kind]=path; update(); };
    group.querySelector('[data-clear]').onclick=()=>{ settings[kind]=''; update(); };
    update();
    browse('');
  }
}

function openKaraokeImport(onImported) {
  openModal('Importar música',`
    <form class="karaoke-import">
      <label>Arquivo <input type="file" name="file" accept=".kar,.mid,.midi,.mk1,.st3,.mp4" required></label>
      <label>Artista ou banda <input name="artist" type="text" required maxlength="180"></label>
      <label>Nome da música <input name="title" type="text" required maxlength="180"></label>
      <label>Álbum <input name="album" type="text" maxlength="180"></label>
      <label>Ano <input name="year" type="text" inputmode="numeric" pattern="[1-9][0-9]{3}" maxlength="4"></label>
      <label>Gênero <input name="genre" type="text" maxlength="100"></label>
      <div class="karaoke-folder-actions">
        <button class="btn" type="button" data-discogs>Consultar Discogs</button>
        <a class="btn" data-discogs-web href="https://www.discogs.com/search/" target="_blank" rel="noopener">Abrir busca no Discogs</a>
        <a class="btn" data-immub href="https://immub.org/" target="_blank" rel="noopener">Pesquisar no IMMuB</a>
      </div>
      <div data-music-suggestions role="status" aria-live="polite"></div>
    </form>`,async ()=>{
    if (!form.reportValidity() || saving) return true;
    saving=true;
    const submit=document.querySelector('#modalOk');
    submit.disabled=true;
    try {
      const result=await api('karaokeImport',{method:'POST',formData:new FormData(form)});
      toast('Música importada como '+result.name);
      onImported(result.name);
    } finally {
      saving=false;
      if (form.isConnected) submit.disabled=false;
    }
  },'Importar');
  const form=document.querySelector('.karaoke-import'), suggestions=form.querySelector('[data-music-suggestions]');
  const search=form.querySelector('[data-discogs]');
  let saving=false, revision=0;
  const values=()=>({artist:form.elements.artist.value.trim(),title:form.elements.title.value.trim()});
  const update=()=>{
    revision++;
    search.disabled=false;
    suggestions.replaceChildren();
    const {artist,title}=values();
    const query=[artist,title].filter(Boolean).join(' ');
    form.querySelector('[data-discogs-web]').href='https://www.discogs.com/search/?'+new URLSearchParams({q:query,type:'release'});
    form.querySelector('[data-immub]').href=query?'https://www.google.com/search?'+new URLSearchParams({q:'site:immub.org '+query}):'https://immub.org/';
  };
  form.elements.artist.oninput=form.elements.title.oninput=update;
  update();
  search.onclick=async ()=>{
    const data=values();
    if (!data.artist || !data.title) {
      suggestions.textContent='Informe o artista e a música para pesquisar.';
      return;
    }
    const current=++revision;
    search.disabled=true;
    suggestions.textContent='Consultando Discogs…';
    try {
      const {enabled,results}=await api('musicLookup',{method:'POST',data});
      if (!form.isConnected || current!==revision) return;
      if (!enabled || !results.length) {
        suggestions.textContent=enabled?'Nenhum lançamento encontrado.':'Configure o token do Discogs ou abra a busca no site.';
        return;
      }
      const list=document.createElement('ul');
      for (const result of results) {
        const item=document.createElement('li'), link=document.createElement('a');
        link.href=result.url;
        link.target='_blank';
        link.rel='noopener';
        link.textContent=result.label+(result.year?' · '+result.year:'')+' · Data provided by Discogs';
        item.append(link);
        list.append(item);
      }
      const notice=document.createElement('p');
      notice.textContent='This application uses Discogs’ API but is not affiliated with, sponsored or endorsed by Discogs. ‘Discogs’ is a trademark of Zink Media, LLC.';
      suggestions.replaceChildren(list,notice);
    } catch (error) {
      if (form.isConnected && current===revision) suggestions.textContent=error.message;
    } finally {
      if (current===revision) search.disabled=false;
    }
  };
}

function openKaraoke() {
  if (!appAvailable('karaoke')) return;
  const key='app:karaoke', existing=fileWindows.get(key);
  if (existing) { showFileWindow(existing); return; }
  const panel=document.createElement('section');
  panel.className='office-document native-app pf-karaoke';
  panel.hidden=true;
  panel.setAttribute('role','dialog');
  panel.setAttribute('aria-label','Karaokê');
  panel.innerHTML=`
    <header class="office-titlebar"><span class="office-brand"><span aria-hidden="true">♫</span><strong>Karaokê</strong></span>
      <span class="office-filename">PHPFileMan</span>
      <button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
      <button type="button" class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
      <button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar">×</button>
    </header>
    <main class="karaoke-layout">
      <aside class="karaoke-library"><h2>Músicas</h2>
        <input type="search" aria-label="Buscar música" placeholder="Buscar música">
        <select size="8" aria-label="Biblioteca de músicas" data-songs></select>
        <button type="button" class="btn primary" data-import>＋ Importar música</button>
        <button type="button" class="btn" data-reload>↻ Atualizar biblioteca</button>
        <div class="small muted" data-library-status role="status"></div>
      </aside>
      <section class="karaoke-player">
        <div class="karaoke-stage">
          <img alt="" hidden>
          <video playsinline preload="metadata" hidden></video>
          <div class="karaoke-lyrics"><div data-line><span>Selecione uma música</span></div><div data-next></div></div>
        </div>
        <div class="karaoke-controls">
          <strong data-title>Reprodução</strong><span class="small muted" data-track-status role="status"></span>
          <input type="range" min="0" max="0" step=".05" value="0" aria-label="Posição da música" data-position disabled>
          <div class="karaoke-transport">
            <button type="button" class="btn primary" data-play disabled>▶ Tocar</button>
            <button type="button" class="btn" data-stop disabled>■ Parar</button>
            <span data-time>0:00 / 0:00</span>
            <button type="button" class="btn" data-stage-fullscreen aria-pressed="false">⛶ Tela cheia</button>
            <label>Volume <input type="range" min="0" max="1" step=".01" value=".65" aria-label="Volume" data-volume></label>
          </div>
        </div>
      </section>
    </main>`;
  const find=selector=>panel.querySelector(selector);
  const tracks=find('[data-songs]'), search=find('[type=search]'), play=find('[data-play]'), stop=find('[data-stop]');
  const slider=find('[data-position]'), title=find('[data-title]'), time=find('[data-time]'), volume=find('[data-volume]');
  const lyric=find('[data-line]'), next=find('[data-next]'), photo=find('img');
  const player=find('.karaoke-player'), video=find('video'), fullscreen=find('[data-stage-fullscreen]');
  const videoMode=()=>!video.hidden;
  const notesStatus=find('[data-track-status]'), libraryStatus=find('[data-library-status]');
  const endpoint=(kind,name)=>API+'?'+new URLSearchParams({action:'karaokeMedia',kind,name});
  let songs=[], images=[], catalog={}, song=null, lines=[], loaded='', position=0, origin=0, playing=false;
  let audio=null, gain=null, noise=null, timer=0, animation=0, noteIndex=0, shownLine=-2, slide=-2;
  let trackRequest=null, closed=false, libraryRequest=0, playbackRequest=0;
  const voices=new Set();
  const timbres=new Map();
  // Families of General MIDI instruments, with harmonic amplitudes and envelope timings.
  const instruments=[
    [[1,.64,.28,.12],.008,.19,.3,.12], [[1,.3,.53,.22,.18],.005,.26,.16,.17],
    [[1,.58,.13,.24,.12],.016,.13,.88,.11], [[1,.52,.25,.13,.09],.006,.24,.24,.12],
    [[1,.46,.22,.07],.008,.21,.54,.11], [[1,.36,.38,.13,.08],.045,.22,.78,.23],
    [[1,.15,.53,.03],.08,.22,.78,.24], [[1,.6,.34,.19,.15],.023,.16,.7,.14],
    [[1,.1,.43,.1,.2],.032,.25,.69,.12], [[1,.13,.06],.034,.17,.83,.12],
    [[1,.5,.26,.13],.012,.17,.67,.14], [[1,.26,.32,.18],.09,.24,.75,.3],
    [[1,.32,.16,.25],.12,.27,.76,.35], [[1,.62,.25,.1,.14],.008,.23,.27,.16],
    [[1,.19,.43,.31],.006,.24,.1,.21], [[1,.41,.26,.12,.18],.045,.21,.43,.24]
  ];
  const clock=()=>playing ? Math.max(0,audio.currentTime-origin) : position;
  const format=seconds=>{
    const whole=Math.floor(seconds);
    return Math.floor(whole/60)+':'+String(whole%60).padStart(2,'0');
  };
  const trackLabel=name=>Object.hasOwn(catalog,name)?catalog[name].artist+' — '+catalog[name].title:name;
  function renderSongs() {
    const normalized=value=>value.toLocaleLowerCase('pt-BR').normalize('NFD').replace(/\p{Diacritic}/gu,'');
    const query=normalized(search.value);
    const options=document.createDocumentFragment();
    for (const name of songs) {
      const label=trackLabel(name);
      if (normalized(name+' '+label).includes(query)) options.append(new Option(label,name));
    }
    tracks.replaceChildren(options);
    tracks.value=loaded;
  }
  async function library() {
    const id=++libraryRequest;
    libraryStatus.textContent='Carregando biblioteca…';
    try {
      const data=await fetchJson('?action=karaokeLibrary');
      if (closed || id!==libraryRequest) return;
      songs=data.songs;
      images=data.images;
      catalog=data.catalog || {};
      renderSongs();
      const info=data.songInfo;
      const status=[!data.configured?'Configure a pasta de músicas no Painel de Controle.':
        data.errors.songs?'Pasta de músicas indisponível. Confira o acesso da conta ao grupo e ao local, e o caminho no servidor.':
        !songs.length?'Nenhuma música compatível encontrada.':songs.length+' música(s).'];
      if (info?.path) status.push('Pasta: '+info.path+'.');
      if (info?.excludedExtensions.length) {
        status.push('A classificação do local oculta '+info.excludedExtensions.map(ext=>'.'+ext).join(', ')+'.');
      }
      if (!songs.length && info?.subfolders) {
        status.push('A biblioteca lê a pasta selecionada. Se as músicas estiverem em uma subpasta, selecione-a em Pastas do Karaokê.');
      }
      const incompatible=info?.incompatibleMidi ?? info?.incompatibleMk1;
      if (incompatible) status.push(incompatible+' arquivo(s) MK1 ou ST3 sem MIDI compatível.');
      if (data.errors.images) status.push('Pasta de imagens indisponível.');
      libraryStatus.textContent=status.join(' ');
      slide=-2;
      renderPosition();
    } catch (error) {
      if (!closed && id===libraryRequest) libraryStatus.textContent=error.message;
    }
  }
  function renderPosition() {
    const elapsed=Math.min(clock(),song?.duration || 0);
    if (videoMode()) return;
    slider.value=elapsed;
    slider.setAttribute('aria-valuetext',format(elapsed));
    time.textContent=format(elapsed)+' / '+format(song?.duration || 0);
    const index=karaokeIndexAt(lines,elapsed);
    if (index!==shownLine) {
      const spans=(lines[index]?.words || []).map(word=>{
        const span=document.createElement('span');
        span.textContent=word.content;
        return span;
      });
      lyric.replaceChildren(...spans);
      if (!spans.length) lyric.textContent=song ? (lines.length?'Prepare-se…':'Música instrumental') : 'Selecione uma música';
      next.textContent=lines[index+1]?.words.map(word=>word.content).join('') || '';
      shownLine=index;
    }
    if (index>=0) {
      for (const [i,span] of Array.from(lyric.children).entries()) {
        span.classList.toggle('sung', lines[index].words[i].time<=elapsed);
      }
    }
    const image=song && images.length ? Math.floor(elapsed/10)%images.length : -1;
    if (image!==slide) {
      photo.hidden=image<0;
      if (image>=0) photo.src=endpoint('images',images[image]);
      else photo.removeAttribute('src');
      slide=image;
    }
  }
  function pause() {
    playbackRequest++;
    position=Math.min(clock(),song?.duration || 0);
    playing=false;
    clearInterval(timer);
    cancelAnimationFrame(animation);
    for (const voice of voices) {
      try { voice.stop(); } catch { /* A nota já terminou. */ }
      voice.disconnect();
    }
    voices.clear();
    play.textContent='▶ Tocar';
  }
  function sound(note, elapsed) {
    if (note.end<=elapsed || !note.volume || voices.size>=96) return;
    const at=Math.max(audio.currentTime+.005,origin+note.time);
    const drum=note.channel===9;
    const [harmonics,attack,decay,sustain,release]=instruments[note.program>>3];
    const isKick=note.pitch===35 || note.pitch===36;
    const isTom=[41,43,45,47,48,50,60,61,62,63,64].includes(note.pitch);
    const isHat=[42,44,46].includes(note.pitch);
    const isCymbal=[49,51,52,53,55,57,59].includes(note.pitch);
    const noisy=drum && !isKick && !isTom;
    const voice=noisy?audio.createBufferSource():audio.createOscillator();
    const envelope=audio.createGain(), pan=audio.createStereoPanner();
    const peak=.11*(note.velocity/127)**1.45*note.volume;
    pan.pan.value=note.pan;
    let stopAt;
    let filter=null;
    if (drum) {
      const length=isKick?.19:isTom?.18:note.pitch===46?.25:isHat?.055:isCymbal?.36:.13;
      envelope.gain.setValueAtTime(Math.max(.0001,peak),at);
      envelope.gain.exponentialRampToValueAtTime(.0001,at+length);
      if (noisy) {
        voice.buffer=noise;
        filter=audio.createBiquadFilter();
        filter.type=isHat || isCymbal?'highpass':'bandpass';
        filter.frequency.value=isHat || isCymbal?5400:1750;
        filter.Q.value=.7;
        voice.connect(filter).connect(envelope);
      } else {
        const frequency=isKick?60:80+note.pitch*2;
        voice.type=isKick?'sine':'triangle';
        voice.frequency.setValueAtTime(frequency*2.1,at);
        voice.frequency.exponentialRampToValueAtTime(frequency,at+.055);
      }
      stopAt=at+length;
    } else {
      if (!timbres.has(note.program)) {
        const partials=Float32Array.from([0,...harmonics.map((n,i)=>i ? n*(.8+(note.program%8)*.07):n)]);
        timbres.set(note.program,audio.createPeriodicWave(new Float32Array(partials.length),partials));
      }
      voice.setPeriodicWave(timbres.get(note.program));
      voice.frequency.setValueAtTime(440*2**((note.pitch-69)/12),at);
      const end=Math.max(at+.025,origin+note.end);
      const rise=Math.min(attack,(end-at)*.5);
      envelope.gain.setValueAtTime(.0001,at);
      envelope.gain.linearRampToValueAtTime(peak,at+rise);
      envelope.gain.setTargetAtTime(peak*sustain,at+rise,decay);
      envelope.gain.setTargetAtTime(.0001,end,release/4);
      stopAt=end+release;
    }
    if (!filter) voice.connect(envelope);
    envelope.connect(pan).connect(gain);
    voices.add(voice);
    voice.onended=()=>{ voices.delete(voice); voice.disconnect(); filter?.disconnect(); envelope.disconnect(); pan.disconnect(); };
    voice.start(at);
    voice.stop(stopAt);
  }
  function schedule() {
    const elapsed=clock();
    while (noteIndex<song.notes.length && song.notes[noteIndex].time<elapsed+.18) {
      sound(song.notes[noteIndex++],elapsed);
    }
  }
  function frame() {
    renderPosition();
    if (clock()>=song.duration) pause();
    else animation=requestAnimationFrame(frame);
  }
  async function start() {
    if (!song || closed || playing || !song.notes.length) return;
    const id=++playbackRequest;
    if (!audio) {
      audio=new AudioContext();
      gain=audio.createGain();
      const limiter=audio.createDynamicsCompressor();
      limiter.threshold.value=-15;
      gain.connect(limiter).connect(audio.destination);
      noise=audio.createBuffer(1,Math.ceil(audio.sampleRate*.42),audio.sampleRate);
      const samples=noise.getChannelData(0);
      for (let i=0;i<samples.length;i++) samples[i]=Math.random()*2-1;
    }
    await audio.resume();
    if (!song || closed || id!==playbackRequest) return;
    gain.gain.value=Number(volume.value);
    if (position>=song.duration) position=0;
    origin=audio.currentTime-position+.025;
    noteIndex=karaokeIndexAt(song.notes,position)+1;
    for (let i=0;i<noteIndex;i++) {
      if (song.notes[i].end>position) sound(song.notes[i],position);
    }
    playing=true;
    play.textContent='⏸ Pausar';
    schedule();
    timer=setInterval(schedule,60);
    frame();
  }
  function startPlayback() {
    start().catch(error=>{ if (!closed) notesStatus.textContent=error.message; });
  }
  async function loadSong(name) {
    trackRequest?.abort();
    const request=new AbortController();
    trackRequest=request;
    pause();
    video.pause();
    video.hidden=true;
    player.classList.remove('karaoke-video');
    video.removeAttribute('src');
    video.load();
    position=0; song=null; lines=[]; shownLine=-2; loaded=name;
    slider.disabled=play.disabled=stop.disabled=true;
    title.textContent=trackLabel(name);
    if (/\.mp4$/i.test(name)) {
      video.hidden=false;
      player.classList.add('karaoke-video');
      photo.hidden=true;
      slide=-2;
      slider.value=0;
      time.textContent='0:00 / 0:00';
      notesStatus.textContent='Carregando vídeo…';
      video.volume=Number(volume.value);
      video.src=endpoint('songs',name);
      return;
    }
    notesStatus.textContent='Carregando MIDI…';
    renderPosition();
    try {
      const response=await fetch(endpoint('songs',name),{signal:request.signal});
      if (!response.ok) {
        const data=await response.json().catch(()=>({}));
        throw new Error(data.error || 'Não foi possível carregar a música.');
      }
      const buffer=await response.arrayBuffer();
      if (closed || request.signal.aborted) return;
      song=readKaraokeMidi(buffer,/\.(?:kar|mk1|st3)$/i.test(name));
      lines=karaokeLyricLines(song.lyrics);
      loaded=name;
      shownLine=-2;
      slider.max=song.duration;
      slider.disabled=stop.disabled=false;
      play.disabled=!song.notes.length;
      notesStatus.textContent=!song.notes.length?'O arquivo não contém notas reproduzíveis.':lines.length?'':'Sem letra sincronizada.';
      renderPosition();
    } catch (error) {
      if (!closed && !request.signal.aborted) notesStatus.textContent=error.message;
    }
  }

  photo.onerror=()=>{ photo.hidden=true; };
  search.oninput=renderSongs;
  tracks.onchange=()=>{ if (tracks.value) loadSong(tracks.value); };
  find('[data-reload]').onclick=library;
  find('[data-import]').onclick=()=>openKaraokeImport(async name=>{
    if (closed) return;
    search.value='';
    await library();
    if (!closed && songs.includes(name)) {
      tracks.value=name;
      loadSong(name);
    }
  });
  function updateVideoPosition() {
    if (!videoMode() || !Number.isFinite(video.duration)) return;
    slider.max=video.duration;
    slider.value=video.currentTime;
    slider.setAttribute('aria-valuetext',format(video.currentTime));
    time.textContent=format(video.currentTime)+' / '+format(video.duration);
  }
  video.onloadedmetadata=()=>{
    if (!videoMode()) return;
    notesStatus.textContent='';
    play.disabled=stop.disabled=false;
    slider.disabled=!Number.isFinite(video.duration);
    updateVideoPosition();
  };
  video.ontimeupdate=video.ondurationchange=updateVideoPosition;
  video.onpause=video.onended=()=>{ if (videoMode()) play.textContent='▶ Tocar'; };
  video.onplay=()=>{ if (videoMode()) play.textContent='⏸ Pausar'; };
  video.onerror=()=>{
    if (!videoMode()) return;
    notesStatus.textContent='Não foi possível abrir o MP4. Confira o acesso ao arquivo e a compatibilidade do vídeo com o navegador.';
    slider.disabled=play.disabled=stop.disabled=true;
  };
  const updateFullscreen=()=>{
    const active=document.fullscreenElement===player;
    fullscreen.setAttribute('aria-pressed',String(active));
    fullscreen.textContent=active?'⛶ Sair da tela cheia':'⛶ Tela cheia';
  };
  player.addEventListener('fullscreenchange',updateFullscreen);
  fullscreen.onclick=async ()=>{
    try {
      if (document.fullscreenElement===player) await document.exitFullscreen();
      else if (player.requestFullscreen) await player.requestFullscreen();
      else throw new Error('Tela cheia do palco indisponível neste navegador.');
    } catch (error) { notesStatus.textContent=error.message; }
  };
  play.onclick=()=>{
    if (videoMode()) {
      if (video.paused) video.play().catch(error=>{ if (videoMode() && error.name!=='AbortError') notesStatus.textContent=error.message; });
      else video.pause();
    } else if (playing) { pause(); renderPosition(); }
    else startPlayback();
  };
  stop.onclick=()=>{
    if (videoMode()) { video.pause(); video.currentTime=0; updateVideoPosition(); }
    else { pause(); position=0; renderPosition(); }
  };
  slider.onchange=()=>{
    const value=Number(slider.value), resume=playing;
    if (videoMode()) { video.currentTime=value; return; }
    pause(); position=value; renderPosition();
    if (resume && position<song.duration) startPlayback();
  };
  volume.oninput=()=>{
    const level=Number(volume.value);
    if (gain) gain.gain.value=level;
    video.volume=level;
  };
  const windowState=registerFileWindow(key,{name:'Karaokê'},panel);
  windowState.onClose=()=>{
    closed=true;
    trackRequest?.abort();
    if (document.fullscreenElement===player) document.exitFullscreen().catch(()=>{});
    video.pause();
    video.hidden=true;
    video.removeAttribute('src');
    video.load();
    pause();
    if (audio) audio.close().catch(()=>{});
  };
  library();
}

document.querySelector('[data-open-karaoke]').onclick=()=>{
  try { openKaraoke(); } catch (error) { toast(error.message,true); }
};
document.querySelector('#btnKaraokeSettings').onclick=()=>{
  openKaraokeSettings().catch(error=>toast(error.message,true));
};
