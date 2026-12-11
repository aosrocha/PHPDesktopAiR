import {cpSync, existsSync, mkdirSync, readFileSync, writeFileSync} from 'node:fs';
import {createHash,generateKeyPairSync} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {build} from 'esbuild';
import {homedir} from 'node:os';
import {dirname,isAbsolute,join} from 'node:path';

const url = path => new URL(path,import.meta.url);
const assets = url('../public/vendor/terminal/assets/');
mkdirSync(assets,{recursive:true});
for (const [source,target] of [
  ['@xterm/xterm/css/xterm.css','xterm.css'],
  ['@xterm/xterm/LICENSE','xterm.LICENSE'],
  ['@xterm/addon-fit/LICENSE','xterm-fit.LICENSE']
]) cpSync(url('node_modules/' + source),new URL(target,assets));

await build({
  entryPoints:[fileURLToPath(url('client.mjs'))],outfile:fileURLToPath(new URL('client.js',assets)),
  bundle:true,platform:'browser',format:'esm',minify:true,legalComments:'none'
});

const config = url('../config/terminal.local.json');
const creatingConfig = !existsSync(config);
const settings = JSON.parse(readFileSync(creatingConfig ? url('../config/terminal.example.json') : config,'utf8'));
const installId = createHash('sha256').update(fileURLToPath(url('../'))).digest('hex').slice(0,12);
const privateFile = creatingConfig ? join(homedir(),'.phpdesktopair',installId,'terminal-private.pem') : settings.privateKey;
const publicName = settings.publicKey ?? 'terminal-public.pem';
if (typeof privateFile !== 'string' || !isAbsolute(privateFile) || !/^[a-zA-Z0-9_-]+\.pem$/.test(publicName)) {
  throw new Error('Configure o caminho absoluto da chave privada e confira o nome da chave pública.');
}
const publicFile = url('../config/' + publicName);
const hasPrivate = existsSync(privateFile);
const hasPublic = existsSync(publicFile);
if (hasPrivate !== hasPublic) throw new Error('Restaure o par de chaves existente antes de rodar a preparação.');
if (!hasPrivate) {
  const {privateKey,publicKey} = generateKeyPairSync('rsa',{
    modulusLength:3072,
    privateKeyEncoding:{type:'pkcs8',format:'pem'},
    publicKeyEncoding:{type:'spki',format:'pem'}
  });
  mkdirSync(dirname(privateFile),{recursive:true,mode:0o700});
  writeFileSync(privateFile,privateKey,{mode:0o600,flag:'wx'});
  writeFileSync(publicFile,publicKey,{mode:0o644,flag:'wx'});
}
if (creatingConfig) {
  settings.privateKey = privateFile;
  writeFileSync(config,JSON.stringify(settings,null,2)+'\n',{mode:0o600,flag:'wx'});
}
process.stdout.write('Terminal preparado. Configure ' + fileURLToPath(config) + ' antes de habilitar.\n');
