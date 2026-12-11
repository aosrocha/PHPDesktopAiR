'use strict';

const terminalAssets = new URL('assets/',document.currentScript.src);
let terminalBundle;

function loadDesktopTerminal() {
  if (!terminalBundle) {
    const sheet = document.createElement('link');
    sheet.rel = 'stylesheet';
    sheet.href = new URL('xterm.css',terminalAssets);
    const style = new Promise((resolve,reject) => {
      sheet.onload = resolve;
      sheet.onerror = reject;
      document.head.append(sheet);
    });
    terminalBundle = Promise.all([import(new URL('client.js',terminalAssets).href),style])
      .then(([client]) => client).catch(() => {
        sheet.remove();
        terminalBundle = null;
        throw new Error('Os arquivos do xterm.js não estão instalados. Execute a preparação do terminal no servidor, conforme o README.');
      });
  }
  return terminalBundle;
}

function openDesktopTerminal() {
  if (!state.isAdmin || !appAvailable('terminal')) return;
  const key = 'app:terminal';
  if (fileWindows.has(key)) { showFileWindow(fileWindows.get(key)); return; }

  const panel = document.createElement('section');
  panel.hidden = true;
  panel.className = 'office-document native-app terminal-window';
  panel.setAttribute('role','dialog');
  panel.setAttribute('aria-label','Terminal');
  panel.innerHTML = `
    <header class="office-titlebar">
      <span class="office-brand"><span aria-hidden="true">›_</span><strong>Terminal</strong></span><span class="office-filename"></span>
      <button class="btn office-window-button" type="button" data-window-minimize aria-label="Minimizar">−</button>
      <button class="btn office-window-button office-expand" type="button" data-window-fullscreen aria-label="Tela cheia"><span></span></button>
      <button class="btn office-window-button office-close" type="button" data-window-close aria-label="Fechar">×</button>
    </header>
    <main class="terminal-main">
      <form class="terminal-connect">
        <label>Destino <select name="target" required></select></label>
        <label>Senha atual do administrador <input type="password" name="password" autocomplete="current-password" required></label>
        <button class="btn primary" type="submit" disabled>Conectar</button>
        <button class="btn" type="button" data-disconnect disabled>Desconectar</button>
      </form>
      <p data-status role="status">Consultando a configuração do terminal…</p>
      <div class="terminal-surface" data-surface></div>
    </main>`;
  const form = panel.querySelector('form');
  const destination = form.elements.target;
  const password = form.elements.password;
  const connect = form.querySelector('[type=submit]');
  const disconnect = form.querySelector('[data-disconnect]');
  const status = panel.querySelector('[data-status]');
  const surface = panel.querySelector('[data-surface]');
  const windowState = registerFileWindow(key,{name:'Terminal'},panel);

  let settings, terminal, fit, socket, renewalTimer, revision = 0, ready = false, closed = false;
  function size() {
    if (!terminal || panel.hidden) return {cols:80,rows:24};
    fit.fit();
    return {cols:terminal.cols,rows:terminal.rows};
  }
  const observer = new ResizeObserver(() => {
    if (!panel.hidden && terminal) size();
  });
  observer.observe(surface);

  function send(message,connection = socket) {
    if (!connection || connection.readyState !== WebSocket.OPEN) return;
    if (connection.bufferedAmount > 1024*1024) { connection.close(); return; }
    connection.send(JSON.stringify(message));
  }

  function reset(message) {
    revision++;
    ready = false;
    clearInterval(renewalTimer);
    if (socket) socket.close();
    socket = null;
    disconnect.disabled = true;
    connect.disabled = !settings?.available;
    password.disabled = destination.disabled = !settings?.available;
    status.textContent = message;
  }

  disconnect.onclick = () => { reset('Sessão desconectada.'); password.focus(); };
  windowState.onShow = () => { size(); if (ready) terminal.focus(); else if (settings?.available) password.focus(); };
  windowState.onClose = () => {
    closed = true;
    reset('');
    observer.disconnect();
    terminal?.dispose();
  };

  api('terminalConfig').then(async data => {
    if (closed) return;
    if (!data.enabled) {
      status.textContent = 'Terminal desativado. Habilite o serviço no servidor conforme o README.';
      return;
    }
    const targets = Object.entries(data.targets || {});
    if (!targets.length) { status.textContent = 'Nenhum destino habilitado no servidor.'; return; }
    const {Terminal,FitAddon} = await loadDesktopTerminal();
    if (closed) return;
    terminal = new Terminal({
      cursorBlink:true,scrollback:3000,fontSize:15,
      theme:{background:'#101827',foreground:'#eff5ff',cursor:'#8bc4ff',selectionBackground:'#35577b'},
      linkHandler:{activate(){}}
    });
    fit = new FitAddon();
    terminal.loadAddon(fit);
    terminal.open(surface);
    terminal.onData(data => {
      if (!ready) return;
      for (let offset=0; offset<data.length; offset+=12000) send({type:'input',data:data.slice(offset,offset+12000)});
    });
    terminal.onResize(({cols,rows}) => { if (ready) send({type:'resize',cols,rows}); });
    destination.replaceChildren(...targets.map(([value,label]) => new Option(label,value)));
    settings = {...data,available:true};
    reset('Escolha um destino e confirme sua senha.');
    size();
    if (!panel.hidden) password.focus();
  }).catch(error => { if (!closed) status.textContent = error.message; });

  form.onsubmit = async event => {
    event.preventDefault();
    if (!settings?.available || connect.disabled) return;
    const target = destination.value;
    const currentPassword = password.value;
    password.value = '';
    const request = ++revision;
    connect.disabled = password.disabled = destination.disabled = true;
    disconnect.disabled = false;
    status.textContent = 'Autenticando sessão…';
    try {
      const {ticket,grant} = await api('terminalTicket',{method:'POST',data:{target,password:currentPassword}});
      if (request !== revision || closed) return;
      const url = new URL(settings.socketPath,location.origin);
      if (url.origin !== location.origin) throw new Error('O proxy do terminal deve usar a mesma origem do aplicativo.');
      url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:';
      const connection = new WebSocket(url);
      socket = connection;
      terminal.reset();
      connection.onopen = () => { if (request === revision) send({type:'start',ticket,...size()},connection); };
      connection.onmessage = event => {
        if (request !== revision || closed) return;
        let message;
        try { message = JSON.parse(event.data); } catch { connection.close(); return; }
        if (message.type === 'output' && typeof message.data === 'string') terminal.write(message.data);
        if (message.type === 'status') status.textContent = String(message.message);
        if (message.type === 'ready') {
          if (ready) return;
          ready = true;
          status.textContent = 'Sessão conectada.';
          if (!panel.hidden) terminal.focus();
          renewalTimer = setInterval(async () => {
            if (request !== revision || !ready) return;
            try {
              const lease = await api('terminalRenew',{method:'POST',data:{grant}});
              if (request === revision) send({type:'renew',ticket:lease.ticket},connection);
            } catch {
              if (request === revision) reset('Autorização encerrada. Conecte novamente.');
            }
          },40000);
        }
      };
      connection.onerror = () => {
        if (request === revision) status.textContent = 'Falha no WebSocket. Confira o proxy e o serviço do terminal.';
      };
      connection.onclose = () => {
        if (request === revision) {
          reset(ready && status.textContent === 'Sessão conectada.' ? 'Sessão encerrada.' :
            status.textContent === 'Autenticando sessão…' ? 'O serviço do terminal encerrou a conexão.' : status.textContent);
        }
      };
    } catch (error) {
      if (request === revision) reset(error.message);
    }
  };
}

document.querySelector('[data-open-terminal]').onclick = () => {
  try { openDesktopTerminal(); }
  catch (error) { toast(error.message,true); }
};
