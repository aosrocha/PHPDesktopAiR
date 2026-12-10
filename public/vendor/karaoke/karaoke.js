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
        <button type="button" class="btn" data-reload>↻ Atualizar biblioteca</button>
        <div class="small muted" data-library-status role="status"></div>
      </aside>
      <section class="karaoke-player">
        <div class="karaoke-stage">
          <img alt="" hidden>
          <div class="karaoke-lyrics"><div data-line><span>Selecione uma música</span></div><div data-next></div></div>
        </div>
        <div class="karaoke-controls">
          <strong data-title>Reprodução</strong><span class="small muted" data-track-status role="status"></span>
          <input type="range" min="0" max="0" step=".05" value="0" aria-label="Posição da música" data-position disabled>
          <div class="karaoke-transport">
            <button type="button" class="btn primary" data-play disabled>▶ Tocar</button>
            <button type="button" class="btn" data-stop disabled>■ Parar</button>
            <span data-time>0:00 / 0:00</span>
            <label>Volume <input type="range" min="0" max="1" step=".01" value=".65" aria-label="Volume" data-volume></label>
          </div>
        </div>
      </section>
    </main>`;
  const find=selector=>panel.querySelector(selector);
  const tracks=find('[data-songs]'), search=find('[type=search]'), play=find('[data-play]'), stop=find('[data-stop]');
  const slider=find('[data-position]'), title=find('[data-title]'), time=find('[data-time]'), volume=find('[data-volume]');
  const lyric=find('[data-line]'), next=find('[data-next]'), photo=find('img');
  const notesStatus=find('[data-track-status]'), libraryStatus=find('[data-library-status]');
  const endpoint=(kind,name)=>API+'?'+new URLSearchParams({action:'karaokeMedia',kind,name});
  let songs=[], images=[], song=null, lines=[], loaded='', position=0, origin=0, playing=false;
  let audio=null, gain=null, limiter=null, timer=0, animation=0, noteIndex=0, shownLine=-2, slide=-2;
  let trackRequest=null, closed=false, libraryRequest=0, playbackRequest=0;
  const voices=new Set();
  const clock=()=>playing ? Math.max(0,audio.currentTime-origin) : position;
  const format=seconds=>{
    const whole=Math.floor(seconds);
    return Math.floor(whole/60)+':'+String(whole%60).padStart(2,'0');
  };
  function renderSongs() {
    const normalized=value=>value.toLocaleLowerCase('pt-BR').normalize('NFD').replace(/\p{Diacritic}/gu,'');
    const query=normalized(search.value);
    const options=document.createDocumentFragment();
    for (const name of songs) {
      if (normalized(name).includes(query)) options.append(new Option(name,name));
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
      if (info?.incompatibleMk1) status.push(info.incompatibleMk1+' arquivo(s) MK1 sem MIDI padrão compatível.');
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
    if (note.end<=elapsed || voices.size>=96) return;
    const at=Math.max(audio.currentTime+.005,origin+note.time);
    const end=Math.max(at+.025,origin+note.end);
    const voice=audio.createOscillator(), envelope=audio.createGain();
    const drum=note.channel===9;
    voice.type=drum?'triangle':['triangle','sine','triangle','sawtooth'][Math.floor(note.program/8)%4];
    voice.frequency.setValueAtTime(drum?60+note.pitch*3:440*2**((note.pitch-69)/12),at);
    if (drum) voice.frequency.exponentialRampToValueAtTime(40,at+.025);
    const off=drum ? Math.min(end,at+.13) : end;
    envelope.gain.setValueAtTime(.0001,at);
    envelope.gain.exponentialRampToValueAtTime(.008+.032*note.velocity/127,at+.014);
    envelope.gain.setTargetAtTime(.0001,off,.018);
    voice.connect(envelope).connect(gain);
    voices.add(voice);
    voice.onended=()=>{ voices.delete(voice); voice.disconnect(); envelope.disconnect(); };
    voice.start(at);
    voice.stop(off+.065);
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
      limiter=audio.createDynamicsCompressor();
      gain.connect(limiter).connect(audio.destination);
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
    position=0; song=null; lines=[]; shownLine=-2; loaded=name;
    slider.disabled=play.disabled=stop.disabled=true;
    title.textContent=name;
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
      song=readKaraokeMidi(buffer,/\.(?:kar|mk1)$/i.test(name));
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
  play.onclick=()=>{ if (playing) { pause(); renderPosition(); } else startPlayback(); };
  stop.onclick=()=>{ pause(); position=0; renderPosition(); };
  slider.onchange=()=>{
    const value=Number(slider.value), resume=playing;
    pause(); position=value; renderPosition();
    if (resume && position<song.duration) startPlayback();
  };
  volume.oninput=()=>{ if (gain) gain.gain.value=Number(volume.value); };
  const windowState=registerFileWindow(key,{name:'Karaokê'},panel);
  windowState.onClose=()=>{
    closed=true;
    trackRequest?.abort();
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
