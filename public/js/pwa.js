'use strict';

if ('serviceWorker' in navigator && window.isSecureContext) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('./service-worker.js').catch(error => {
      console.warn('Falha ao ativar o modo instalável do PHPDesktopAiR.',error);
    });
  }, {once:true});
}
