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

const desktopHome = document.getElementById('desktopHome');
const desktopGroups = document.getElementById('desktopGroups');
const desktopBack = document.getElementById('desktopBack');
const desktopStandby = document.getElementById('desktopStandby');
const desktopStandbyButton = document.getElementById('desktopStandbyButton');
const desktopSections = new Map();
const desktopCarousels = new Map();
let desktopGroup = null;
let desktopFocus = null;
let standbyClockTimer, standbyBlankTimer;

function desktopButtons() {
  const layer = desktopGroup?.section || desktopGroups;
  return [...layer.querySelectorAll('.desktop-tile:not([hidden]):not(:disabled)')];
}

function tintDesktop(button) {
  const color = button && getComputedStyle(button).getPropertyValue('--tile-color').trim();
  if (color) desktopHome.style.setProperty('--desktop-focus-color',color);
  else desktopHome.style.removeProperty('--desktop-focus-color');
}

function centerDesktopTile(tile) {
  const track = tile.closest('.desktop-carousel-track');
  if (!track || track.scrollWidth <= track.clientWidth) return;
  const left = tile.offsetLeft + (tile.offsetWidth - track.clientWidth) / 2;
  track.scrollTo({left:Math.max(0,Math.min(left,track.scrollWidth-track.clientWidth))});
}

function setupDesktopCarousel(track) {
  const frame = document.createElement('div');
  frame.className = 'desktop-carousel';
  track.before(frame);
  frame.append(track);
  track.classList.add('desktop-carousel-track');
  const controls = [-1,1].map(direction => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'desktop-carousel-arrow';
    button.dataset.direction = direction < 0 ? 'previous' : 'next';
    button.textContent = direction < 0 ? '‹' : '›';
    button.setAttribute('aria-label',direction < 0 ? 'Item anterior' : 'Próximo item');
    button.tabIndex = -1;
    button.hidden = true;
    button.onpointerdown = event => event.preventDefault();
    button.onclick = () => {
      const tiles = desktopButtons();
      const current = tiles.indexOf(desktopFocus);
      focusDesktopLauncher(tiles[Math.max(0,Math.min(current + direction,tiles.length-1))]);
    };
    frame.append(button);
    return button;
  });
  const update = () => {
    const tiles = [...track.querySelectorAll('.desktop-tile:not([hidden]):not(:disabled)')];
    if (track.clientWidth && tiles.length) {
      let minWidth = 0;
      for (const tile of tiles) {
        const label = tile.querySelector('.desktop-tile-label');
        if (!label) continue;
        const style = getComputedStyle(tile);
        const padding = parseFloat(style.paddingLeft) + parseFloat(style.paddingRight);
        minWidth = Math.max(minWidth,label.offsetWidth + padding + 2);
      }
      const width = Math.ceil(minWidth) + 'px';
      if (track.style.getPropertyValue('--desktop-title-width') !== width) {
        track.style.setProperty('--desktop-title-width',width);
      }
    }
    const overflow = track.clientWidth > 0 && track.scrollWidth > track.clientWidth + 2;
    for (const button of controls) button.hidden = !overflow;
    const active = tiles.indexOf(desktopFocus);
    controls[0].disabled = active <= 0;
    controls[1].disabled = active === tiles.length - 1;
  };
  desktopCarousels.set(track,{frame,update});
  if ('ResizeObserver' in window) new ResizeObserver(update).observe(track);
}

function focusDesktopLauncher(button = desktopFocus) {
  if (!desktopHome.getClientRects().length || desktopHome.inert || desktopStandby.open) return;
  const buttons = desktopButtons();
  const target = buttons.includes(button) ? button : buttons[0];
  if (!target) return;
  target.focus({preventScroll:true});
  centerDesktopTile(target);
}

function showDesktopGroup(group) {
  const previous = desktopGroup;
  desktopGroup = group;
  desktopCarousels.get(desktopGroups).frame.inert = Boolean(group);
  desktopHome.toggleAttribute('data-desktop-overlay',Boolean(group));
  desktopBack.hidden = !group;
  for (const entry of desktopSections.values()) entry.section.classList.toggle('desktop-group-active',entry === group);
  desktopFocus = null;
  focusDesktopLauncher(previous && !group ? previous.button : undefined);
  if (group?.section.dataset.appGroup === 'Multimídia') refreshVideoDesktopShortcuts();
}

