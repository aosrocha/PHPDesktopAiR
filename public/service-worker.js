'use strict';

const scope = new URL(self.registration.scope);
const offlinePage = new URL('pwa-offline.html', scope).href;
const cachePrefix = 'phpdesktopair-offline:' + scope.pathname + ':';
const cacheName = cachePrefix + '1';

self.addEventListener('install', event => {
  event.waitUntil(caches.open(cacheName).then(cache => cache.add(new Request(offlinePage,{cache:'reload',credentials:'omit'}))));
});

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    for (const name of await caches.keys()) {
      if (name.startsWith(cachePrefix) && name !== cacheName) await caches.delete(name);
    }
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', event => {
  if (event.request.method !== 'GET' || event.request.mode !== 'navigate') return;
  const url = new URL(event.request.url);
  if (url.origin !== scope.origin || ![scope.pathname,scope.pathname + 'index.html'].includes(url.pathname)) return;

  // The desktop and authenticated resources always come from the server.
  event.respondWith(fetch(event.request).catch(async () => {
    const cache = await caches.open(cacheName);
    return (await cache.match(offlinePage)) || Response.error();
  }));
});
