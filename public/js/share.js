'use strict';

if (window.self !== window.top) {
  document.body.classList.add('share-embedded');
}

const byId = id => document.getElementById(id);
const statusLine = byId('shareStatus');
const token = new URLSearchParams(location.search).get('key');

async function showShare() {
  if (!token || !/^[a-f0-9]{64}$/.test(token)) throw new Error('Link inválido.');
  const url = new URL('api/index.php', location.href);
  url.search = new URLSearchParams({ action: 'publicShare', key: token });
  const response = await fetch(url, { credentials: 'omit' });
  if (!response.ok) throw new Error('Link indisponível ou revogado.');
  const { title, items } = await response.json();
  byId('shareTitle').textContent = title;
  document.title = title;
  const player = byId('sharePlayer');
  const select = byId('shareItem');
  const previous = byId('sharePrevious');
  const next = byId('shareNext');
  items.forEach((item, index) => select.add(new Option(item.name, index)));
  byId('shareGallery').classList.remove('hidden');
  if (items.length === 1) byId('shareControls').classList.add('hidden');

  let current = 0;
  function show(index, play = false) {
    const item = items[index];
    if (!item) return;
    current = index;
    select.value = String(index);
    previous.disabled = index === 0;
    next.disabled = index === items.length - 1;
    statusLine.textContent = '';
    player.querySelector('audio, video')?.pause();

    const image = item.kind === 'image';
    const element = document.createElement(image ? 'img' : item.kind);
    if (image) {
      element.alt = item.name;
    } else {
      element.controls = true;
      element.preload = 'metadata';
      element.playsInline = true;
      element.setAttribute('aria-label', item.name);
      element.onended = () => {
        if (element.isConnected) show(index + 1, true);
      };
    }
    element.onerror = () => {
      if (element.isConnected) statusLine.textContent = 'O arquivo está indisponível ou o formato não é compatível com o navegador.';
    };
    url.search = new URLSearchParams({ action: 'publicMedia', key: token, item: index });
    element.src = url.href;
    player.replaceChildren(element);
    if (play && !image) element.play().catch(() => {});
  }

  previous.onclick = () => show(current - 1, true);
  next.onclick = () => show(current + 1, true);
  select.onchange = () => show(Number(select.value), true);
  show(0);
}

showShare().catch(error => { statusLine.textContent = error.message; });