function refreshDesktopGroups() {
  for (const {section,button} of desktopSections.values()) {
    button.hidden = section.hidden || !section.querySelector('.desktop-tile:not([hidden])');
  }
  if (desktopGroup?.button.hidden) showDesktopGroup(null);
  const buttons = desktopButtons();
  if (!buttons.includes(desktopFocus)) desktopFocus = buttons[0] || null;
  tintDesktop(desktopFocus);
  for (const button of buttons) button.tabIndex = button === desktopFocus ? 0 : -1;
  for (const {update} of desktopCarousels.values()) update();
}

for (const section of desktopHome.querySelectorAll('[data-app-group]')) {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'desktop-tile';
  button.setAttribute('aria-controls',section.id || (section.id = section.querySelector('h2').id + 'Group'));
  const icon = document.createElement('span');
  icon.className = 'desktop-icon desktop-icon-group';
  icon.setAttribute('aria-hidden','true');
  icon.textContent = {Sistemas:'⚙︎','Acessórios':'▦',Multimídia:'▶','Jogos e Emuladores':'🎮',Office:'▤','Aplicativos WEB':'◎'}[section.dataset.appGroup] || '◇';
  button.append(icon,section.dataset.appGroup);
  const entry = {section,button};
  desktopSections.set(section.dataset.appGroup,entry);
  button.onclick = () => showDesktopGroup(entry);
  desktopGroups.insertBefore(button,desktopStandbyButton);
}

function formatDesktopTile(tile) {
  const text = document.createElement('span');
  text.className = 'desktop-tile-label';
  for (const node of [...tile.childNodes]) if (node.nodeType === Node.TEXT_NODE) text.append(node);
  tile.append(text);
}
for (const tile of desktopHome.querySelectorAll('.desktop-tile')) formatDesktopTile(tile);
for (const track of desktopHome.querySelectorAll('.desktop-launch-strip,.desktop-grid')) setupDesktopCarousel(track);
refreshDesktopGroups();
desktopBack.onclick = () => showDesktopGroup(null);
desktopHome.addEventListener('focusin',event => {
  const tile = event.target.closest('.desktop-tile');
  if (!tile) return;
  desktopFocus = tile;
  tintDesktop(tile);
  for (const button of desktopButtons()) button.tabIndex = button === tile ? 0 : -1;
  centerDesktopTile(tile);
  desktopCarousels.get(tile.closest('.desktop-carousel-track'))?.update();
});

desktopHome.addEventListener('pointerover',event => {
  const tile = event.target.closest('.desktop-tile');
  if (tile && event.pointerType === 'mouse' && desktopButtons().includes(tile)) tintDesktop(tile);
});
desktopHome.addEventListener('pointerout',event => {
  const tile = event.target.closest('.desktop-tile');
  if (tile && !tile.contains(event.relatedTarget)) tintDesktop(desktopFocus);
});

function navigateDesktopKey(event) {
  if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || desktopHome.inert || desktopStandby.open) return;
  const buttons = desktopButtons();
  const index = buttons.indexOf(document.activeElement);
  const {key} = event;
  if (['ArrowLeft','ArrowRight','Home','End'].includes(key)) {
    event.preventDefault();
    const next = key === 'Home' ? 0 : key === 'End' ? buttons.length-1 :
      index < 0 ? Math.max(0,buttons.indexOf(desktopFocus)) : Math.max(0,Math.min(buttons.length-1,index+(key === 'ArrowRight' ? 1 : -1)));
    focusDesktopLauncher(buttons[next]);
  } else if (desktopGroup && ['Escape','Backspace','BrowserBack','GoBack','Back','NavigateBackward'].includes(key)) {
    event.preventDefault();
    if (!event.repeat) showDesktopGroup(null);
  } else if (['OK','Select','Accept'].includes(key) || (key === 'Enter' && event.repeat)) {
    event.preventDefault();
    if (!event.repeat) document.activeElement?.closest('button')?.click();
  }
}
desktopHome.addEventListener('keydown',navigateDesktopKey);

