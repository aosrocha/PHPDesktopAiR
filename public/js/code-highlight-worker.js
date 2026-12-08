importScripts('../vendor/highlight.min.js');

self.onmessage = ({ data: { revision, source, language } }) => {
  try {
    const result = self.hljs.highlight(source, { language, ignoreIllegals: true });
    self.postMessage({ revision, html: result.value });
  } catch {
    self.postMessage({ revision });
  }
};
