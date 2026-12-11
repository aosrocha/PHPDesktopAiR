'use strict';

const params = new URLSearchParams(location.hash.slice(1));
const file = params.get('file');
const core = params.get('core');
const folder = params.get('folder');
const firmware = params.get('firmware');
const status = document.querySelector('#game-status');
const runtimePaths = ['../emulatorjs/data/', '../emulatorjs/', '../emulatorj/data/', '../emulatorj/'];

async function locateRuntime() {
  const diagnostics = [];
  for (const path of runtimePaths) {
    const runtime = new URL(path, location.href);
    try {
      const version = await fetch(new URL('version.json', runtime), {cache:'no-cache'});
      if (!version.ok) {
        diagnostics.push(runtime.pathname + ' (HTTP ' + version.status + ')');
        continue;
      }
      const metadata = await version.json().catch(() => null);
      if (typeof metadata?.version !== 'string' && typeof metadata?.current_version !== 'number') {
        diagnostics.push(runtime.pathname + ' (version.json inválido)');
        continue;
      }
      const loader = await fetch(new URL('loader.js', runtime), {method:'HEAD', cache:'no-cache'});
      if (loader.ok && !loader.headers.get('Content-Type')?.includes('text/html')) return runtime;
      diagnostics.push(runtime.pathname + ' (loader.js indisponível)');
    } catch {
      diagnostics.push(runtime.pathname + ' (falha de conexão)');
    }
  }
  throw new Error('EmulatorJS indisponível. Confira onde estão loader.js e version.json. Caminhos testados: ' + diagnostics.join(', '));
}
const notify = message => {
  if (parent !== window) parent.postMessage(message, location.origin);
  else window.close();
};
const close = document.querySelector('.games-player-back');
close.hidden = parent !== window;
close.onclick = () => notify('pfm-games-exit');

window.addEventListener('keydown', event => {
  if (event.ctrlKey || event.altKey || event.metaKey) return;
  const home = ['Home','BrowserHome','GoHome','Start'].includes(event.key);
  const editing = event.target instanceof Element && event.target.closest('input,textarea,[contenteditable=true]');
  const back = ['Escape','BrowserBack','GoBack','Back','NavigateBackward'].includes(event.key) ||
    (!editing && event.key === 'Backspace');
  if (!home && !back) return;
  event.preventDefault();
  event.stopImmediatePropagation();
  if (event.repeat) return;
  if (back && document.fullscreenElement) {
    document.exitFullscreen().catch(() => {});
    return;
  }
  notify(home ? 'pfm-games-home' : 'pfm-games-back');
}, true);

let desktopPaused = false;
window.addEventListener('message', event => {
  if (event.origin !== location.origin || event.source !== parent ||
      !['pfm-games-pause','pfm-games-resume'].includes(event.data)) return;
  desktopPaused = event.data === 'pfm-games-pause';
  if (desktopPaused && window.EJS_emulator?.started) window.EJS_emulator.pause?.();
});

async function loadGameFile(action, name) {
  const url = new URL('../../api/index.php', location.href);
  url.search = new URLSearchParams({action, folder, file:name});
  const response = await fetch(url, {cache:'no-store'});
  if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/octet-stream')) {
    const label = action === 'gamesBios' ? 'a BIOS' : 'a ROM';
    throw new Error('Não foi possível carregar ' + label + '. Confira o arquivo e o acesso à biblioteca.');
  }
  return new File([await response.blob()], name);
}

async function setup() {
  if (!file || !folder || !/^[a-zA-Z0-9_]+$/.test(core || '')) {
    throw new Error('Abra o jogo pela biblioteca.');
  }
  const threads = core === 'psp' || core === 'dos';
  if (threads && !crossOriginIsolated) {
    throw new Error('Este console precisa de HTTPS e do player aberto em uma aba própria.');
  }
  const runtime = await locateRuntime();
  const loader = new URL('loader.js', runtime);
  const [rom, bios] = await Promise.all([
    loadGameFile('gamesRom', file),
    firmware ? loadGameFile('gamesBios', firmware) : undefined,
  ]);
  const gameId = Number(params.get('id'));
  const color = params.get('color') || '';
  Object.assign(window, {
    EJS_player:'#game',
    EJS_core:core,
    EJS_gameUrl:rom,
    EJS_biosUrl:bios,
    EJS_threads:threads,
    EJS_gameName:params.get('title') || file,
    EJS_gameID:Number.isInteger(gameId) ? gameId >>> 0 : 0,
    EJS_pathtodata:runtime.href,
    EJS_CacheLimit:0,
    EJS_color:/^#[a-f\d]{6}$/i.test(color) ? color : '#2563eb',
    EJS_startOnLoaded:true,
    EJS_askBeforeExit:false,
    EJS_ready:() => { status.hidden = true; },
    EJS_onGameStart:() => { if (desktopPaused) window.EJS_emulator?.pause?.(); },
    EJS_onExit:() => notify('pfm-games-exit'),
  });
  const script = document.createElement('script');
  script.src = loader.href;
  script.onerror = () => { status.textContent = 'Falha ao carregar o motor EmulatorJS.'; };
  document.head.append(script);
}
setup().catch(error => { status.textContent = error.message; });