desktopStandbyButton.onclick = () => {
  if (desktopStandby.open) return;
  const clock = desktopStandby.querySelector('time');
  const format = new Intl.DateTimeFormat('pt-BR',{hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
  const update = () => { clock.textContent = format.format(new Date()); };
  clock.hidden = false;
  update();
  desktopStandby.showModal();
  standbyClockTimer = setInterval(update,1000);
  standbyBlankTimer = setTimeout(() => {
    clearInterval(standbyClockTimer);
    clock.hidden = true;
  },600000);
};

function wakeDesktop(event) {
  if (!desktopStandby.open) return;
  if (event.cancelable) event.preventDefault();
  event.stopImmediatePropagation();
  desktopStandby.close();
}
for (const event of ['keydown','pointermove','pointerdown','wheel']) {
  desktopStandby.addEventListener(event,wakeDesktop);
}
desktopStandby.oncancel = wakeDesktop;
desktopStandby.onclose = () => {
  clearInterval(standbyClockTimer);
  clearTimeout(standbyBlankTimer);
  focusDesktopLauncher(desktopStandbyButton);
};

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
    tile.hidden = !appAvailable(tile.dataset.desktopApp) || tile.dataset.categoryAvailable === 'false' || (tile.hasAttribute('data-admin-launch') && !state.isAdmin);
  }
  refreshDesktopGroups();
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
  default:'PHPDesktopAiR', 'mercado-livre':'Mercado Livre', shopee:'Shopee', amazon:'Amazon',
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
  refreshDesktopGroups();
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
  form.ondblclick = event => {
    if (submit.disabled) return;
    const option = event.target.closest('.interface-theme-option');
    if (!option || !form.contains(option)) return;
    const radio = option.querySelector('input[type=radio]');
    if (!radio) return;
    radio.checked = true;
    updatePreview();
    form.requestSubmit();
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

let wallpaperRequest = 0;
let wallpaperTimer;

async function refreshDesktopWallpapers() {
  const request = ++wallpaperRequest;
  clearInterval(wallpaperTimer);
  let settings;
  try {
    settings = await api('desktopWallpaperPublic');
  } catch {
    return;
  }
  if (request !== wallpaperRequest) return;
  const login = document.getElementById('loginView');
  const surfaces = [[login,settings.login],[desktopHome,settings.desktop]];
  for (const [surface] of surfaces) surface.style.removeProperty('--rotating-wallpaper');
  const images = Array.isArray(settings.images) ? settings.images.slice() : [];
  let previous;
  let loading = false;
  function rotate() {
    if (loading || (document.hidden && previous) || !images.length) return;
    const choices = images.length > 1 ? images.filter(name => name !== previous) : images;
    previous = choices[Math.floor(Math.random() * choices.length)];
    const name = previous;
    const url = new URL(API,document.baseURI);
    url.search = new URLSearchParams({action:'desktopWallpaperImage',name});
    const image = new Image();
    loading = true;
    image.onload = () => {
      loading = false;
      if (request !== wallpaperRequest || name !== previous) return;
      for (const [surface,enabled] of surfaces) {
        if (enabled) surface.style.setProperty('--rotating-wallpaper','url("' + url + '")');
      }
    };
    image.onerror = () => {
      loading = false;
      if (request !== wallpaperRequest) return;
      const failed = images.indexOf(name);
      if (failed !== -1) images.splice(failed,1);
      previous = undefined;
      rotate();
    };
    image.src = url;
  }
  rotate();
  if (images.length > 1 && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
    wallpaperTimer = setInterval(rotate,settings.interval * 1000);
  }
}

async function renderWallpaperSettings(host) {
  host.className = 'admin-card admin-group-editor';
  host.innerHTML = `<p>Coloque imagens PNG, JPEG ou WebP de até 8 MiB em <code>data/wallpapers</code>. Use somente imagens que possam aparecer na tela de login antes da autenticação.</p>
    <form>
      <label>Subpasta em data/wallpapers <input name="folder" maxlength="160" placeholder="Pasta principal"></label>
      <label>Intervalo em segundos <input name="interval" type="number" min="5" max="3600" required></label>
      <label><input name="login" type="checkbox"> Alternar imagens no login</label>
      <label><input name="desktop" type="checkbox"> Alternar imagens no desktop</label>
      <button class="btn primary" type="submit" disabled>Salvar fundos</button>
    </form>
    <p role="status" data-wallpaper-report></p>
    <p role="status" data-wallpaper-feedback></p>`;
  const form = host.querySelector('form');
  const button = form.querySelector('button');
  const report = host.querySelector('[data-wallpaper-report]');
  const status = host.querySelector('[data-wallpaper-feedback]');
  function display(settings, scan) {
    const location = 'data/wallpapers' + (settings.folder ? '/' + settings.folder : '');
    if (!scan.available) {
      report.textContent = 'Pasta indisponível: ' + location + '. Confira se existe e se o PHP tem permissão de leitura.';
      return;
    }
    const ignored = scan.skipped ? ' · ' + scan.skipped + ' arquivo(s) fora dos formatos ou limites aceitos' : '';
    report.textContent = location + ' · ' + scan.count + ' imagem(ns) válida(s)' + ignored;
    if (!settings.login && !settings.desktop) report.textContent += ' · Rotação desativada nas duas telas';
    else if (settings.desktop && desktopHome.dataset.background === 'custom') report.textContent += ' · A imagem pessoal tem prioridade no desktop';
  }
  try {
    const {settings,status:scan} = await api('desktopWallpaperSettings');
    display(settings,scan);
    const {folder,interval,login,desktop} = form.elements;
    folder.value = settings.folder;
    interval.value = settings.interval;
    login.checked = settings.login;
    desktop.checked = settings.desktop;
    button.disabled = false;
    form.onsubmit = async event => {
      event.preventDefault();
      button.disabled = true;
      try {
        const saved = await api('desktopWallpaperSettings',{method:'POST',data:{
          folder:folder.value.trim(), interval:interval.valueAsNumber, login:login.checked, desktop:desktop.checked
        }});
        display(saved.settings,saved.status);
        status.textContent = 'Fundos atualizados.';
        refreshDesktopWallpapers();
      } catch (error) {
        status.textContent = error.message;
      } finally {
        button.disabled = false;
      }
    };
  } catch (error) {
    status.textContent = error.message;
  }
}

function isPlayerBackKey(key) {
  return ['Escape','Backspace','BrowserBack','GoBack','Back','NavigateBackward'].includes(key);
}

function navigatePlayerControls(root,event) {
  const {key,target} = event;
  if (!(target instanceof HTMLElement) || !root.contains(target)) return false;
  if (['Select','Accept','OK'].includes(key)) {
    if (!target.matches('button, a[href], summary, input[type="checkbox"], input[type="radio"]')) return false;
    event.preventDefault();
    if (!event.repeat) target.click();
    return true;
  }
  const directions = {ArrowLeft:[-1,0],ArrowRight:[1,0],ArrowUp:[0,-1],ArrowDown:[0,1]};
  if (!Object.hasOwn(directions,key) || target.matches('input, textarea, select, [contenteditable]')) return false;
  const [dx,dy] = directions[key];
  const rect = target.getBoundingClientRect();
  let best, distance = Infinity;
  for (const node of root.querySelectorAll('button:not(:disabled), a[href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), summary')) {
    if (node === target || node.tabIndex < 0 || node.closest('[hidden],[inert]') || !node.getClientRects().length) continue;
    const next = node.getBoundingClientRect();
    const x = (next.left + next.right - rect.left - rect.right) / 2;
    const y = (next.top + next.bottom - rect.top - rect.bottom) / 2;
    const forward = x*dx + y*dy;
    const score = forward + Math.abs(x*dy + y*dx)*3;
    if (forward > 1 && score < distance) { distance = score; best = node; }
  }
  if (!best) return false;
  event.preventDefault();
  best.focus();
  return true;
}
