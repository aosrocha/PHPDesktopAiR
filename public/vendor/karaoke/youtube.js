'use strict';

let karaokeYoutubeScript;
function loadKaraokeYoutubeAPI() {
  if (window.YT?.Player) return Promise.resolve(window.YT);
  if (karaokeYoutubeScript) return karaokeYoutubeScript;
  karaokeYoutubeScript=new Promise((resolve,reject)=>{
    const script=document.createElement('script');
    script.src='https://www.youtube.com/iframe_api';
    const original=window.onYouTubeIframeAPIReady;
    const fail=()=>{
      clearTimeout(timeout);
      window.onYouTubeIframeAPIReady=original;
      script.remove();
      reject(new Error('Não foi possível carregar o player do YouTube.'));
    };
    const timeout=setTimeout(fail,12000);
    window.onYouTubeIframeAPIReady=()=>{
      clearTimeout(timeout);
      window.onYouTubeIframeAPIReady=original;
      resolve(window.YT);
      if (typeof original==='function') original();
    };
    script.onerror=fail;
    document.head.append(script);
  }).catch(error=>{ karaokeYoutubeScript=null; throw error; });
  return karaokeYoutubeScript;
}

function openKaraokeYoutubeImport(onImported) {
  openModal('Adicionar do YouTube',`
    <form data-karaoke-youtube-form>
      <label>Link do vídeo ou da playlist
        <input type="url" name="url" maxlength="1024" placeholder="https://www.youtube.com/…" required>
      </label>
      <button class="btn" type="button" data-youtube-preview>Consultar link</button>
      <label>Como reproduzir
        <select name="mode">
          <option value="youtube">Usar o player do YouTube</option>
          <option value="local">Salvar um MP4 na biblioteca local</option>
        </select>
      </label>
      <p class="muted" data-youtube-mode-help></p>
      <label data-youtube-local hidden>Arquivo MP4 autorizado
        <input type="file" name="localFile" accept=".mp4,video/mp4" disabled>
      </label>
      <p data-youtube-status role="status"></p>
      <div data-youtube-entries></div>
    </form>`,async ()=>{
    if (!rows.length || busy) return true;
    const items=[];
    for (const row of rows) {
      if (!row.selected.checked) continue;
      if (!row.artist.value.trim() || !row.title.value.trim() ||
          !row.artist.reportValidity() || !row.title.reportValidity() || !row.year.reportValidity()) {
        status.textContent='Preencha artista, música e os dados válidos de cada vídeo selecionado.';
        (!row.artist.value.trim()?row.artist:row.title).focus();
        return true;
      }
      items.push({id:row.id,artist:row.artist.value.trim(),title:row.title.value.trim(),album:row.album.value.trim(),
        year:row.year.value.trim(),genre:row.genre.value.trim()});
    }
    if (!items.length) { status.textContent='Selecione pelo menos um vídeo.'; return true; }
    const local=form.elements.mode.value==='local';
    if (local && (items.length!==1 || !form.elements.localFile.reportValidity())) {
      status.textContent=items.length!==1?'Para salvar um MP4, selecione um vídeo por vez.':'Selecione o arquivo MP4 para salvar.';
      return true;
    }
    busy=true;
    const submit=document.querySelector('#modalOk');
    submit.disabled=preview.disabled=form.elements.url.disabled=form.elements.mode.disabled=true;
    try {
      if (local) {
        const {artist,title,album,year,genre}=items[0];
        const formData=new FormData();
        for (const [key,value] of Object.entries({artist,title,album,year,genre})) formData.append(key,value);
        formData.append('file',form.elements.localFile.files[0]);
        const {name}=await api('karaokeImport',{method:'POST',formData});
        toast('MP4 salvo na biblioteca como '+name+'.');
      } else {
        const {count}=await api('karaokeYoutubeImport',{method:'POST',data:{items}});
        toast(count+' vídeo(s) adicionado(s) à coletânea pelo YouTube.');
      }
      onImported();
    } finally {
      busy=false;
      if (form.isConnected) submit.disabled=preview.disabled=form.elements.url.disabled=form.elements.mode.disabled=false;
    }
  },'Adicionar à coletânea');
  const form=document.querySelector('[data-karaoke-youtube-form]');
  const preview=form.querySelector('[data-youtube-preview]'), status=form.querySelector('[data-youtube-status]');
  const results=form.querySelector('[data-youtube-entries]');
  const localField=form.querySelector('[data-youtube-local]'), modeHelp=form.querySelector('[data-youtube-mode-help]');
  const updateMode=()=>{
    const local=form.elements.mode.value==='local';
    localField.hidden=!local;
    form.elements.localFile.required=local;
    form.elements.localFile.disabled=!local;
    modeHelp.textContent=local
      ? 'Selecione um MP4 que você já possui e tem autorização para usar. O link serve para consultar os dados do vídeo.'
      : 'A coletânea salva o link e reproduz pelo player do YouTube.';
  };
  form.elements.mode.onchange=updateMode;
  updateMode();
  let rows=[], busy=false, revision=0;
  form.onsubmit=event=>{ event.preventDefault(); if (!preview.disabled) preview.click(); };
  form.elements.url.oninput=()=>{
    revision++;
    rows=[];
    results.replaceChildren();
    status.textContent='';
    preview.disabled=false;
  };
  preview.onclick=async ()=>{
    if (busy || !form.elements.url.reportValidity()) return;
    const request=++revision;
    preview.disabled=true;
    rows=[];
    results.replaceChildren();
    status.textContent='Consultando YouTube…';
    try {
      const {items,hasMore}=await api('karaokeYoutubePreview',{method:'POST',data:{url:form.elements.url.value}});
      if (!form.isConnected || request!==revision) return;
      status.textContent=!items.length?'Nenhum vídeo público encontrado.':
        items.length+' vídeo(s). Marque os que deseja importar.'+(hasMore?' A consulta mostrou os primeiros 150 itens da playlist.':'');
      for (const entry of items) {
        const box=document.createElement('fieldset');
        box.className='karaoke-youtube-entry';
        box.innerHTML=`<legend><label><input type="checkbox"> Importar vídeo</label></legend>
          <a data-source target="_blank" rel="noopener">Abrir no YouTube</a>
          <label>Artista ou banda <input type="text" data-artist maxlength="180"></label>
          <label>Nome da música <input type="text" data-title maxlength="180"></label>
          <label>Álbum <input type="text" data-album maxlength="180"></label>
          <label>Ano <input type="text" data-year pattern="[1-9][0-9]{3}" inputmode="numeric" maxlength="4"></label>
          <label>Gênero <input type="text" data-genre maxlength="100"></label>
          <div class="karaoke-folder-actions">
            <a class="btn" data-discogs target="_blank" rel="noopener">Pesquisar no Discogs</a>
            <a class="btn" data-immub target="_blank" rel="noopener">Pesquisar no IMMuB</a>
          </div>`;
        const row={id:entry.id,selected:box.querySelector('input[type=checkbox]')};
        for (const key of ['artist','title','album','year','genre']) row[key]=box.querySelector('[data-'+key+']');
        row.selected.checked=items.length===1;
        const source=box.querySelector('[data-source]');
        source.href='https://www.youtube.com/watch?v='+encodeURIComponent(entry.id);
        source.textContent=entry.label || 'Abrir no YouTube';
        row.title.value=(entry.label || '').slice(0,180);
        const update=()=>{
          const query=[row.artist.value.trim(),row.title.value.trim()].filter(Boolean).join(' ');
          box.querySelector('[data-discogs]').href='https://www.discogs.com/search/?'+new URLSearchParams({q:query,type:'release'});
          box.querySelector('[data-immub]').href='https://www.google.com/search?'+new URLSearchParams({q:'site:immub.org '+query});
        };
        row.artist.oninput=row.title.oninput=update;
        update();
        rows.push(row);
        results.append(box);
      }
    } catch (error) {
      if (form.isConnected && request===revision) status.textContent=error.message;
    } finally {
      if (request===revision) preview.disabled=false;
    }
  };
}
