const fileWindows = new Map();
const fileWindowLimit = 8;
const fileTasks = document.getElementById('fileTasks');
const desktopDock = document.getElementById('desktopDock');
const fileWindowLayer = document.getElementById('fileWindowLayer');
let activeFileWindow = null;
let fileWindowBackground = [];

// Apps with remote navigation opt in on their window state.
document.addEventListener('keydown',event => {
  if (!activeFileWindow?.remoteHome || event.defaultPrevented || event.isComposing ||
      event.altKey || event.ctrlKey || event.metaKey ||
      !['Home','BrowserHome','GoHome','Start'].includes(event.key) ||
      !document.querySelector('#modal').classList.contains('hidden')) return;
  event.preventDefault();
  event.stopImmediatePropagation();
  if (event.repeat) return;
  const entry = activeFileWindow;
  if (document.fullscreenElement && entry.panel.contains(document.fullscreenElement)) {
    document.exitFullscreen().catch(() => {});
  }
  hideFileWindow(entry);
  showDesktopGroup(null);
},true);

function hideFileWindow(windowState) {
  if (activeFileWindow !== windowState) return;
  windowState.onHide?.();
  windowState.panel.hidden = true;
  activeFileWindow = null;
  for (const element of fileWindowBackground) element.inert = false;
  fileWindowBackground = [];
}

function showFileWindow(windowState) {
  if (!appAvailable(windowApplication(windowState.key))) return false;
  if (!$('#modal').classList.contains('hidden') && !$('#modal').classList.contains('admin-inline-editor')) {
    toast('Feche a janela atual antes de restaurar outra janela.', true);
    return false;
  }
  if (activeFileWindow === windowState) return true;
  if (activeFileWindow) hideFileWindow(activeFileWindow);
  windowState.previousFocus = document.activeElement;
  activeFileWindow = windowState;
  fileWindowBackground = [...fileWindowLayer.parentElement.children].filter(element =>
    element !== fileWindowLayer && element !== closeFileDialog &&
    !['officeDestinationDialog','toast','desktopDock','modal'].includes(element.id) &&
    !element.classList.contains('item-context-menu') && !element.inert);
  for (const element of fileWindowBackground) element.inert = true;
  windowState.panel.hidden = false;
  if (windowState.onShow) windowState.onShow();
  else windowState.panel.querySelector('[data-window-minimize]').focus();
  return true;
}

function removeFileWindow(windowState) {
  hideFileWindow(windowState);
  windowState.onClose?.();
  if (windowState.parking) windowState.parking.append(windowState.panel);
  else windowState.panel.remove();
  windowState.task.remove();
  fileWindows.delete(windowState.key);
  desktopDock.toggleAttribute('data-has-windows',fileWindows.size > 0);
  fileTasks.hidden = fileWindows.size === 0;
  if (windowState.previousFocus?.getClientRects().length && !windowState.previousFocus.closest('[inert]')) {
    windowState.previousFocus.focus({preventScroll:true});
  } else if (!activeFileWindow) focusDesktopLauncher();
}

const closeFileDialog = document.getElementById('closeFileDialog');
const fileTaskMenu = document.getElementById('fileTaskMenu');
let fileTaskAnchor = null;

function closeFileWindow(windowState) {
  if (windowState.saving || windowState.pendingSave) {
    toast('Aguarde o salvamento antes de fechar o documento.');
    return;
  }
  if (!windowState.dirty) {
    removeFileWindow(windowState);
    return;
  }
  if (closeFileDialog.open) return;

  closeFileDialog.querySelector('strong').textContent = windowState.name;
  const feedback = closeFileDialog.querySelector('[role="status"]');
  feedback.textContent = '';
  const buttons = [...closeFileDialog.querySelectorAll('button')];
  const focus = document.activeElement;
  function dismiss() {
    closeFileDialog.close();
    if (focus?.isConnected) focus.focus({ preventScroll: true });
  }
  closeFileDialog.oncancel = event => {
    event.preventDefault();
    if (!buttons[0].disabled) dismiss();
  };
  closeFileDialog.querySelector('[data-close-cancel]').onclick = dismiss;
  closeFileDialog.querySelector('[data-close-discard]').onclick = () => {
    dismiss();
    removeFileWindow(windowState);
  };
  for (const button of closeFileDialog.querySelectorAll('[data-close-save]')) {
    button.onclick = async () => {
      for (const action of buttons) action.disabled = true;
      feedback.textContent = 'Salvando…';
      try {
        await windowState.save(button.dataset.closeSave === 'copy');
        if (windowState.dirty) {
          feedback.textContent = 'Há alterações feitas durante a gravação. Salve novamente ou mantenha o documento aberto.';
        } else {
          dismiss();
          removeFileWindow(windowState);
        }
      } catch (error) {
        feedback.textContent = error.message;
      } finally {
        for (const action of buttons) action.disabled = false;
        if (closeFileDialog.open) button.focus();
      }
    };
  }
  closeFileDialog.showModal();
  closeFileDialog.querySelector('[data-close-cancel]').focus();
}

