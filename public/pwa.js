(() => {
    // The worker handles the offline fallback, asset caching and Web Push; it never caches pages or API answers.
    if (!('serviceWorker' in navigator) || !window.isSecureContext) return;
    window.addEventListener('load', () => { navigator.serviceWorker.register('/sw.js').catch(() => {}); });
})();
