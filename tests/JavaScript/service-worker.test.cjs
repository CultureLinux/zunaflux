const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const run = ({ windows = [], notificationData }) => {
    const handlers = {};
    const calls = { opened: [], focused: [], navigated: [], closed: false };
    const context = {
        URL,
        self: { location: { origin: 'https://zunaflux.test' }, addEventListener: (type, handler) => { handlers[type] = handler; }, registration: {} },
        clients: {
            matchAll: async () => windows.map((win) => ({
                url: win.url,
                focus: async function () { calls.focused.push(win.url); return this; },
                navigate: async (href) => { calls.navigated.push(href); },
            })),
            openWindow: async (href) => { calls.opened.push(href); },
        },
    };
    vm.runInNewContext(fs.readFileSync('public/sw.js', 'utf8'), context);
    let pending;
    handlers.notificationclick({ notification: { data: notificationData, close: () => { calls.closed = true; } }, waitUntil: (promise) => { pending = promise; } });
    return pending.then(() => calls);
};

test('a click opens a window when none is open', async () => {
    const calls = await run({ notificationData: { url: '/articles' } });
    assert.deepEqual(calls.opened, ['https://zunaflux.test/articles']);
    assert.equal(calls.closed, true);
});

test('a click focuses an existing tab instead of opening a new window', async () => {
    const calls = await run({ windows: [{ url: 'https://zunaflux.test/articles' }], notificationData: { url: '/articles' } });
    assert.deepEqual(calls.opened, []);
    assert.deepEqual(calls.focused, ['https://zunaflux.test/articles']);
    assert.deepEqual(calls.navigated, []);
});

test('a click navigates an existing tab that shows another page', async () => {
    const calls = await run({ windows: [{ url: 'https://zunaflux.test/preferences' }], notificationData: { url: '/articles' } });
    assert.deepEqual(calls.navigated, ['https://zunaflux.test/articles']);
});

test('a foreign origin in the payload is ignored', async () => {
    const calls = await run({ notificationData: { url: 'https://evil.test/phish' } });
    assert.deepEqual(calls.opened, ['https://zunaflux.test/articles']);
});

const loadWorker = ({ cached = {}, network } = {}) => {
    const handlers = {};
    const store = new Map(Object.entries(cached));
    const puts = [];
    const deleted = [];
    const context = {
        URL, Request, Response,
        self: { location: { origin: 'https://zunaflux.test' }, addEventListener: (type, handler) => { handlers[type] = handler; }, registration: {}, skipWaiting: () => Promise.resolve(), clients: { claim: () => Promise.resolve() } },
        caches: {
            open: async () => ({ add: async (request) => { store.set(new URL(request.url).pathname, new Response('offline')); }, put: async (request, response) => { puts.push(new URL(request.url).pathname); store.set(new URL(request.url).pathname, response); } }),
            match: async (request) => store.get(new URL(typeof request === 'string' ? request : request.url, 'https://zunaflux.test').pathname),
            keys: async () => ['zunaflux-static-v1', 'old-cache'],
            delete: async (key) => { deleted.push(key); },
        },
        fetch: network || (async () => { throw new TypeError('offline'); }),
    };
    vm.runInNewContext(fs.readFileSync('public/sw.js', 'utf8'), context);
    const dispatch = (request) => {
        let responded; const waits = [];
        handlers.fetch({ request, respondWith: (promise) => { responded = promise; }, waitUntil: (promise) => { waits.push(promise); } });
        return { responded, waits };
    };
    return { handlers, dispatch, store, puts, deleted };
};
const req = (path, { method = 'GET', mode = 'cors', origin = 'https://zunaflux.test' } = {}) => ({ method, mode, url: `${origin}${path}` });

test('the install step stores the offline page and activation drops old caches', async () => {
    const worker = loadWorker();
    let pending;
    worker.handlers.install({ waitUntil: (promise) => { pending = promise; } });
    await pending;
    assert.ok(worker.store.has('/offline.html'));
    worker.handlers.activate({ waitUntil: (promise) => { pending = promise; } });
    await pending;
    assert.deepEqual(worker.deleted, ['old-cache']);
});

test('a navigation falls back to the offline page only when the network fails', async () => {
    const offline = loadWorker({ cached: { '/offline.html': new Response('offline') } });
    const { responded } = offline.dispatch(req('/articles', { mode: 'navigate' }));
    assert.equal(await (await responded).text(), 'offline');

    const online = loadWorker({ cached: { '/offline.html': new Response('offline') }, network: async () => new Response('page') });
    assert.equal(await (await online.dispatch(req('/articles', { mode: 'navigate' })).responded).text(), 'page');
    assert.deepEqual(online.puts, [], 'pages must never be cached');
});

test('fingerprinted assets are cache first and API calls, writes and other origins are left alone', async () => {
    const worker = loadWorker({ cached: { '/assets/app-abc.css': new Response('cached') }, network: async () => Object.defineProperty(new Response('fresh'), 'type', { value: 'basic' }) });
    assert.equal(await (await worker.dispatch(req('/assets/app-abc.css')).responded).text(), 'cached');

    const fresh = worker.dispatch(req('/assets/new-def.js'));
    assert.equal(await (await fresh.responded).text(), 'fresh');
    await Promise.all(fresh.waits);
    assert.deepEqual(worker.puts, ['/assets/new-def.js']);

    assert.equal(worker.dispatch(req('/api/articles')).responded, undefined);
    assert.equal(worker.dispatch(req('/assets/app.js', { method: 'POST' })).responded, undefined);
    assert.equal(worker.dispatch(req('/assets/app.js', { origin: 'https://elsewhere.test' })).responded, undefined);
});

const pushBody = (language, payload) => {
    const handlers = {};
    let shown;
    const context = {
        URL,
        self: {
            location: { origin: 'https://zunaflux.test' },
            navigator: { language },
            addEventListener: (type, handler) => { handlers[type] = handler; },
            registration: { showNotification: async (title, options) => { shown = options; } },
        },
    };
    vm.runInNewContext(fs.readFileSync('public/sw.js', 'utf8'), context);
    handlers.push({ data: { json: () => payload }, waitUntil: () => {} });
    return shown.body;
};

test('the fallback notification text follows the browser language', () => {
    assert.equal(pushBody('fr-FR', {}), 'Votre veille a été actualisée.');
    assert.equal(pushBody('en-GB', {}), 'Your feeds have been updated.');
    assert.equal(pushBody('de', {}), 'Ihre Feeds wurden aktualisiert.');
    assert.equal(pushBody('es', {}), 'Your feeds have been updated.');
    assert.equal(pushBody('en', { body: 'Sent by the server' }), 'Sent by the server');
});
