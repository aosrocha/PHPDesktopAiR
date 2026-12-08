import { cpSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const [, , source, destination] = process.argv;
if (!source || !destination) {
  throw new Error('Uso: node scripts/empacotar-minipaint.mjs <miniPaint v4.15.0> <destino>');
}

const target = resolve(destination);
mkdirSync(resolve(target, 'dist'), { recursive: true });
for (const entry of ['index.html', 'MIT-LICENSE.txt', 'images', 'dist/bundle.js.LICENSE.txt']) {
  cpSync(resolve(source, entry), resolve(target, entry), { recursive: true });
}
const bundle = readFileSync(resolve(source, 'dist/bundle.js'), 'utf8');
writeFileSync(resolve(target, 'dist/bundle.js'), bundle.replace(/^\/\/# sourceMappingURL=.*$/m, ''));
writeFileSync(resolve(target, 'CODIGO-FONTE.txt'),
  'miniPaint v4.15.0 (MIT): https://github.com/viliusle/miniPaint/tree/v4.15.0\n');
