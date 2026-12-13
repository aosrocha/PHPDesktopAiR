import { cpSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const [, , source, destination] = process.argv;
if (!source || !destination) {
  throw new Error('Uso: node scripts/empacotar-minipaint.mjs <miniPaint v4.15.0> <destino>');
}

const target = resolve(destination);
mkdirSync(resolve(target, 'dist'), { recursive: true });
for (const entry of ['MIT-LICENSE.txt', 'images', 'dist/bundle.js.LICENSE.txt']) {
  cpSync(resolve(source, entry), resolve(target, entry), { recursive: true });
}
const originalHtml = readFileSync(resolve(source, 'index.html'), 'utf8');
const html = originalHtml
  .replace('lang="en-US"', 'lang="pt-BR"')
  .replace(/<title>[^<]*<\/title>/, '<title>PHPDesktopAiR Paint</title>')
  .replace('<a class="logo" href="#">miniPaint</a>', '<span class="logo">PHPDesktopAiR Paint</span>')
  .replace('aria-label="Main Menu"', 'aria-label="Menu principal"')
  .replace('<span class="sr_only">Undo</span>', '<span class="sr_only">Desfazer</span>')
  .replace('</head>', `  <style>
    .submenu .logo { width: auto; padding-left: 5px; white-space: nowrap; }
    .submenu .logo::after { content: none; }
  </style>
</head>`)
  .replace('<script src="dist/bundle.js"></script>', `<script>
    const paintUrl = new URL(location.href);
    if (!paintUrl.searchParams.has('lang')) {
      paintUrl.searchParams.set('lang', 'pt');
      history.replaceState(history.state, '', paintUrl);
    }
  </script>
  <script src="dist/bundle.js"></script>`);
if (!html.includes('<span class="logo">PHPDesktopAiR Paint</span>')) {
  throw new Error('O cabeçalho do miniPaint não corresponde à versão esperada.');
}
writeFileSync(resolve(target, 'index.html'), html);
const bundle = readFileSync(resolve(source, 'dist/bundle.js'), 'utf8');
writeFileSync(resolve(target, 'dist/bundle.js'), bundle.replace(/^\/\/# sourceMappingURL=.*$/m, ''));
writeFileSync(resolve(target, 'CODIGO-FONTE.txt'),
  'miniPaint v4.15.0 (MIT): https://github.com/viliusle/miniPaint/tree/v4.15.0\n');
