'use strict';

let blockedDesktopApps = new Set();
let desktopAppearance = null;

function appAvailable(app) {
  return !blockedDesktopApps.has(app);
}

function windowApplication(key) {
  const [kind, name] = key.split(':', 2);
  return kind === 'app' ? name : kind === 'preview' ? 'media' : kind;
}

function refreshAccountApps() {
  const host = document.querySelector('[data-account-app-groups]');
  const groups = [];
  for (const section of document.querySelectorAll('#desktopHome [data-app-group]')) {
    const launches = [...section.querySelectorAll('button[data-desktop-app],button[data-open-settings]')]
      .filter(button => appAvailable(button.dataset.desktopApp));
    if (!launches.length) continue;

    const group = document.createElement('details');
    group.className = 'account-app-group';
    const summary = document.createElement('summary');
    summary.className = 'btn';
    const icon = document.createElement('img');
    icon.src = 'icones/' + (section.dataset.appGroupIcon || 'ui-grupos.png');
    icon.alt = '';
    icon.className = 'desktop-menu-icon';
    const arrow = document.createElement('span');
    arrow.className = 'account-menu-arrow';
    arrow.setAttribute('aria-hidden','true');
    arrow.textContent = '›';
    summary.append(icon,section.dataset.appGroup,arrow);
    const buttons = document.createElement('div');
    for (const launch of launches) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'btn';
      button.textContent = [...launch.childNodes]
        .filter(node => node.nodeType !== Node.ELEMENT_NODE || node.getAttribute('aria-hidden') !== 'true')
        .map(node => node.textContent).join('').trim();
      const tileIcon = launch.querySelector('.desktop-icon');
      if (tileIcon) {
        const appIcon = tileIcon.cloneNode(true);
        appIcon.classList.add('desktop-menu-icon');
        button.prepend(appIcon);
      }
      button.onclick = () => {
        if (appAvailable(launch.dataset.desktopApp)) launch.click();
      };
      buttons.append(button);
    }
    group.append(summary,buttons);
    groups.push(group);
  }
  host.replaceChildren(...groups);
  document.getElementById('accountApps').hidden = !groups.length;
}

function bindLibraryFolderPicker(group, action, applicationLabel, getValue, setValue, canUse = path => !!path) {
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
  const update=()=>{ chosen.textContent=getValue() || 'Nenhuma pasta selecionada'; };
  async function browse(next) {
    const id=++request;
    use.disabled=select.disabled=up.disabled=true;
    current.textContent='Carregando pastas…';
    try {
      const {folders,unavailable=[]}=await fetchJson('?'+new URLSearchParams({action,path:next}));
      if (id!==request) return;
      path=next;
      select.replaceChildren(new Option(folders.length?'Abrir pasta…':'Sem subpastas',''));
      for (const folder of folders) select.add(new Option(folder.name,folder.path));
      current.textContent=path || (folders.length ? 'Raiz virtual' :
        unavailable.length ? 'Nenhum dos locais autorizados está disponível.' : 'Nenhum local autorizado para '+applicationLabel+'.');
      notices.replaceChildren(...unavailable.map(({name,reason})=>{
        const item=document.createElement('li');
        item.textContent=name+' — '+reason;
        return item;
      }));
      notices.hidden=!unavailable.length;
      use.disabled=!canUse(path);
      up.disabled=!path;
      select.disabled=!folders.length;
    } catch (error) {
      if (id!==request) return;
      current.textContent=error.message;
      up.disabled=!path;
      use.disabled=!canUse(path);
      select.disabled=select.options.length<2;
      select.selectedIndex=0;
    }
  }
  select.onchange=()=>{ if (select.value) browse(select.value); };
  up.onclick=()=>browse(path.slice(0,path.lastIndexOf('/')));
  use.onclick=()=>{ setValue(path); update(); };
  group.querySelector('[data-clear]').onclick=()=>{ setValue(''); update(); };
  update();
  browse('');
}

function setDesktopPermissions(blocked) {
  blockedDesktopApps = new Set(blocked || []);
  for (const tile of document.querySelectorAll('[data-desktop-app]')) {
    tile.hidden = !appAvailable(tile.dataset.desktopApp);
  }
  refreshAccountApps();
  for (const windowState of fileWindows.values()) {
    const allowed = appAvailable(windowApplication(windowState.key));
    if (!allowed && windowState.key === 'app:music') {
      removeFileWindow(windowState);
      continue;
    }
    if (!allowed && activeFileWindow === windowState) hideFileWindow(windowState);
    windowState.task.classList.toggle('hidden', !allowed);
  }
  $('#fileTasks').hidden = ![...fileWindows.values()].some(entry => !entry.task.classList.contains('hidden'));
  if (appAvailable('mail')) MailAppUI.start();
  else MailAppUI.stop();
  if (appAvailable('calendar')) CalendarApp.startReminders();
  else CalendarApp.stopReminders();
}

