const fileWindows = new Map();
const fileWindowLimit = 8;
const fileTasks = document.getElementById('fileTasks');
const fileWindowLayer = document.getElementById('fileWindowLayer');
let activeFileWindow = null;
let fileWindowBackground = [];

function hideFileWindow(windowState) {
  if (activeFileWindow !== windowState) return;
  if (document.fullscreenElement === windowState.panel) {
    document.exitFullscreen().catch(() => {});
  }
  windowState.onHide?.();
  windowState.panel.hidden = true;
  activeFileWindow = null;
  for (const element of fileWindowBackground) element.inert = false;
  fileWindowBackground = [];
}

function showFileWindow(windowState) {
  if (!$('#modal').classList.contains('hidden')) {
    toast('Feche a janela atual antes de restaurar outra janela.', true);
    return;
  }
  if (activeFileWindow === windowState) return;
  if (activeFileWindow) hideFileWindow(activeFileWindow);
  windowState.previousFocus = document.activeElement;
  activeFileWindow = windowState;
  fileWindowBackground = [...fileWindowLayer.parentElement.children].filter(element =>
    element !== fileWindowLayer && element.id !== 'toast' && !element.inert);
  for (const element of fileWindowBackground) element.inert = true;
  windowState.panel.hidden = false;
  windowState.panel.querySelector('[data-window-minimize]').focus();
}

function closeFileWindow(windowState) {
  if (windowState.saving) {
    toast('Aguarde o salvamento antes de fechar o documento.');
    return;
  }
  if (windowState.dirty && !confirm('Descartar as alterações neste documento?')) return;
  hideFileWindow(windowState);
  windowState.onClose?.();
  windowState.panel.remove();
  windowState.task.remove();
  fileWindows.delete(windowState.key);
  fileTasks.hidden = fileWindows.size === 0;
  if (windowState.previousFocus?.isConnected) windowState.previousFocus.focus({ preventScroll: true });
}

function confirmFileWindowLogout() {
  if ([...fileWindows.values()].some(entry => entry.saving)) {
    toast('Aguarde o salvamento dos documentos antes de sair.');
    return false;
  }
  return ![...fileWindows.values()].some(entry => entry.dirty) ||
    confirm('Sair e descartar as alterações nos documentos Office abertos?');
}

function syncFileFullscreen() {
  for (const entry of fileWindows.values()) {
    const button = entry.panel.querySelector('[data-window-fullscreen]');
    const full = document.fullscreenElement === entry.panel;
    button.setAttribute('aria-pressed', String(full));
    button.title = full ? 'Sair da tela cheia' : 'Tela cheia';
    button.setAttribute('aria-label', button.title);
  }
}
document.addEventListener('fullscreenchange', syncFileFullscreen);


function checkFileWindowLimit() {
  if (fileWindows.size >= fileWindowLimit) {
    throw new Error('Você já tem oito janelas abertas. Feche uma para abrir outro arquivo.');
  }
}

function registerFileWindow(key, item, panel) {
  checkFileWindowLimit();
  const task = document.createElement('button');
  task.type = 'button';
  task.className = 'btn office-task';
  task.title = `Restaurar ${item.name}`;
  task.innerHTML = `${fileIcon(item.name)}<span>${esc(item.name)}</span>`;
  const state = { key, panel, task, dirty: false, saving: false };
  panel.querySelector('[data-window-minimize]').onclick = () => {
    hideFileWindow(state);
    task.focus();
  };
  const fullscreen = panel.querySelector('[data-window-fullscreen]');
  fullscreen.disabled = !document.fullscreenEnabled;
  fullscreen.onclick = async () => {
    try {
      if (document.fullscreenElement === panel) await document.exitFullscreen();
      else await panel.requestFullscreen();
    } catch {
      toast('Não foi possível mudar para tela cheia.', true);
    }
  };
  panel.querySelector('[data-window-close]').onclick = () => closeFileWindow(state);
  task.onclick = () => showFileWindow(state);
  fileWindows.set(key, state);
  // Keep viewers at a fixed position in the DOM to preserve their state while minimized.
  fileWindowLayer.append(panel);
  fileTasks.append(task);
  fileTasks.hidden = false;
  showFileWindow(state);
  return state;
}
