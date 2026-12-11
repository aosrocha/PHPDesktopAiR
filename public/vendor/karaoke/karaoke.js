'use strict';

async function renderKaraokeSettings(host,section) {
  host.textContent='Carregando opções…';
  let settings;
  try { ({settings}=await api('karaokeSettings')); }
  catch (error) { host.textContent=error.message; return; }
  if (!host.isConnected) return;
  host.className='admin-card admin-group-editor';
  host.innerHTML=`<form class="karaoke-admin-form">
    <div data-section="folders"><p>Escolha um local ou uma subpasta. Para aparecer na lista, o local e o aplicativo Karaokê precisam estar permitidos no mesmo grupo em Painel de Controle → Grupos.</p>
    <div class="karaoke-folders">
      <fieldset data-karaoke-folder="songs"><legend>Pasta de músicas</legend></fieldset>
      <fieldset data-karaoke-folder="images"><legend>Imagens de fundo (opcional)</legend></fieldset>
    </div>
    </div><fieldset data-section="player" class="karaoke-preferences"><legend>Reprodução</legend>
      <label>Espera após a fila (minutos) <input data-karaoke-wait type="number" min="0" max="120" step="1" required></label>
      <label>Recolher controles em tela cheia (segundos) <input data-karaoke-controls-delay type="number" min="0" max="120" step="1" required></label>
      <small>Use 0 para manter os controles visíveis.</small>
      <label>Dificuldade inicial <select data-karaoke-difficulty></select></label>
      <label><input type="checkbox" data-karaoke-scoring> Mostrar pontuação aleatória</label>
    </fieldset>
    <fieldset data-section="folders" class="karaoke-preferences"><legend>Biblioteca local</legend>
      <label>Site de download <input data-karaoke-download-site type="text" maxlength="2048" placeholder="https://exemplo.com/?url={%video%}"></label>
      <small>Use {%video%} onde deve entrar o link do YouTube. Deixe vazio para ocultar o atalho.</small>
    </fieldset>
    <div class="admin-group-actions"><button type="submit" class="btn primary">Salvar</button></div>
    </form>`;
  const form=host.querySelector('form'), submit=form.querySelector('[type=submit]');
  for (const block of form.querySelectorAll('[data-section]')) {
    if (block.dataset.section===section) continue;
    block.hidden=true;
    for (const input of block.querySelectorAll('input,select,button')) input.disabled=true;
  }
  form.onsubmit=async event=>{
    event.preventDefault();
    if (submit.disabled || !form.reportValidity()) return;
    submit.disabled=true;
    const data=section==='folders'
      ? {songs:settings.songs,images:settings.images,downloadSite:downloadSite.value.trim()}
      : {waitMinutes:Number(wait.value),controlsHideSeconds:Number(controlsDelay.value),
        difficulty:Number(difficulty.value),scoreEnabled:scoring.checked};
    try {
      await api('karaokeSettings',{method:'POST',data});
      toast('Opções do Karaokê salvas.');
    } catch (error) {
      toast(error.message,true);
    } finally { submit.disabled=false; }
  };
  const wait=form.querySelector('[data-karaoke-wait]');
  const controlsDelay=form.querySelector('[data-karaoke-controls-delay]');
  const difficulty=form.querySelector('[data-karaoke-difficulty]');
  const scoring=form.querySelector('[data-karaoke-scoring]');
  const downloadSite=form.querySelector('[data-karaoke-download-site]');
  downloadSite.value=settings.downloadSite || '';
  wait.value=settings.waitMinutes ?? 5;
  controlsDelay.value=settings.controlsHideSeconds ?? 5;
  difficulty.replaceChildren(...karaokeDifficultyLabels.map((label,i)=>new Option(label,i+1)));
  difficulty.value=settings.difficulty ?? 3;
  scoring.checked=settings.scoreEnabled ?? false;
  for (const group of section==='folders' ? form.querySelectorAll('[data-karaoke-folder]') : []) {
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

async function renderKaraokeMusicAdmin(host) {
  host.innerHTML=`
    <section class="admin-card">
      <header class="admin-card-head"><div><h2>Biblioteca do Karaokê</h2><p data-music-count role="status"></p></div>
        <div class="karaoke-folder-actions">
          <button type="button" class="btn primary" data-admin-import>＋ Importar arquivo</button>
          <button type="button" class="btn" data-admin-youtube>＋ YouTube</button>
          <button type="button" class="btn" data-export-csv disabled>Exportar CSV</button>
          <button type="button" class="btn" data-export-pdf disabled>Exportar PDF</button>
        </div>
      </header>
      <div class="admin-filters"><label>Buscar faixa <input type="search" data-music-search></label></div>
      <div class="admin-table-wrap"><table class="admin-table"><thead><tr>
        <th scope="col">Código</th><th scope="col">Faixa</th><th scope="col">Origem</th><th scope="col">Ações</th>
      </tr></thead><tbody></tbody></table></div>
    </section>
    <div data-admin-editor></div>`;
  const tbody=host.querySelector('tbody'), filter=host.querySelector('[data-music-search]');
  const status=host.querySelector('[data-music-count]');
  const csv=host.querySelector('[data-export-csv]'), pdf=host.querySelector('[data-export-pdf]');
  csv.onclick=()=>downloadKaraokeCatalog(entries,'csv');
  pdf.onclick=()=>downloadKaraokeCatalog(entries,'pdf');
  let entries=[], revision=0, downloadSite='';
  async function refresh() {
    const request=++revision;
    status.textContent='Carregando músicas…';
    csv.disabled=pdf.disabled=true;
    try {
      const data=await fetchJson('?action=karaokeLibrary');
      if (!host.isConnected || request!==revision) return;
      if (!data.configured || data.errors.songs) {
        status.textContent=data.configured?'A pasta de músicas está indisponível para esta conta.':'Configure a pasta de músicas primeiro.';
        entries=[];
        tbody.replaceChildren();
        return;
      }
      downloadSite=data.downloadSite || '';
      const local=data.songs.map(name=>({name,youtube:false,metadata:(data.catalog || {})[name]}));
      const links=(data.youtube || []).map(row=>({name:row.filename,youtube:true,videoId:row.videoId,metadata:row}));
      entries=local.concat(links).map(entry=>({
        ...entry,...karaokeCatalogMetadata(entry.name,entry.metadata),code:/^([0-9]{6})-/.exec(entry.name)?.[1],
        label:entry.metadata?entry.metadata.artist+' — '+entry.metadata.title:entry.name,
      })).filter(entry=>entry.code).sort((a,b)=>a.code.localeCompare(b.code));
      csv.disabled=pdf.disabled=!entries.length;
      paint();
    } catch (error) {
      if (host.isConnected && request===revision) status.textContent=error.message;
    }
  }
  function confirmRemoval(entry) {
    openModal('Excluir faixa '+entry.code,`<p>${esc(entry.label)}</p><p>${entry.youtube
      ?' O vínculo com o YouTube será removido da biblioteca.'
      :' O arquivo local será excluído da pasta do Karaokê.'}</p>`,()=>{
      openModal('Confirmar exclusão',`<label>Digite o código <strong>${entry.code}</strong> para excluir
        <input type="text" inputmode="numeric" maxlength="6" autocomplete="off" data-delete-track-code required>
        </label><p data-delete-track-status role="status"></p>`,async ()=>{
        const input=document.querySelector('[data-delete-track-code]');
        const feedback=document.querySelector('[data-delete-track-status]'), submit=document.querySelector('#modalOk');
        if (input.value!==entry.code) { feedback.textContent='O código informado não confere.'; input.focus(); return true; }
        if (submit.disabled) return true;
        submit.disabled=true;
        try {
          await api('karaokeTrackDelete',{method:'POST',data:{name:entry.name,youtube:entry.youtube,code:input.value,confirmed:true}});
          toast('Faixa excluída.');
          await refresh();
        } finally { submit.disabled=false; }
      },'Excluir faixa');
      return true;
    },'Continuar');
  }
  function paint() {
    const query=filter.value.trim().toLocaleLowerCase('pt-BR');
    const rows=entries.filter(item=>(item.code+' '+item.label+' '+item.name).toLocaleLowerCase('pt-BR').includes(query));
    status.textContent=rows.length+' faixa(s)';
    const content=document.createDocumentFragment();
    for (const entry of rows) {
      const tr=document.createElement('tr');
      for (const [column,text] of [['Código',entry.code],['Faixa',entry.label],['Origem',entry.youtube?'YouTube':'Local']]) {
        const cell=document.createElement('td');
        cell.dataset.column=column;
        if (column==='Origem') {
          const origin=document.createElement('span');
          origin.className='karaoke-source-actions';
          origin.append(karaokeSourceIcon(entry),document.createTextNode(text));
          cell.append(origin);
        } else cell.textContent=text;
        tr.append(cell);
      }
      const action=document.createElement('td'), controls=document.createElement('div'), button=document.createElement('button');
      controls.className='karaoke-source-actions';
      const url=entry.youtube ? karaokeDownloadLink(downloadSite,entry.videoId) :
        API+'?'+new URLSearchParams({action:'karaokeMedia',kind:'songs',name:entry.name});
      if (url) {
        const link=document.createElement('a');
        link.className='btn';
        link.href=url;
        link.textContent=entry.youtube?'↗ Baixar':'↓ Baixar';
        link.setAttribute('aria-label','Baixar faixa '+entry.code);
        if (entry.youtube) {
          link.target='_blank';
          link.rel='noopener noreferrer';
        } else link.download=entry.name;
        controls.append(link);
      }
      const replace=document.createElement('button');
      replace.type='button';
      replace.className='btn';
      replace.textContent='⇧ Substituir';
      replace.setAttribute('aria-label','Substituir faixa '+entry.code);
      replace.onclick=()=>openKaraokeReplacement(entry.name,refresh,!entry.youtube);
      controls.append(replace);
      button.type='button';
      button.className='btn danger';
      button.textContent='Excluir';
      button.setAttribute('aria-label','Excluir faixa '+entry.code);
      button.onclick=()=>confirmRemoval(entry);
      controls.append(button);
      action.append(controls);
      tr.append(action);
      content.append(tr);
    }
    tbody.replaceChildren(content);
  }
  host.querySelector('[data-admin-import]').onclick=()=>openKaraokeImport(refresh);
  host.querySelector('[data-admin-youtube]').onclick=()=>openKaraokeYoutubeImport(refresh);
  filter.oninput=paint;
  await refresh();
}

function karaokeCapitalizeWords(value) {
  return value.replace(/(\p{L})([\p{L}\p{M}]*)/gu,(_,first,rest)=>
    first.toLocaleUpperCase('pt-BR')+rest.toLocaleLowerCase('pt-BR'));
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
  for (const field of [form.elements.artist,form.elements.title]) {
    field.onchange=()=>{ field.value=karaokeCapitalizeWords(field.value); update(); };
  }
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

const karaokeDifficultyLabels=['Muito fácil','Fácil','Normal','Difícil','Muito difícil'];

function karaokeFileCode(name) {
  const match=/^(\d{6})-[^/\\]+-[^/\\]+\.(?:kar|mid|midi|mk1|st3|mp4)$/i.exec(name);
  return match && match[1]!=='000000' ? match[1] : null;
}

function karaokeScore(level, random = Math.random) {
  const powers=[.25,.5,1,2,4];
  return Math.min(99,Math.floor(100*random()**(powers[level-1] ?? 1)));
}

function karaokeScoreStyle(score) {
  if (score>90) return ['celebration','✦','Show de estrelas'];
  if (score>=75) return ['joy','♫','A plateia está animada'];
  if (score>=50) return ['stage','♪','O palco é seu'];
  if (score>=25) return ['cloud','☁','O próximo refrão vem aí'];
  return ['rain','☂','Uma noite de chuva no palco'];
}

function karaokeDownloadLink(template,videoId) {
  if (!template?.includes('{%video%}') || !/^[A-Za-z0-9_-]{11}$/.test(videoId)) return null;
  try {
    const url=new URL(template.replaceAll('{%video%}',encodeURIComponent('https://www.youtube.com/watch?v='+videoId)));
    return ['http:','https:'].includes(url.protocol) && !url.username && !url.password ? url.href : null;
  } catch { return null; }
}

function openKaraokeReplacement(source,onReplaced,local = false) {
  openModal(local?'Substituir arquivo local':'Substituir link por arquivo local',`
    <form data-karaoke-replacement>
      <p>O código e os dados da música serão preservados.</p>
      <label>Arquivo local <input type="file" name="file" accept=".kar,.mid,.midi,.mk1,.st3,.mp4" required></label>
      ${local?'<label><input type="checkbox" name="confirmed" value="yes" required> Confirmo a substituição do arquivo atual.</label>':''}
    </form>`,async ()=>{
    if (!form.reportValidity() || submit.disabled) return true;
    submit.disabled=true;
    try {
      const data=new FormData(form);
      data.append('source',source);
      const {name}=await api(local?'karaokeLocalReplace':'karaokeYoutubeReplace',{method:'POST',formData:data});
      toast('Faixa substituída pelo arquivo local.');
      onReplaced(name);
    } finally { submit.disabled=false; }
  },'Substituir');
  const form=document.querySelector('[data-karaoke-replacement]'), submit=document.querySelector('#modalOk');
}

function karaokeSourceIcon(entry) {
  const icon=document.createElement('span');
  const youtube=Boolean(entry.videoId);
  icon.className='karaoke-source '+(youtube?'karaoke-source-youtube':'karaoke-source-local');
  icon.title=youtube?'YouTube':'Biblioteca local';
  icon.setAttribute('role','img');
  icon.setAttribute('aria-label',icon.title);
  return icon;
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
      <section class="karaoke-player" tabindex="-1">
        <div class="karaoke-stage">
          <ol class="karaoke-queue-peek" data-queue-peek aria-label="Próximos códigos"></ol>
          <img alt="" hidden>
          <video playsinline preload="metadata" hidden></video>
          <div class="karaoke-youtube" hidden></div>
          <div class="karaoke-lyrics"><div data-line><span>Selecione uma música</span></div><div data-next></div></div>
          <div class="karaoke-idle" data-idle hidden></div>
          <div class="karaoke-score" data-score role="status" aria-live="polite" hidden>
            <span data-score-symbol aria-hidden="true"></span><strong data-score-value></strong><span data-score-caption></span>
          </div>
        </div>
        <div class="karaoke-controls">
          <div class="karaoke-toolbar">
            <button type="button" class="btn" data-music aria-keyshortcuts="M">Músicas</button>
            <button type="button" class="btn" data-queue aria-keyshortcuts="F">Fila</button>
            <form data-queue-form>
              <label>Código <input data-queue-code type="text" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="off" placeholder="000001" required></label>
              <button type="submit" class="btn primary">Adicionar</button>
            </form>
            <span class="small" data-level aria-live="polite"></span>
          </div>
          <span class="small muted" data-code-preview role="status"></span>
          <span class="small muted" data-queue-status role="status"></span>
          <strong data-title>Reprodução</strong><a data-youtube-link target="_blank" rel="noopener" hidden>Abrir no YouTube</a><span class="small muted" data-track-status role="status"></span>
          <input type="range" min="0" max="0" step=".05" value="0" aria-label="Posição da música" data-position disabled>
          <div class="karaoke-transport">
            <button type="button" class="btn primary" data-play disabled>▶ Tocar</button>
            <button type="button" class="btn" data-stop disabled>■ Parar</button>
            <button type="button" class="btn" data-skip disabled>Próxima</button>
            <label>Velocidade <select data-speed>
              <option value=".75">0,75×</option><option value=".9">0,90×</option><option value="1" selected>1×</option>
              <option value="1.1">1,10×</option><option value="1.25">1,25×</option><option value="1.5">1,50×</option>
            </select></label>
            <label>Tom <select data-pitch aria-label="Tom em semitons"></select></label>
            <span data-time>0:00 / 0:00</span>
            <button type="button" class="btn" data-stage-fullscreen aria-keyshortcuts="T" aria-pressed="false">⛶ Tela cheia</button>
            <label>Volume <input type="range" min="0" max="1" step=".01" value=".65" aria-label="Volume" data-volume></label>
          </div>
        </div>
        <button type="button" class="karaoke-controls-line" aria-label="Mostrar controles" hidden></button>
        <dialog class="karaoke-dialog" aria-labelledby="karaoke-list-title">
          <header><h2 id="karaoke-list-title"></h2><button type="button" class="btn" data-dialog-close>Fechar</button></header>
          <p class="small muted" data-library-status role="status"></p>
          <button type="button" class="btn" data-reload>Atualizar biblioteca</button>
          <p class="small muted" data-dialog-code></p>
          <ol data-dialog-list></ol>
        </dialog>
      </section>
    </main>`;
  const find=selector=>panel.querySelector(selector);
  const play=find('[data-play]'), stop=find('[data-stop]');
  const slider=find('[data-position]'), title=find('[data-title]'), time=find('[data-time]'), volume=find('[data-volume]');
  const lyric=find('[data-line]'), next=find('[data-next]'), photo=find('img');
  const player=find('.karaoke-player'), video=find('video'), fullscreen=find('[data-stage-fullscreen]');
  const controls=find('.karaoke-controls'), controlsLine=find('.karaoke-controls-line');
  const videoMode=()=>!video.hidden;
  const youtubeHost=find('.karaoke-youtube'), youtubeLink=find('[data-youtube-link]');
  const youtubeMode=()=>!youtubeHost.hidden;
  let youtubePlayer=null, youtubeTimer=0, youtubeInit=0, youtubePlaying=false;
  let scoreRoll=0, scoreSound=null;
  const notesStatus=find('[data-track-status]'), libraryStatus=find('[data-library-status]');
  const codeField=find('[data-queue-code]'), queuePeek=find('[data-queue-peek]'), queueStatus=find('[data-queue-status]');
  const dialog=find('dialog'), dialogItems=find('[data-dialog-list]'), dialogTitle=find('#karaoke-list-title');
  const idlePanel=find('[data-idle]'), scorePanel=find('[data-score]'), skip=find('[data-skip]'), speed=find('[data-speed]'), pitch=find('[data-pitch]');
  pitch.replaceChildren(...Array.from({length:13},(_,i)=>{
    const shift=i-6;
    return new Option(shift===0?'Original':(shift>0?'+':'')+shift+' st',shift);
  }));
  pitch.value='0';
  let controlsHideSeconds=5, controlsTimer=0;
  let waitMinutes=5, scoring=false, difficulty=3, difficultyChanged=false, dialogView='';
  const announceLevel=()=>{ find('[data-level]').textContent='Dificuldade · '+karaokeDifficultyLabels[difficulty-1]; };
  announceLevel();
  const endpoint=(kind,name)=>API+'?'+new URLSearchParams({action:'karaokeMedia',kind,name});
  let songs=[], images=[], catalog={}, song=null, lines=[], position=0, origin=0, playing=false;
  let audio=null, gain=null, noise=null, timer=0, animation=0, noteIndex=0, shownLine=-2, slide=-2;
  let trackRequest=null, closed=false, libraryRequest=0, playbackRequest=0;
  const queue=[];
  let activeEntry=null, autoVideo=false, scoreTimer=0, waitTimer=0, waitUntil=0;
  let rate=1, transpose=0;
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
  const clock=()=>playing ? Math.max(0,(audio.currentTime-origin)*rate) : position;
  const format=seconds=>{
    const whole=Math.floor(seconds);
    return Math.floor(whole/60)+':'+String(whole%60).padStart(2,'0');
  };
  const trackLabel=name=>Object.hasOwn(catalog,name)?catalog[name].artist+' — '+catalog[name].title:name;
  function paintDialog() {
    if (!dialog.open) return;
    const isQueue=dialogView==='queue';
    dialogTitle.textContent=isQueue?'Fila de reprodução':'Músicas por ID';
    libraryStatus.hidden=isQueue;
    find('[data-reload]').hidden=isQueue;
    const entries=isQueue ? queue : songs;
    const content=document.createDocumentFragment();
    for (const entry of entries) {
      const item=document.createElement('li'), code=document.createElement('strong'), label=document.createElement('span');
      code.textContent=entry.code;
      label.textContent=trackLabel(entry.name);
      item.append(code,karaokeSourceIcon(entry),label);
      if (isQueue && entry===activeEntry) {
        item.setAttribute('aria-current','true');
        const current=document.createElement('small');
        current.textContent='Em reprodução';
        item.append(current);
      } else {
        const action=document.createElement('button');
        action.type='button';
        action.className='btn';
        action.textContent=isQueue?'Remover':'Adicionar';
        action.setAttribute('aria-label',(isQueue?'Remover ':'Adicionar ')+entry.code);
        action.onclick=()=>{
          if (isQueue) {
            const index=queue.indexOf(entry);
            if (index>=0) queue.splice(index,1);
            paintQueue();
          } else if (enqueueCode(entry.code)) dialog.close();
        };
        item.append(action);
      }
      content.append(item);
    }
    if (!entries.length) {
      const empty=document.createElement('li');
      empty.textContent=isQueue?'Fila vazia.':'Nenhuma música com nome no padrão de seis dígitos.';
      content.append(empty);
    }
    dialogItems.replaceChildren(content);
  }
  function openList(view) {
    if (dialog.open && dialogView===view) { dialog.close(); return; }
    dialogView=view;
    showDialogCode();
    if (!dialog.open) dialog.showModal();
    paintDialog();
  }
  find('[data-music]').onclick=()=>openList('songs');
  find('[data-queue]').onclick=()=>openList('queue');
  find('[data-dialog-close]').onclick=()=>dialog.close();
  function paintQueue() {
    queuePeek.replaceChildren(...queue.filter(entry=>entry!==activeEntry).slice(0,4).map(entry=>{
      const item=document.createElement('li');
      item.textContent=entry.code;
      return item;
    }));
    skip.disabled=!activeEntry && !queue.length;
    paintDialog();
  }
  function cancelWaiting() {
    clearInterval(waitTimer);
    waitUntil=0;
    idlePanel.hidden=true;
  }
  function waitForMusic() {
    cancelWaiting();
    waitUntil=Date.now()+waitMinutes*60000;
    const tick=()=>{
      const remaining=Math.max(0,Math.ceil((waitUntil-Date.now())/1000));
      queueStatus.textContent=remaining?'Fila em espera · '+format(remaining):'Fila vazia · digite o próximo código.';
      idlePanel.textContent=remaining ? 'Aguardando próxima música · '+format(remaining) : 'Pronto para a próxima música';
      idlePanel.hidden=false;
      if (!remaining) clearInterval(waitTimer);
    };
    waitTimer=setInterval(tick,1000);
    tick();
  }
  function dismissScore() {
    clearTimeout(scoreTimer);
    clearInterval(scoreRoll);
    scoreSound?.disconnect();
    scoreSound=null;
    scorePanel.hidden=true;
  }
  function suspenseSound() {
    if (!audio || audio.state!=='running') return;
    const bus=audio.createGain(), now=audio.currentTime+.03;
    bus.gain.value=.045*Number(volume.value);
    bus.connect(audio.destination);
    scoreSound=bus;
    [110,130.81,116.54,146.83,123.47,155.56,130.81,164.81,196,261.63].forEach((frequency,index)=>{
      const note=audio.createOscillator(), envelope=audio.createGain();
      const at=now+(index<8 ? index*.18 : 1.52+(index-8)*.08);
      note.type=index<8?'triangle':'sine';
      note.frequency.value=frequency;
      envelope.gain.setValueAtTime(0,at);
      envelope.gain.linearRampToValueAtTime(1,at+.025);
      envelope.gain.exponentialRampToValueAtTime(.001,at+.16);
      note.connect(envelope).connect(bus);
      note.onended=()=>{ note.disconnect(); envelope.disconnect(); };
      note.start(at);
      note.stop(at+.18);
    });
  }
  function showScore() {
    play.disabled=true;
    const score=karaokeScore(difficulty), [style,symbol,caption]=karaokeScoreStyle(score);
    const value=find('[data-score-value]');
    scorePanel.dataset.mood='suspense';
    find('[data-score-symbol]').textContent='…';
    find('[data-score-caption]').textContent='Sorteando a nota…';
    value.setAttribute('aria-hidden','true');
    const roll=()=>{ value.textContent=String(Math.floor(Math.random()*100)).padStart(2,'0'); };
    roll();
    scorePanel.hidden=false;
    scoreRoll=setInterval(roll,90);
    suspenseSound();
    scoreTimer=setTimeout(()=>{
      clearInterval(scoreRoll);
      scorePanel.dataset.mood=style;
      find('[data-score-symbol]').textContent=symbol;
      value.textContent=String(score).padStart(2,'0');
      value.removeAttribute('aria-hidden');
      find('[data-score-caption]').textContent=caption;
      scoreTimer=setTimeout(()=>{
        dismissScore();
        play.disabled=false;
        nextInQueue();
      },3500);
    },1550);
  }
  function nextInQueue() {
    if (closed || activeEntry) return;
    const entry=queue[0];
    if (!entry) { waitForMusic(); return; }
    queueStatus.textContent='Tocando '+entry.code+'.';
    loadSong(entry.name,entry);
  }
  function finishTrack(error = '') {
    const completed=activeEntry;
    if (youtubeMode()) closeYoutube();
    else if (videoMode()) video.pause();
    else pause();
    if (completed) {
      const index=queue.indexOf(completed);
      if (index>=0) queue.splice(index,1);
      activeEntry=null;
    }
    autoVideo=false;
    paintQueue();
    if (error) {
      notesStatus.textContent=error;
      if (completed) nextInQueue();
      return;
    }
    if (scoring) showScore();
    else nextInQueue();
  }
  function enqueueCode(code) {
    if (!/^\d{6}$/.test(code)) {
      queueStatus.textContent='Digite os seis algarismos do código.';
      if (dialog.open) find('[data-dialog-code]').textContent=queueStatus.textContent;
      return false;
    }
    const matches=songs.filter(entry=>entry.code===code);
    if (matches.length!==1) {
      queueStatus.textContent=matches.length?'Mais de uma faixa usa esse código.':'Código não encontrado na biblioteca disponível.';
      if (dialog.open) find('[data-dialog-code]').textContent=queueStatus.textContent;
      return false;
    }
    queue.push({...matches[0]});
    codeField.value='';
    showDialogCode();
    cancelWaiting();
    paintQueue();
    if (!activeEntry && !playing && !youtubePlaying && (!videoMode() || video.paused) && scorePanel.hidden) {
      const first=queue[0];
      if (scoring) resumeAudio().catch(()=>{});
      if (/\.mp4$/i.test(first.name)) {
        nextInQueue();
        autoVideo=false;
        playVideo();
      } else {
        resumeAudio().catch(()=>{});
        nextInQueue();
      }
    } else queueStatus.textContent=code+' adicionado à fila.';
    return true;
  }
  find('[data-queue-form]').onsubmit=event=>{
    event.preventDefault();
    enqueueCode(codeField.value);
  };
  const showDialogCode=()=>{
    const code=codeField.value;
    let message='';
    if (/^\d{6}$/.test(code)) {
      const candidates=songs.filter(entry=>entry.code===code);
      if (candidates.length===1) {
        const {name}=candidates[0], {artist,title}=karaokeCatalogMetadata(name,catalog[name]);
        message=code+' · '+[artist,title].filter(Boolean).join(' — ')+' · Enter para adicionar';
      } else {
        message=candidates.length?'Mais de uma faixa usa esse código.':'Código não encontrado na biblioteca disponível.';
      }
    }
    find('[data-code-preview]').textContent=message;
    find('[data-dialog-code]').textContent=message || (code?'Código digitado · '+code:'');
  };
  codeField.oninput=()=>{
    codeField.value=codeField.value.replace(/[^0-9]/g,'').slice(0,6);
    showDialogCode();
  };
  async function library() {
    const id=++libraryRequest;
    libraryStatus.textContent='Carregando biblioteca…';
    try {
      const data=await fetchJson('?action=karaokeLibrary');
      if (closed || id!==libraryRequest) return;
      const local=data.songs.map(name=>({name,code:karaokeFileCode(name)})).filter(entry=>entry.code);
      catalog=data.catalog || {};
      const linked=(data.youtube || []).filter(row=>/^[A-Za-z0-9_-]{11}$/.test(row.videoId) && /^\d{6}-/.test(row.filename)).map(row=>{
        catalog[row.filename]=row;
        return {name:row.filename,code:row.filename.slice(0,6),videoId:row.videoId};
      });
      songs=local.concat(linked).sort((a,b)=>a.code.localeCompare(b.code) || a.name.localeCompare(b.name,'pt-BR'));
      if (!data.errors.songs) {
        const names=new Set(songs.map(entry=>entry.name));
        for (let i=queue.length-1;i>=0;i--) {
          if (queue[i]===activeEntry || names.has(queue[i].name)) continue;
          const matches=songs.filter(entry=>entry.code===queue[i].code);
          if (matches.length===1) queue[i]={...matches[0]};
          else queue.splice(i,1);
        }
      }
      showDialogCode();
      images=data.images;
      waitMinutes=data.playback?.waitMinutes ?? 5;
      controlsHideSeconds=data.playback?.controlsHideSeconds ?? 5;
      if (document.fullscreenElement===player) revealControls();
      scoring=data.playback?.scoreEnabled ?? false;
      if (!difficultyChanged) difficulty=data.playback?.difficulty ?? 3;
      announceLevel();
      paintQueue();
      const info=data.songInfo;
      const status=[!data.configured?'Configure a pasta de músicas no Painel de Controle.':
        data.errors.songs?'Pasta de músicas indisponível. Confira o acesso da conta ao grupo e ao local, e o caminho no servidor.':
        !songs.length?'Nenhuma música com nome no padrão de seis dígitos.':songs.length+' música(s).'];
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
      const ignored=data.songs.length-local.length;
      if (ignored) status.push(ignored+' arquivo(s) com nome fora do padrão.');
      libraryStatus.textContent=status.join(' ');
      slide=-2;
      renderPosition();
    } catch (error) {
      if (!closed && id===libraryRequest) libraryStatus.textContent=error.message;
    }
  }
  function displayProgress(elapsed,duration) {
    const end=Number.isFinite(duration) && duration>0?duration:0;
    const current=Number.isFinite(elapsed)?Math.max(0,Math.min(elapsed,end)):0;
    slider.max=end;
    slider.value=current;
    slider.setAttribute('aria-valuetext',format(current));
    time.textContent=format(current)+' / '+format(end);
    controlsLine.style.setProperty('--karaoke-progress',(end?100*current/end:0).toFixed(2)+'%');
  }

  function renderPosition() {
    const elapsed=Math.min(clock(),song?.duration || 0);
    if (videoMode() || youtubeMode()) return;
    displayProgress(elapsed,song?.duration || 0);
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
    const at=Math.max(audio.currentTime+.005,origin+note.time/rate);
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
      voice.frequency.setValueAtTime(440*2**((note.pitch+transpose-69)/12),at);
      const end=Math.max(at+.025,origin+note.end/rate);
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
    while (noteIndex<song.notes.length && song.notes[noteIndex].time<elapsed+.18*rate) {
      sound(song.notes[noteIndex++],elapsed);
    }
  }
  function frame() {
    renderPosition();
    if (clock()>=song.duration) finishTrack();
    else animation=requestAnimationFrame(frame);
  }
  async function resumeAudio() {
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
  }
  async function start() {
    if (!song || closed || playing || !song.notes.length) return;
    const id=++playbackRequest;
    await resumeAudio();
    if (!song || closed || id!==playbackRequest) return;
    gain.gain.value=Number(volume.value);
    if (position>=song.duration) position=0;
    origin=audio.currentTime-position/rate+.025;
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
  async function loadSong(name,entry = null) {
    cancelWaiting();
    dismissScore();
    activeEntry=entry;
    autoVideo=Boolean(entry);
    paintQueue();
    trackRequest?.abort();
    const request=new AbortController();
    trackRequest=request;
    pause();
    closeYoutube();
    video.pause();
    video.hidden=true;
    player.classList.remove('karaoke-video');
    video.removeAttribute('src');
    video.load();
    position=0; song=null; lines=[]; shownLine=-2;
    displayProgress(0,0);
    slider.disabled=play.disabled=stop.disabled=true;
    title.textContent=trackLabel(name);
    pitch.disabled=Boolean(entry?.videoId) || /\.mp4$/i.test(name);
    speed.disabled=Boolean(entry?.videoId);
    if (entry?.videoId) {
      await openYoutubePlayer(entry.videoId,request);
      return;
    }
    if (/\.mp4$/i.test(name)) {
      video.hidden=false;
      player.classList.add('karaoke-video');
      photo.hidden=true;
      slide=-2;
      notesStatus.textContent='Carregando vídeo…';
      video.volume=Number(volume.value);
      video.src=endpoint('songs',name);
      return;
    }
    autoVideo=false;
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
      shownLine=-2;
      slider.max=song.duration;
      slider.disabled=stop.disabled=false;
      play.disabled=!song.notes.length;
      notesStatus.textContent=!song.notes.length?'O arquivo não contém notas reproduzíveis.':lines.length?'':'Sem letra sincronizada.';
      renderPosition();
      if (entry && !song.notes.length) finishTrack('O arquivo não contém notas reproduzíveis.');
      else if (entry) startPlayback();
    } catch (error) {
      if (!closed && !request.signal.aborted) finishTrack(error.message);
    }
  }

  function closeYoutube() {
    clearInterval(youtubeTimer);
    clearTimeout(youtubeInit);
    youtubePlaying=false;
    const playerToDestroy=youtubePlayer;
    youtubePlayer=null;
    youtubeHost.hidden=true;
    youtubeLink.hidden=true;
    youtubeLink.removeAttribute('href');
    playerToDestroy?.destroy();
    youtubeHost.replaceChildren();
    player.classList.remove('karaoke-embedded');
  }
  function showYoutubeTime() {
    if (!youtubePlayer?.getDuration) return;
    const duration=youtubePlayer.getDuration(), elapsed=youtubePlayer.getCurrentTime();
    if (!Number.isFinite(duration) || !Number.isFinite(elapsed) || duration<=0) return;
    displayProgress(elapsed,duration);
  }
  async function openYoutubePlayer(id,request) {
    autoVideo=false;
    stop.disabled=false;
    photo.hidden=true;
    youtubeHost.hidden=false;
    youtubeLink.href='https://www.youtube.com/watch?v='+encodeURIComponent(id);
    youtubeLink.hidden=false;
    player.classList.add('karaoke-embedded');
    notesStatus.textContent='Carregando vídeo do YouTube…';
    const current=()=>!closed && !request.signal.aborted && trackRequest===request && youtubeMode();
    try {
      const YT=await loadKaraokeYoutubeAPI();
      if (!current()) return;
      const mount=document.createElement('div');
      youtubeHost.append(mount);
      youtubeInit=setTimeout(()=>{ if (current()) finishTrack('O player do YouTube não respondeu.'); },15000);
      const failed=()=>{
        if (current()) {
          slider.disabled=play.disabled=stop.disabled=true;
          finishTrack('O YouTube não permitiu reproduzir este vídeo.');
        }
      };
      youtubePlayer=new YT.Player(mount,{
        videoId:id, host:'https://www.youtube.com',
        playerVars:{origin:location.origin,playsinline:1,autoplay:0},
        events:{
          onReady:event=>{
            if (!current()) return;
            clearTimeout(youtubeInit);
            notesStatus.textContent='';
            event.target.setVolume(Number(volume.value)*100);
            slider.disabled=play.disabled=stop.disabled=false;
            youtubeTimer=setInterval(showYoutubeTime,250);
            if (!panel.hidden && document.visibilityState!=='hidden') event.target.playVideo();
          },
          onStateChange:event=>{
            if (!current()) return;
            if (event.data===YT.PlayerState.ENDED) { finishTrack(); return; }
            youtubePlaying=event.data===YT.PlayerState.PLAYING;
            play.textContent=youtubePlaying?'⏸ Pausar':'▶ Tocar';
            showYoutubeTime();
          },
          onAutoplayBlocked:()=>{ if (current()) notesStatus.textContent='Pressione Tocar no player do YouTube para liberar a reprodução.'; },
          onError:failed,
        },
      });
    } catch (error) { if (current()) finishTrack(error.message); }
  }

  photo.onerror=()=>{ photo.hidden=true; };
  find('[data-reload]').onclick=library;
  function updateVideoPosition() {
    if (!videoMode() || !Number.isFinite(video.duration)) return;
    displayProgress(video.currentTime,video.duration);
  }
  video.onloadedmetadata=()=>{
    if (!videoMode()) return;
    notesStatus.textContent='';
    play.disabled=stop.disabled=false;
    slider.disabled=!Number.isFinite(video.duration);
    video.playbackRate=rate;
    updateVideoPosition();
    if (autoVideo) {
      autoVideo=false;
      playVideo();
    }
  };
  video.ontimeupdate=video.ondurationchange=updateVideoPosition;
  video.onpause=()=>{ if (videoMode()) play.textContent='▶ Tocar'; };
  video.onended=()=>{ if (videoMode()) finishTrack(); };
  video.onplay=()=>{ if (videoMode()) play.textContent='⏸ Pausar'; };
  video.onerror=()=>{
    if (!videoMode()) return;
    slider.disabled=play.disabled=stop.disabled=true;
    finishTrack('Não foi possível abrir o MP4. Confira o acesso e a compatibilidade do vídeo.');
  };
  function clearControlsTimer() {
    clearTimeout(controlsTimer);
    controlsTimer=0;
  }
  function revealControls(restoreFocus = false) {
    clearControlsTimer();
    controlsLine.hidden=true;
    controls.hidden=false;
    if (restoreFocus) fullscreen.focus({preventScroll:true});
    if (document.fullscreenElement!==player || controlsHideSeconds===0) return;
    controlsTimer=setTimeout(()=>{
      if (document.fullscreenElement!==player || closed) return;
      if (controls.contains(document.activeElement)) player.focus({preventScroll:true});
      controls.hidden=true;
      controlsLine.hidden=false;
    },controlsHideSeconds*1000);
  }
  controlsLine.onclick=()=>revealControls(true);
  player.addEventListener('pointermove',()=>{ if (document.fullscreenElement===player) revealControls(); });
  player.addEventListener('pointerdown',()=>{ if (document.fullscreenElement===player && controlsLine.hidden) revealControls(); });
  const updateFullscreen=()=>{
    const active=document.fullscreenElement===player;
    fullscreen.setAttribute('aria-pressed',String(active));
    fullscreen.textContent=active?'⛶ Sair da tela cheia':'⛶ Tela cheia';
    revealControls();
  };
  player.addEventListener('fullscreenchange',updateFullscreen);
  fullscreen.onclick=async ()=>{
    try {
      if (document.fullscreenElement===player) await document.exitFullscreen();
      else if (player.requestFullscreen) { await player.requestFullscreen(); player.focus({preventScroll:true}); }
      else throw new Error('Tela cheia do palco indisponível neste navegador.');
    } catch (error) { notesStatus.textContent=error.message; }
  };
  function playVideo() {
    const current=trackRequest;
    video.play().catch(error=>{
      if (videoMode() && current===trackRequest && error.name!=='AbortError') {
        notesStatus.textContent=error.name==='NotAllowedError'?'Pressione Tocar para o navegador liberar o áudio.':error.message;
      }
    });
  }
  play.onclick=()=>{
    cancelWaiting();
    dismissScore();
    if (scoring) resumeAudio().catch(()=>{});
    if (youtubeMode()) {
      if (youtubePlaying) youtubePlayer?.pauseVideo?.();
      else youtubePlayer?.playVideo?.();
    } else if (videoMode()) {
      if (video.paused) playVideo();
      else video.pause();
    } else if (playing) { pause(); renderPosition(); }
    else startPlayback();
  };
  stop.onclick=()=>{
    if (youtubeMode()) { youtubePlayer?.pauseVideo?.(); youtubePlayer?.seekTo?.(0,true); showYoutubeTime(); }
    else if (videoMode()) { video.pause(); video.currentTime=0; updateVideoPosition(); }
    else { pause(); position=0; renderPosition(); }
  };
  skip.onclick=()=>{
    dismissScore();
    if (activeEntry) {
      trackRequest?.abort();
      finishTrack('Faixa pulada.');
    } else if (queue.length) nextInQueue();
  };
  function adjustMusic() {
    const resume=playing;
    if (resume) pause();
    rate=Number(speed.value);
    transpose=Number(pitch.value);
    if (videoMode()) video.playbackRate=rate;
    else if (resume) startPlayback();
  }
  speed.onchange=pitch.onchange=adjustMusic;
  function moveRange(control, step) {
    if (control.disabled) return;
    control.value=Math.min(Number(control.max),Math.max(Number(control.min),Number(control.value)+step));
    (control.oninput || control.onchange)?.();
  }
  function keyboard(event) {
    if (activeFileWindow!==windowState || event.defaultPrevented || event.isComposing || event.ctrlKey || event.metaKey ||
        !document.querySelector('#modal').classList.contains('hidden')) return;
    const key=event.key.toLowerCase();
    if (event.altKey) {
      if (key==='k') { event.preventDefault(); revealControls(); codeField.focus({preventScroll:true}); }
      return;
    }
    if (/^\d$/.test(key) || (key==='backspace' && codeField.value) || (key==='enter' && codeField.value)) {
      event.preventDefault();
      event.stopPropagation();
      revealControls();
      if (event.repeat) return;
      if (key==='enter') {
        if (enqueueCode(codeField.value) && dialog.open) dialog.close();
      } else if (key==='backspace') codeField.value=codeField.value.slice(0,-1);
      else if (codeField.value.length<6) codeField.value+=key;
      if (key!=='enter') showDialogCode();
      return;
    }
    const adjustDifficulty=step=>{
      difficultyChanged=true;
      difficulty=Math.max(1,Math.min(5,difficulty+step));
      announceLevel();
    };
    const shortcuts={
      ' ':()=>play.click(), f:()=>openList('queue'), m:()=>openList('songs'), t:()=>fullscreen.click(),
      n:()=>skip.click(), s:()=>stop.click(),
      ',':()=>adjustDifficulty(-1), '<':()=>adjustDifficulty(-1),
      '.':()=>adjustDifficulty(1), '>':()=>adjustDifficulty(1),
      arrowleft:()=>moveRange(slider,-5), arrowright:()=>moveRange(slider,5),
      arrowup:()=>moveRange(volume,.05), arrowdown:()=>moveRange(volume,-.05),
      '+':()=>changeOption(speed,1), '=':()=>changeOption(speed,1), '-':()=>changeOption(speed,-1),
      '[':()=>changeOption(pitch,-1), ']':()=>changeOption(pitch,1),
    };
    if (Object.hasOwn(shortcuts,key)) {
      event.preventDefault();
      event.stopPropagation();
      revealControls();
      if (!event.repeat || key.startsWith('arrow')) shortcuts[key]();
    }
  }
  function changeOption(select,direction) {
    if (select.disabled) return;
    select.selectedIndex=Math.max(0,Math.min(select.options.length-1,select.selectedIndex+direction));
    adjustMusic();
  }
  slider.onchange=()=>{
    const value=Number(slider.value), resume=playing;
    if (youtubeMode()) { youtubePlayer?.seekTo?.(value,true); return; }
    if (videoMode()) { video.currentTime=value; return; }
    pause(); position=value; renderPosition();
    if (resume && position<song.duration) startPlayback();
  };
  volume.oninput=()=>{
    const level=Number(volume.value);
    if (gain) gain.gain.value=level;
    video.volume=level;
    youtubePlayer?.setVolume?.(level*100);
  };
  const windowState=registerFileWindow(key,{name:'Karaokê'},panel);
  document.addEventListener('keydown',keyboard,true);
  windowState.onShow=()=>{ player.focus({preventScroll:true}); library(); };
  windowState.onHide=()=>{
    clearControlsTimer();
    if (dialog.open) dialog.close();
    youtubePlayer?.pauseVideo?.();
  };
  if (!panel.hidden) player.focus({preventScroll:true});
  windowState.onClose=()=>{
    closed=true;
    clearControlsTimer();
    document.removeEventListener('keydown',keyboard,true);
    if (dialog.open) dialog.close();
    dismissScore();
    cancelWaiting();
    trackRequest?.abort();
    closeYoutube();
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