function dismissFileTaskMenu(restoreFocus = false) {
  fileTaskMenu.hidden = true;
  fileTaskAnchor?.setAttribute('aria-expanded', 'false');
  if (restoreFocus) fileTaskAnchor?.focus();
  fileTaskAnchor = null;
}

async function toggleDesktopFullscreen() {
  if (!document.fullscreenEnabled) {
    toast('O navegador não permite tela cheia nesta janela.', true);
    return;
  }
  try {
    if (document.fullscreenElement) await document.exitFullscreen();
    else await document.getElementById('appView').requestFullscreen();
  } catch {
    toast('Não foi possível mudar para tela cheia.', true);
  }
}

function toggleFileFullscreen(windowState) {
  if (showFileWindow(windowState)) return toggleDesktopFullscreen();
}

function openFileTaskMenu(windowState, x, y) {
  closeItemContextMenu();
  dismissFileTaskMenu();
  fileTaskAnchor = windowState.task;
  fileTaskAnchor.setAttribute('aria-expanded', 'true');
  fileTaskMenu.hidden = false;
  const items = [...fileTaskMenu.querySelectorAll('button')];
  const actions = [showFileWindow, toggleFileFullscreen, closeFileWindow];
  items[1].disabled = !document.fullscreenEnabled;
  items.forEach((button, index) => {
    button.onclick = () => {
      dismissFileTaskMenu(true);
      actions[index](windowState);
    };
  });
  const { width, height } = fileTaskMenu.getBoundingClientRect();
  const left = Math.max(8, Math.min(x, innerWidth - width - 8));
  const top = Math.max(8, Math.min(y - height, innerHeight - height - 8));
  fileTaskMenu.style.left = `${left}px`;
  fileTaskMenu.style.top = `${top}px`;
  items[0].focus();
}

fileTaskMenu.addEventListener('keydown', event => {
  if (event.key === 'Escape' || event.key === 'Tab') {
    if (event.key === 'Escape') event.preventDefault();
    dismissFileTaskMenu(true);
    return;
  }
  const items = [...fileTaskMenu.querySelectorAll('button:not(:disabled)')];
  const current = items.indexOf(document.activeElement);
  const targets = { ArrowDown: (current + 1) % items.length, ArrowUp: (current + items.length - 1) % items.length, Home: 0, End: items.length - 1 };
  if (Object.hasOwn(targets, event.key)) {
    event.preventDefault();
    items[targets[event.key]].focus();
  }
});
document.addEventListener('pointerdown', event => {
  if (!fileTaskMenu.hidden && !fileTaskMenu.contains(event.target)) dismissFileTaskMenu();
});
window.addEventListener('resize', () => dismissFileTaskMenu());

function confirmFileWindowLogout() {
  if ([...fileWindows.values()].some(entry => entry.saving || entry.pendingSave)) {
    toast('Aguarde o salvamento dos documentos antes de sair.');
    return false;
  }
  return ![...fileWindows.values()].some(entry => entry.dirty) ||
    confirm('Sair e descartar as alterações nos arquivos abertos?');
}

function syncFileFullscreen() {
  for (const entry of fileWindows.values()) {
    const button = entry.panel.querySelector('[data-window-fullscreen]');
    const full = document.fullscreenElement === document.getElementById('appView');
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
  const appGlyph = panel.querySelector('.office-titlebar .app-glyph');
  task.innerHTML = `${appGlyph ? '' : fileIcon(item.name)}<span>${esc(item.name)}</span>`;
  if (appGlyph) task.prepend(appGlyph.cloneNode(true));
  const state = { key, name: item.name, panel, task, dirty: false, saving: false };
  task.setAttribute('aria-haspopup', 'menu');
  task.setAttribute('aria-expanded', 'false');
  task.setAttribute('aria-keyshortcuts', 'Shift+F10 ContextMenu');
  task.oncontextmenu = event => {
    event.preventDefault();
    const rect = task.getBoundingClientRect();
    openFileTaskMenu(state, event.clientX || rect.left, event.clientY || rect.top);
  };
  task.onkeydown = event => {
    if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
      event.preventDefault();
      const rect = task.getBoundingClientRect();
      openFileTaskMenu(state, rect.left, rect.top);
    }
  };
  panel.querySelector('[data-window-minimize]').onclick = () => {
    hideFileWindow(state);
    (state.minimizedFocus ?? task).focus();
  };
  const fullscreen = panel.querySelector('[data-window-fullscreen]');
  fullscreen.disabled = !document.fullscreenEnabled;
  fullscreen.onclick = () => toggleFileFullscreen(state);
  panel.querySelector('[data-window-close]').onclick = () => closeFileWindow(state);
  task.onclick = () => showFileWindow(state);
  fileWindows.set(key, state);
  desktopDock.setAttribute('data-has-windows','');
  // Keep viewers at a fixed position in the DOM to preserve their state while minimized.
  fileWindowLayer.append(panel);
  fileTasks.append(task);
  fileTasks.hidden = false;
  showFileWindow(state);
  syncFileFullscreen();
  return state;
}