const interfaceThemes={
  default:'PHPFileMan', 'mercado-livre':'Mercado Livre', shopee:'Shopee', amazon:'Amazon',
  nubank:'Nubank', itau:'Itaú', ifood:'iFood', magalu:'Magalu', whatsapp:'WhatsApp claro',
  youtube:'YouTube', spotify:'Spotify claro', discord:'Discord', bradesco:'Bradesco',
  'banco-do-brasil':'Banco do Brasil', globo:'Globo',
  'whatsapp-escuro':'WhatsApp escuro', 'spotify-escuro':'Spotify escuro',
  facebook:'Facebook', 'windows-mce':'Windows Media Center (MCE)', 'youtube-escuro':'YouTube escuro',
  flamengo:'Flamengo', palmeiras:'Palmeiras', corinthians:'Corinthians', 'sao-paulo':'São Paulo',
  'atletico-mg':'Atlético Mineiro', 'botafogo':'Botafogo', 'cruzeiro':'Cruzeiro',
  'fluminense':'Fluminense', 'gremio':'Grêmio', 'internacional':'Internacional',
  'santos':'Santos', 'vasco':'Vasco da Gama', 'boca-juniors':'Boca Juniors',
  'celtic':'Celtic', 'fiorentina':'Fiorentina', 'liverpool':'Liverpool',
  'figma-lavanda':'Campos de lavanda', 'figma-lago':'Lago congelado',
  'figma-oliveiras':'Bosque de oliveiras', 'figma-melancia':'Explosão de melancia',
  'figma-trufa':'Trufa de chocolate', 'figma-tinta':'Lavagem de tinta', 'figma-deserto':'Crepúsculo do deserto',
  'figma-cacto':'Flor de cacto', 'figma-cerejeira':'Flor de cerejeira', 'figma-limao':'Limão vibrante',
  'figma-manga':'Picolé de manga', 'figma-chiclete':'Chiclete pop', 'figma-reacao':'Reação química',
  'figma-selva-neon':'Selva neon', 'figma-arte-pop':'Arte pop', 'figma-neon-noir':'Neon noir',
  'figma-cobalto':'Céu de cobalto', 'figma-joias':'Caixa de joias', 'figma-luxo':'Luxo discreto',
  'figma-loft':'Loft urbano', 'figma-luar':'À luz da lua', 'figma-menta':'Frescor mentolado',
  'figma-mare':'Maré oceânica', 'figma-tropical':'Floresta tropical',
};

function applyDesktopAppearance(settings) {
  desktopAppearance = settings;
  document.documentElement.dataset.colorTheme=Object.hasOwn(interfaceThemes,settings.colorTheme)
    ? settings.colorTheme : 'default';
  const desktop = $('#desktopHome');
  desktop.dataset.background = settings.background;
  desktop.dataset.density = settings.density;
  const wallpaper = settings.wallpaper || '';
  if (settings.background === 'custom' && /^data:image\/(?:png|jpeg|webp);base64,[A-Za-z0-9+/=]+$/.test(wallpaper)) {
    desktop.style.setProperty('--desktop-wallpaper', 'url("' + wallpaper + '")');
  } else {
    desktop.style.removeProperty('--desktop-wallpaper');
  }
  $('#desktopCreateGroup').hidden = !settings.showCreate;
}

async function openDesktopAppearance() {
  try {
    const { settings } = desktopAppearance ? { settings: desktopAppearance } : await api('desktopAppearance');
    const themes = {sky:'Céu',forest:'Floresta',sand:'Areia',night:'Noite',custom:'Minha imagem'};
    const options = Object.entries(themes).map(([theme,label]) =>
      '<label class="desktop-theme-option"><input type="radio" name="desktopBackground" value="' + theme + '"' +
      (theme === settings.background ? ' checked' : '') + '><span class="desktop-swatch" data-background="' + theme +
      '"></span><span>' + label + '</span></label>').join('');
    openModal('Personalizar área de trabalho',
      '<fieldset class="desktop-theme-list"><legend>Pano de fundo</legend>' + options + '</fieldset>' +
      '<label for="desktopWallpaper">Imagem PNG, JPEG ou WebP de até 1 MiB</label>' +
      '<input type="file" id="desktopWallpaper" accept="image/png,image/jpeg,image/webp">' +
      '<label for="desktopDensity">Tamanho dos atalhos</label><select id="desktopDensity">' +
      '<option value="comfortable">Confortável</option><option value="compact">Compacto</option></select>' +
      '<label><input type="checkbox" id="desktopShowCreate"> Mostrar atalhos do Office</label>',
      async () => {
        const submit = $('#modalOk');
        submit.disabled = true;
        try {
          const background = $('#modalBody input[name="desktopBackground"]:checked').value;
          const density = $('#desktopDensity').value;
          const showCreate = $('#desktopShowCreate').checked;
          const file = $('#desktopWallpaper').files[0];
          if (file && file.size > 1048576) throw new Error('Escolha uma imagem de até 1 MiB.');
          let wallpaper = settings.wallpaper;
          if (background === 'custom' && file) {
            wallpaper = await new Promise((resolve, reject) => {
              const reader = new FileReader();
              reader.onload = () => resolve(reader.result);
              reader.onerror = () => reject(new Error('Não foi possível ler a imagem.'));
              reader.readAsDataURL(file);
            });
          }
          const result = await api('desktopAppearance', { method:'POST', data:{ background,density,showCreate,wallpaper } });
          applyDesktopAppearance(result.settings);
          toast('Aparência atualizada.');
        } finally {
          submit.disabled = false;
        }
      }, 'Salvar');
    $('#desktopDensity').value = settings.density;
    $('#desktopShowCreate').checked = settings.showCreate;
    $('#desktopWallpaper').onchange = event => {
      if (event.target.files.length) $('#modalBody input[value="custom"]').checked = true;
    };
  } catch (error) {
    toast(error.message,true);
  }
}

