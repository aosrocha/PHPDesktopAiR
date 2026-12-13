'use strict';

let webAppLoadRequest = 0;

function webAppIcon(app) {
  const holder = document.createElement('span');
  holder.className = 'desktop-icon desktop-mail web-app-icon';
  holder.setAttribute('aria-hidden','true');
  holder.textContent = '◎';
  const sources = [...new Set([app.icon,app.favicon].filter(Boolean))];
  if (sources.length) {
    const image = document.createElement('img');
    image.alt = '';
    image.referrerPolicy = 'no-referrer';
    image.onload = () => holder.replaceChildren(image);
    image.onerror = () => {
      if (sources.length) image.src = sources.shift();
      else holder.textContent = '◎';
    };
    image.src = sources.shift();
  }
  return holder;
}

async function refreshWebAppDesktop() {
  const revision = ++webAppLoadRequest;
  const host = document.querySelector('[data-web-app-launchers]');
  if (!appAvailable('web-apps')) {
    host.replaceChildren();
    refreshDesktopGroups();
    return;
  }
  try {
    const {apps} = await api('webAppsList');
    if (revision !== webAppLoadRequest || !appAvailable('web-apps')) return;
    host.replaceChildren(...apps.map(app => {
      const tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'desktop-tile';
      tile.dataset.desktopApp = 'web-apps';
      tile.title = app.description || app.name;
      tile.append(webAppIcon(app),app.name);
      formatDesktopTile(tile);
      tile.onclick = () => {
        try { openDesktopWebApp(app); }
        catch (error) { toast(error.message,true); }
      };
      return tile;
    }));
    refreshDesktopGroups();
  } catch {
    // The desktop also works when the catalog cannot be reached.
  }
}

function webAppLaunchExternally(url,mode,desktopProtocol) {
  if (mode === 'external') return true;
  if (mode === 'embedded') return false;
  const host = url.hostname.toLowerCase().replace(/\.$/,'');
  return host === 'web.whatsapp.com' || host === 'netflix.com' || host.endsWith('.netflix.com') ||
    (desktopProtocol === 'https:' && url.protocol === 'http:');
}

function openDesktopWebApp(app) {
  if (!appAvailable('web-apps')) return;
  const url = new URL(app.url);
  if (!['https:','http:'].includes(url.protocol) || url.username || url.password) throw new Error('Endereço web inválido.');
  if (webAppLaunchExternally(url,app.openMode,location.protocol)) {
    window.open(url.href,'_blank','noopener,noreferrer');
    return;
  }
  const key = 'app:web-apps:' + app.id;
  const existing = fileWindows.get(key);
  if (existing) {
    if (showFileWindow(existing)) existing.setWebApp(app);
    return;
  }

  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document native-app web-app-window';
  panel.setAttribute('role','dialog');
  panel.innerHTML = `
    <header class="office-titlebar">
      <span class="office-brand"><span data-web-icon></span><strong data-web-title></strong></span>
      <span class="office-filename"></span>
      <a class="btn" data-web-link target="_blank" rel="noopener noreferrer">Abrir no navegador ↗</a>
      <button type="button" class="btn office-window-button" data-window-minimize aria-label="Minimizar">−</button>
      <button type="button" class="btn office-window-button office-expand" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
      <button type="button" class="btn office-window-button office-close" data-window-close aria-label="Fechar">×</button>
    </header>
    <main class="web-app-surface">
      <p data-web-message hidden></p>
      <iframe sandbox="allow-scripts allow-forms allow-popups" referrerpolicy="no-referrer" allowfullscreen></iframe>
    </main>`;
  const frame = panel.querySelector('iframe');
  const link = panel.querySelector('[data-web-link]');
  const notice = panel.querySelector('[data-web-message]');
  const icon = panel.querySelector('[data-web-icon]');
  const windowState = registerFileWindow(key,{name:app.name},panel);
  let loadedUrl;
  windowState.setWebApp = current => {
    panel.setAttribute('aria-label',current.name);
    windowState.name = current.name;
    windowState.task.querySelector('span').textContent = current.name;
    windowState.task.title = 'Restaurar ' + current.name;
    panel.querySelector('[data-web-title]').textContent = current.name;
    panel.querySelector('.office-filename').textContent = new URL(current.url).hostname;
    icon.replaceChildren(webAppIcon(current));
    frame.title = current.name;
    link.href = current.url;
    if (loadedUrl === current.url) return;
    loadedUrl = current.url;
    const mixed = location.protocol === 'https:' && new URL(current.url).protocol === 'http:';
    frame.hidden = mixed;
    notice.hidden = !mixed;
    notice.textContent = mixed ? 'Este endereço usa HTTP. Use Abrir no navegador para acessá-lo.' : '';
    if (mixed) frame.removeAttribute('src');
    else frame.src = current.url;
  };
  windowState.setWebApp(app);
  windowState.onClose = () => frame.removeAttribute('src');
}

function readWebIconFile(file) {
  if (file.size > 256*1024 || !['image/png','image/jpeg','image/webp'].includes(file.type)) {
    throw new Error('Escolha um PNG, JPEG ou WebP de até 256 KiB.');
  }
  return new Promise((resolve,reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = () => reject(new Error('Não foi possível ler o ícone.'));
    reader.readAsDataURL(file);
  });
}

