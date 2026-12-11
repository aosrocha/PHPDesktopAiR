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
    const launches = [...section.querySelectorAll('button[data-desktop-app]')]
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

function setDesktopPermissions(blocked) {
  blockedDesktopApps = new Set(blocked || []);
  for (const tile of document.querySelectorAll('[data-desktop-app]')) {
    tile.hidden = !appAvailable(tile.dataset.desktopApp);
  }
  refreshAccountApps();
  for (const windowState of fileWindows.values()) {
    const allowed = appAvailable(windowApplication(windowState.key));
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
    const selectedTheme=Object.hasOwn(interfaceThemes,settings.colorTheme)?settings.colorTheme:'default';
    const colorOptions=Object.entries(interfaceThemes).map(([id,label])=>
      '<label class="interface-theme-option"><input type="radio" name="interfaceTheme" value="'+id+'"'+
      (id===selectedTheme?' checked':'')+'><span class="interface-theme-swatches" data-color-theme="'+id+
      '" aria-hidden="true"></span><span>'+label+'</span></label>').join('');
    openModal('Aparência',
      '<fieldset><legend>Tema de cores</legend><div class="interface-theme-list">'+colorOptions+'</div></fieldset>'+
      '<fieldset class="desktop-theme-list"><legend>Pano de fundo</legend>' + options + '</fieldset>' +
      '<label for="desktopWallpaper">Imagem PNG, JPEG ou WebP de até 1 MiB</label>' +
      '<input type="file" id="desktopWallpaper" accept="image/png,image/jpeg,image/webp">' +
      '<label for="desktopDensity">Tamanho dos atalhos</label><select id="desktopDensity">' +
      '<option value="comfortable">Confortável</option><option value="compact">Compacto</option></select>' +
      '<label><input type="checkbox" id="desktopShowCreate"> Mostrar atalhos de criação</label>',
      async () => {
        const submit = $('#modalOk');
        submit.disabled = true;
        try {
          const background = $('#modalBody input[name="desktopBackground"]:checked').value;
          const colorTheme=$('#modalBody input[name="interfaceTheme"]:checked').value;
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
          const result = await api('desktopAppearance', { method:'POST', data:{ background,density,showCreate,wallpaper,colorTheme } });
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
