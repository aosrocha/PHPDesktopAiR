'use strict';

const byId = id => document.getElementById(id);
const statusLine = byId('shareStatus');
const token = new URLSearchParams(location.search).get('key');

function showBanner(config) {
  if (!config) return;
  const panel = byId('shareSponsor');
  const image = document.createElement('img');
  image.alt = 'Publicidade';
  image.onerror = () => panel.classList.add('hidden');
  if (config.link) {
    const link = document.createElement('a');
    link.href = config.link;
    link.target = '_blank';
    link.rel = 'noopener noreferrer sponsored';
    link.append(image);
    panel.append(link);
  } else {
    panel.append(image);
  }
  panel.classList.remove('hidden');
  image.src = config.src;
}

function videoAds(config) {
  const overlay = byId('shareAd');
  const ad = byId('shareAdVideo');
  const seenMidrolls = new Set();
  let shownPreroll = false;
  let resume = null;

  function stop(continuePlayback) {
    if (!resume) return;
    const content = resume;
    resume = null;
    ad.pause();
    ad.removeAttribute('src');
    ad.load();
    overlay.classList.add('hidden');
    if (continuePlayback && content.isConnected) content.play().catch(() => {});
  }

  function play(content, spot) {
    resume = content;
    content.pause();
    overlay.classList.remove('hidden');
    ad.src = spot.src;
    ad.play().catch(() => stop(true));
  }

  ad.onended = () => stop(true);
  ad.onerror = () => stop(true);
  byId('shareSkipAd').onclick = () => stop(true);

  return {
    cancel: () => stop(false),
    connect(content, index) {
      content.onplay = () => {
        if (!config.beforeVideo || shownPreroll || resume) return;
        shownPreroll = true;
        play(content, config.beforeVideo);
      };
      content.ontimeupdate = () => {
        if (!config.duringVideo || content.paused || resume || seenMidrolls.has(index)
            || content.currentTime < config.duringVideo.atSeconds) return;
        seenMidrolls.add(index);
        play(content, config.duringVideo);
      };
    },
  };
}

async function showShare() {
  if (!token || !/^[a-f0-9]{64}$/.test(token)) throw new Error('Link inválido.');
  const url = new URL('api/index.php', location.href);
  url.search = new URLSearchParams({ action: 'publicShare', key: token });
  const response = await fetch(url, { credentials: 'omit' });
  if (!response.ok) throw new Error('Link indisponível ou revogado.');
  const { title, items, ads = {} } = await response.json();
  showBanner(ads.banner);
  const adBreaks = videoAds(ads);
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
    adBreaks.cancel();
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
    if (item.kind === 'video') adBreaks.connect(element, index);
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