async function renderWebAppCatalog(host) {
  host.className = 'admin-card admin-group-editor web-app-admin';
  host.innerHTML = `
    <div class="web-app-admin-toolbar">
      <button class="btn" type="button" data-new-web-app>Novo aplicativo</button>
      <ul data-web-apps aria-label="Aplicativos cadastrados"></ul>
    </div>
    <form>
      <label>Endereço <input name="address" type="url" required maxlength="2048" placeholder="https://exemplo.com/"></label>
      <button class="btn" type="button" data-discover>Buscar dados do site</button>
      <label>Nome <input name="appName" maxlength="96" required></label>
      <label>Descrição <input name="description" maxlength="240"></label>
      <label>Modo de abertura <select name="openMode">
        <option value="auto">Automático</option><option value="embedded">Dentro do desktop</option><option value="external">No navegador</option>
      </select></label>
      <label>URL do ícone <input name="icon" type="url" maxlength="2048"></label>
      <label>Enviar ícone PNG, JPEG ou WebP <input name="image" type="file" accept="image/png,image/jpeg,image/webp"></label>
      <div data-icon-preview aria-label="Prévia do ícone"></div>
      <div class="web-app-admin-actions">
        <button class="btn primary" type="submit">Salvar aplicativo</button>
        <button class="btn danger" type="button" data-delete-web-app hidden>Remover</button>
      </div>
    </form>
    <p role="status"></p>`;
  const form = host.querySelector('form');
  const {address,appName,description,openMode,icon,image} = form.elements;
  const list = host.querySelector('[data-web-apps]');
  const discover = host.querySelector('[data-discover]');
  const remove = host.querySelector('[data-delete-web-app]');
  const preview = host.querySelector('[data-icon-preview]');
  const status = host.querySelector('[role=status]');
  let items = [], editing = '', fallback = '', uploaded = '', generation = 0, busy = false;

  function displayIcon() {
    preview.replaceChildren(webAppIcon({icon:uploaded || icon.value.trim(),favicon:fallback,openMode:openMode.value}));
  }

  function renderList() {
    list.replaceChildren(...items.map(app => {
      const li = document.createElement('li');
      const entry = document.createElement('button');
      entry.type = 'button';
      entry.className = 'btn';
      entry.append(webAppIcon(app),document.createTextNode(app.name));
      if (app.id === editing) entry.setAttribute('aria-current','true');
      entry.onclick = () => fill(app);
      li.append(entry);
      return li;
    }));
  }

  function fill(app = {}) {
    if (busy) return;
    generation++;
    editing = app.id || '';
    address.value = app.url || '';
    appName.value = app.name || '';
    description.value = app.description || '';
    openMode.value = app.openMode || 'auto';
    fallback = app.favicon || '';
    const previousIcon = app.icon || '';
    uploaded = previousIcon.startsWith('data:') ? previousIcon : '';
    icon.value = uploaded ? '' : previousIcon;
    image.value = '';
    remove.hidden = !editing;
    status.textContent = '';
    displayIcon();
    renderList();
    address.focus();
  }

  function sync(data) {
    items = data.apps;
    renderList();
    refreshWebAppDesktop();
  }

  host.querySelector('[data-new-web-app]').onclick = () => fill();
  address.oninput = () => { generation++; fallback = ''; };
  icon.oninput = () => { uploaded = ''; image.value = ''; displayIcon(); };
  image.onchange = async () => {
    const revision = ++generation;
    try {
      const selected = image.files[0] ? await readWebIconFile(image.files[0]) : '';
      if (revision !== generation) return;
      uploaded = selected;
      if (uploaded) icon.value = '';
      displayIcon();
    } catch (error) { if (revision === generation) status.textContent = error.message; }
  };
  discover.onclick = async () => {
    if (busy || !address.reportValidity()) return;
    const revision = ++generation;
    discover.disabled = true;
    status.textContent = 'Buscando informações do site…';
    try {
      const {suggestion} = await api('webAppsDiscover',{method:'POST',data:{url:address.value.trim()}});
      if (revision !== generation || busy) return;
      if (suggestion.source === 'manifest' || !appName.value.trim()) appName.value = suggestion.name;
      if (suggestion.description) description.value = suggestion.description;
      if (!uploaded && suggestion.icon) icon.value = suggestion.icon;
      fallback = suggestion.favicon;
      displayIcon();
      status.textContent = suggestion.notice || (suggestion.source === 'manifest' ?
        'Dados obtidos do manifesto. Confira antes de salvar.' : 'Dados da página carregados. Você pode completar o cadastro.');
    } catch (error) {
      if (revision === generation) status.textContent = error.message;
    } finally { discover.disabled = false; }
  };

  async function save(data,message) {
    if (busy) return;
    busy = true;
    generation++;
    const buttons = [...form.querySelectorAll('button')];
    buttons.forEach(button => { button.disabled = true; });
    try {
      sync(await api('webAppsAdmin',{method:'POST',data}));
    } catch (error) {
      status.textContent = error.message;
      return;
    } finally {
      busy = false;
      buttons.forEach(button => { button.disabled = false; });
    }
    fill();
    status.textContent = message;
  }

  form.onsubmit = event => {
    event.preventDefault();
    save({id:editing,url:address.value.trim(),name:appName.value.trim(),description:description.value.trim(),
      icon:uploaded || icon.value.trim(),favicon:fallback,openMode:openMode.value},'Aplicativo salvo.');
  };
  remove.onclick = () => {
    if (editing && confirm('Remover este aplicativo do desktop?')) save({mode:'delete',id:editing},'Aplicativo removido.');
  };
  try {
    items = (await api('webAppsAdmin')).apps;
    renderList();
    displayIcon();
  } catch (error) { status.textContent = error.message; }
}
