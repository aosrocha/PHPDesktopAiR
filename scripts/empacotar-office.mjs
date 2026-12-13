import { readFileSync, writeFileSync, mkdirSync, copyFileSync, readdirSync, cpSync } from 'node:fs';
import { resolve } from 'node:path';
import { brotliDecompressSync } from 'node:zlib';

const source = process.argv[2];
if (!source) throw new Error('Informe a pasta do ZIZIYI já preparada com ziziyi-integracao.mjs.');

function update(path, before, after) {
  const file = resolve(source, path);
  const text = readFileSync(file, 'utf8').replace(/\r\n/g, '\n');
  if (text.split(before).length !== 2) throw new Error(`Revisão incompatível: ${path}`);
  writeFileSync(file, text.replace(before, () => after));
}

function write(path, content) {
  writeFileSync(resolve(source, path), content);
}

update('src/utils/editor/utils.ts',
  'import.meta.env.VITE_APP_ROOT || "/v9.3.0.24-1"',
  'new URL("./v9.3.0.24-1", document.baseURI).href');
update('src/utils/editor/x2t.worker.ts',
  'self.location.origin + "/x2t-3/"',
  'new URL("../x2t-3/", self.location.href).href');
update('src/utils/editor/server.ts',
  'fetch(blankFile, { signal })',
  'fetch(new URL("." + blankFile, document.baseURI), { signal })');

update('src/utils/editor/server.ts',
  '    if (u.pathname.endsWith("/plugins.json")) {',
  '    if (u.pathname.endsWith("/plugins.json")) {\n      if (this.managedFormat) return Response.json(getPluginsData([]));');
update('src/components/editor/page.tsx',
  '      notifyDocumentReady(\n',
  '      if (managed) return;\n      notifyDocumentReady(\n');
update('src/components/editor/page.tsx',
  '            ...user,',
  '            ...user,\n            ...(managed ? { name: fragmentParams.get("pfmAuthor") || user.name } : {}),');
update('src/components/editor/page.tsx',
  'location.origin + "/logo-name_black.svg"',
  'new URL("./logo-name_black.svg", document.baseURI).href');
update('src/components/editor/page.tsx',
  'location.origin + "/logo-name_white.svg"',
  'new URL("./logo-name_white.svg", document.baseURI).href');

write('phpfileman-office.html', `<!doctype html>
<html lang="pt-BR">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Editor de documentos</title></head>
<body><div id="office"></div><script type="module" src="/src/phpfileman-office.tsx"></script></body>
</html>
`);

write('src/phpfileman-office.tsx', `import { createRoot } from "react-dom/client";
import { createRootRoute, createRouter, createMemoryHistory, RouterProvider } from "@tanstack/react-router";
import { EditorPage } from "@/components/editor/page";
import "@/styles/app.css";

const router = createRouter({
  routeTree: createRootRoute({ component: EditorPage }),
  history: createMemoryHistory({ initialEntries: ["/"] })
});
createRoot(document.getElementById("office")!).render(<RouterProvider router={router} />);
`);

write('vite.phpfileman.config.ts', `import { defineConfig } from "vite";
import { paraglideVitePlugin } from "@inlang/paraglide-js";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";
import tsconfigPaths from "vite-tsconfig-paths";

export default defineConfig({
  base: "./",
  publicDir: "phpfileman-public",
  plugins: [
    paraglideVitePlugin({
      project: "./project.inlang",
      outdir: "./src/paraglide",
      outputStructure: "message-modules",
      strategy: ["baseLocale"],
      emitTsDeclarations: true
    }),
    react(), tsconfigPaths(), tailwindcss()
  ],
  build: {
    outDir: "dist/phpfileman-office",
    rollupOptions: { input: "phpfileman-office.html" }
  }
});
`);

const publicDir = resolve(source, 'phpfileman-public');
mkdirSync(publicDir, { recursive: true });
for (const asset of ['blank', 'plugins', 'v9.3.0.24-1']) {
  cpSync(resolve(source, 'public', asset), resolve(publicDir, asset), { recursive: true });
}
for (const [mode, color] of [['black', '#182538'], ['white', '#ffffff']]) {
  writeFileSync(resolve(publicDir, `logo-name_${mode}.svg`),
    `<svg xmlns="http://www.w3.org/2000/svg" width="190" height="24" viewBox="0 0 190 24"><text x="3" y="17" font-family="Arial,sans-serif" font-size="15" font-weight="700" fill="${color}">PHPDesktopAiR Office</text></svg>`);
}
for (const file of readdirSync(resolve(publicDir, 'v9.3.0.24-1'), { recursive: true })) {
  if (!file.endsWith('.html')) continue;
  const path = resolve(publicDir, 'v9.3.0.24-1', file);
  const html = readFileSync(path, 'utf8');
  // The embedded editor must not register a service worker at the host root.
  const cleaned = html
    .replace(/^\+function registerServiceWorker\(\).*?;\s*$/gm, '')
    .replace('</head>', '<style>#app-title{display:none!important}</style></head>');
  if (cleaned !== html) writeFileSync(path, cleaned);
}

const converter = resolve(publicDir, 'x2t-3');
mkdirSync(converter, { recursive: true });
for (const name of ['x2t.js', 'x2t.wasm']) {
  const data = brotliDecompressSync(readFileSync(resolve(source, 'public/x2t-3', name)));
  if (name.endsWith('.wasm') && !data.subarray(0, 8).equals(Buffer.from([0, 97, 115, 109, 1, 0, 0, 0]))) {
    throw new Error('O conversor WebAssembly do pacote está inválido.');
  }
  writeFileSync(resolve(converter, name), data);
}
copyFileSync(resolve(source, 'LICENSE.txt'), resolve(publicDir, 'LICENSE.txt'));
