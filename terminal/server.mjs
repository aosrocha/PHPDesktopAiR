import {readFileSync} from 'node:fs';
import {createServer} from 'node:http';
import {createPublicKey} from 'node:crypto';
import {isIP} from 'node:net';
import {homedir} from 'node:os';
import {join} from 'node:path';
import * as pty from 'node-pty';
import {WebSocket,WebSocketServer} from 'ws';
import {terminalClaims,terminalSize} from './protocol.mjs';

const read = filename => readFileSync(new URL('../config/' + filename,import.meta.url),'utf8');
const config = JSON.parse(read('terminal.local.json'));
const port = config.port ?? 8771;
if (config.enabled !== true || !Number.isInteger(port) || port < 1024 || port > 65535 ||
    typeof config.origin !== 'string' || !/^(?:https:\/\/[a-zA-Z0-9.-]+|http:\/\/(?:localhost|127\.0\.0\.1))(?::\d{1,5})?$/.test(config.origin)) {
  throw new Error('Confira enabled, origin e port na configuração do terminal.');
}
if (typeof process.getuid === 'function' && process.getuid() === 0) throw new Error('Execute o terminal com uma conta de serviço sem privilégios de root.');
const keyFile = config.publicKey ?? 'terminal-public.pem';
if (!/^[a-zA-Z0-9_-]+\.pem$/.test(keyFile)) throw new Error('Nome de chave pública inválido.');
const publicKey = createPublicKey(read(keyFile));
if (publicKey.asymmetricKeyType !== 'rsa' || publicKey.asymmetricKeyDetails.modulusLength < 2048) {
  throw new Error('Use uma chave RSA de pelo menos 2048 bits.');
}

const targets = new Map();
const windows = process.platform === 'win32';
if (config.enableLocal === true) {
  targets.set('local',windows ? {
    file:process.env.ComSpec || join(process.env.SystemRoot || 'C:\\Windows','System32','cmd.exe'),args:['/d']
  } : {file:'/bin/sh',args:[]});
}
for (const [id,target] of Object.entries(config.sshTargets ?? {})) {
  if (id === 'local' || !/^[a-zA-Z0-9_-]{1,32}$/.test(id) || !target || typeof target.label !== 'string' ||
      typeof target.host !== 'string' || !(isIP(target.host) || /^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/.test(target.host)) ||
      typeof target.user !== 'string' || !/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,63}$/.test(target.user) ||
      !Number.isInteger(target.port) || target.port < 1 || target.port > 65535) {
    throw new Error('Destino SSH inválido: ' + id);
  }
  targets.set(id,{file:windows ? 'ssh.exe' : 'ssh',args:[
    '-tt','-a','-o','StrictHostKeyChecking=yes','-o','ClearAllForwardings=yes',
    '-o','ConnectTimeout=15','-l',target.user,'-p',String(target.port),target.host
  ]});
}
if (!targets.size) throw new Error('Habilite pelo menos um destino.');

const environment = {};
for (const name of ['PATH','HOME','LANG','LC_ALL','USER','LOGNAME','SHELL','TERM','COMSPEC','ComSpec','SystemRoot',
  'SystemDrive','TEMP','TMP','USERPROFILE','USERNAME','HOMEDRIVE','HOMEPATH','APPDATA','LOCALAPPDATA','PATHEXT','SSH_AUTH_SOCK']) {
  if (process.env[name] !== undefined) environment[name] = process.env[name];
}
environment.TERM = 'xterm-256color';

const server = createServer((request,response) => response.writeHead(404).end());
const sockets = new WebSocketServer({noServer:true,maxPayload:65536,perMessageDeflate:false});
const redeemed = new Map();
const sessions = new Set();
const sessionLimit = 3;
const idleLimit = 15*60*1000;
const leaseLimit = 75*1000;
const send = (socket,message) => {
  if (socket.readyState !== WebSocket.OPEN) return;
  if (socket.bufferedAmount > 1024*1024) { socket.terminate(); return; }
  socket.send(JSON.stringify(message));
};

server.on('upgrade',(request,socket,head) => {
  if (request.url !== '/terminal/' || request.headers.origin !== config.origin || sockets.clients.size >= 12) {
    socket.write('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
    socket.destroy();
    return;
  }
  sockets.handleUpgrade(request,socket,head,client => sockets.emit('connection',client));
});

sockets.on('connection',socket => {
  let session;
  let alive = true;
  let ended = false;
  const deadline = setTimeout(() => socket.terminate(),5000);
  const tick = setInterval(() => {
    if (session && (Date.now() > session.until*1000 || Date.now()-session.inputAt > idleLimit || Date.now()-session.leaseAt > leaseLimit)) {
      finish('Sessão encerrada por tempo limite ou perda da autorização.');
      return;
    }
    if (!alive) { socket.terminate(); return; }
    alive = false;
    socket.ping();
  },10000);
  socket.on('pong',() => { alive = true; });

  function finish(message) {
    send(socket,{type:'status',message});
    socket.close(1000);
    cleanup();
  }

  function cleanup() {
    if (ended) return;
    ended = true;
    clearInterval(tick);
    clearTimeout(deadline);
    if (session) {
      sessions.delete(session.grant);
      console.info('Terminal encerrado',session.user,session.target);
      try { session.shell?.kill(); } catch {}
    }
  }

  socket.on('close',cleanup);
  socket.on('error',() => { cleanup(); socket.terminate(); });
  socket.on('message',(raw,binary) => {
    if (ended || binary) { socket.terminate(); return; }
    try {
      const message = JSON.parse(raw.toString('utf8'));
      if (!session) {
        const claims = message?.type === 'start' ? terminalClaims(message.ticket,publicKey,config.origin,'start') : null;
        const target = claims ? targets.get(claims.target) : null;
        const size = message && terminalSize(message);
        if (!claims || !target || !size || redeemed.has(claims.grant) || sessions.size >= sessionLimit) {
          finish('Sessão inválida, expirada ou limite de terminais atingido.');
          return;
        }
        clearTimeout(deadline);
        redeemed.set(claims.grant,claims.until);
        sessions.add(claims.grant);
        session = {...claims,leaseAt:Date.now(),inputAt:Date.now(),shell:null};
        session.shell = pty.spawn(target.file,target.args,{...size,name:'xterm-256color',cwd:homedir(),env:environment});
        session.shell.onData(data => send(socket,{type:'output',data}));
        session.shell.onExit(() => finish('Processo encerrado.'));
        console.info('Terminal iniciado',claims.user,claims.target);
        send(socket,{type:'ready'});
        return;
      }
      if (message?.type === 'renew') {
        const claims = terminalClaims(message.ticket,publicKey,config.origin,'renew');
        if (!claims || claims.grant !== session.grant || claims.user !== session.user ||
            claims.target !== session.target || claims.until !== session.until) {
          finish('Autorização do terminal inválida.');
        } else session.leaseAt = Date.now();
      } else if (message?.type === 'input' && typeof message.data === 'string' && message.data.length <= 16384) {
        session.inputAt = Date.now();
        session.shell.write(message.data);
      } else if (message?.type === 'resize') {
        const size = terminalSize(message);
        if (size) session.shell.resize(size.cols,size.rows);
      }
    } catch {
      finish('Não foi possível iniciar ou manter o processo do terminal.');
    }
  });
});

setInterval(() => {
  const now = Math.floor(Date.now()/1000);
  for (const [grant,until] of redeemed) if (until <= now) redeemed.delete(grant);
},60000).unref();
server.listen(port,'127.0.0.1',() => console.info('Terminal disponível no proxy local, porta',port));
