import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

// Populate window.__REVERB__ from the Inertia initial page props injected
// by HandleInertiaRequests::share(). The #app element's data-page attribute
// holds the JSON-encoded initial page data, including props.reverb.
try {
    const pageData = document.getElementById('app')?.dataset.page;
    if (pageData) {
        const initialPage = JSON.parse(pageData);
        window.__REVERB__ = initialPage?.props?.reverb ?? null;
    }
} catch (e) {
    console.error('[Echo] Failed to read Reverb config from Inertia page props:', e);
}

// Initialise window.Echo only when Reverb config is available.
// If construction fails, log the error and leave window.Echo undefined
// so the existing polling fallback continues unaffected.
if (window.__REVERB__) {
    const cfg = window.__REVERB__;
    try {
        window.Echo = new Echo({
            broadcaster: 'reverb',
            key:              cfg.key,
            wsHost:           cfg.host,
            wsPort:           cfg.port,
            wssPort:          cfg.port,
            forceTLS:         cfg.scheme === 'https',
            enabledTransports: ['ws', 'wss'],
        });
    } catch (e) {
        console.error('[Echo] Failed to initialise Laravel Echo:', e);
        // window.Echo remains undefined; polling provides fallback data freshness.
    }
}

window.addEventListener('beforeunload', () => {
    window.Echo?.disconnect();
});