async function renderInterfaceThemes(host) {
  host.textContent='Carregando temas…';
  let settings;
  try { ({settings}=desktopAppearance ? {settings:desktopAppearance} : await api('desktopAppearance')); }
  catch (error) { host.textContent=error.message; return; }
  if (!host.isConnected) return;
  const selected=Object.hasOwn(interfaceThemes,settings.colorTheme)?settings.colorTheme:'default';
  const groups={'Marcas e sistemas':[], 'Times brasileiros':[], 'Times internacionais':[], 'Combinações do Figma':[]};
  const brazilianTeams=new Set([
    'flamengo','palmeiras','corinthians','sao-paulo',
    'atletico-mg', 'botafogo', 'cruzeiro', 'fluminense',
    'gremio', 'internacional', 'santos', 'vasco',
  ]);
  const internationalTeams=new Set(['boca-juniors','celtic','fiorentina','liverpool']);
  for (const [id,label] of Object.entries(interfaceThemes)) {
    let group='Marcas e sistemas';
    if (id.startsWith('figma-')) group='Combinações do Figma';
    else if (brazilianTeams.has(id)) group='Times brasileiros';
    else if (internationalTeams.has(id)) group='Times internacionais';
    groups[group].push('<label class="interface-theme-option"><input type="radio" name="interfaceTheme" value="'+id+'"'+
      (id===selected?' checked':'')+'><span class="interface-theme-swatches" data-color-theme="'+id+
      '" aria-hidden="true"></span><span>'+label+'</span></label>');
  }
  host.className='admin-card admin-group-editor';
  host.innerHTML=`<form class="interface-theme-gallery">
    <section class="interface-theme-preview" data-color-theme="${selected}" aria-label="Prévia do tema">
      <header><span>Prévia</span><strong data-preview-title></strong></header>
      <div><span aria-hidden="true"></span><b aria-hidden="true"></b></div>
    </section>
    ${Object.entries(groups).map(([label,items])=>'<fieldset><legend>'+label+'</legend><div class="interface-theme-list">'+items.join('')+'</div></fieldset>').join('')}
    <div class="admin-group-actions"><button type="submit" class="btn primary">Salvar tema</button><span class="muted" role="status"></span></div>
  </form>`;
  const form=host.querySelector('form'), preview=form.querySelector('.interface-theme-preview');
  const status=form.querySelector('[role=status]'), submit=form.querySelector('button');
  const currentChoice=()=>form.querySelector('input[name=interfaceTheme]:checked').value;
  const updatePreview=()=>{
    const chosen=currentChoice();
    preview.dataset.colorTheme=chosen;
    preview.querySelector('[data-preview-title]').textContent=interfaceThemes[chosen];
  };
  form.onchange=()=>{
    status.textContent='';
    updatePreview();
  };
  form.onsubmit=async event=>{
    event.preventDefault();
    if (submit.disabled) return;
    submit.disabled=true;
    try {
      const result=await api('desktopAppearance',{method:'POST',data:{colorTheme:currentChoice()}});
      applyDesktopAppearance(result.settings);
      status.textContent='Tema salvo.';
    } catch (error) {
      status.textContent=error.message;
    } finally { submit.disabled=false; }
  };
  updatePreview();
}

async function openDesktopPermissions(user) {
  try {
    const data=await fetchJson('?action=accessRules&subject=user&id='+user.id);
    openModal('Permissões de '+user.username,'<div data-user-matrix>'+permissionGrid(data)+'</div>',async ()=>{
      const submit=$('#modalOk');
      submit.disabled=true;
      try {
        const {blocked}=await api('accessRules',{method:'POST',data:{subject:'user',id:user.id,rules:collect()}});
        setDesktopPermissions(blocked);
        if (appAvailable('files')) await refreshAll();
        toast('Permissões atualizadas.');
      } finally { submit.disabled=false; }
    },'Salvar permissões');
    const collect=bindPermissionGrid($('[data-user-matrix]'));
  } catch (error) {
    toast(error.message,true);
  }
}

function associatedApp(item) {
  if (officeFileType(item)) return 'office';
  if (csvFile(item) || canOpenCode(item)) return 'code';
  if (item.nativeDocument || /^(?:image|audio|video)\/|^application\/pdf$/i.test(item.mime || item.mimeType || '') ||
      /\.(?:pdf|jpe?g|png|gif|webp|avif|bmp|mp3|m4a|aac|ogg|opus|wav|flac|mp4|m4v|webm|mov|mkv|ogv)$/i.test(item.name)) {
    return 'media';
  }
  return null;
}
