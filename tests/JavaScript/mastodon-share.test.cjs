const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { installReadingApi, jsonResponse } = require('../Support/reading-api.cjs');

const readSource = () => fs.readFileSync('assets/controllers/mastodon-share.js', 'utf8').replace(/^import .*\n/gm, '');

const loadComposer = () => {
    const context = { window: { addEventListener: () => {} }, document: { querySelector: () => null }, URL };
    installReadingApi(context);
    vm.runInContext(readSource() + '\nthis.defaultMastodonStatus = defaultMastodonStatus; this.hasDirectRecipient = hasDirectRecipient;', context);
    return context;
};

test('the Mastodon composer defaults to the title, original URL and public visibility', () => {
    const composer = loadComposer();

    assert.equal(composer.defaultMastodonStatus({ title: 'Une lecture', url: 'https://example.test/article' }), 'Une lecture\nhttps://example.test/article');
    assert.equal(composer.defaultMastodonStatus({ title: 'Une lecture', url: 'mailto:author@example.test' }), 'Une lecture');
});

test('direct visibility requires a Mastodon recipient mention before submission', () => {
    const composer = loadComposer();

    assert.equal(composer.hasDirectRecipient('Bonjour @alice@mastodon.example'), true);
    assert.equal(composer.hasDirectRecipient('Bonjour'), false);
});

const openShareDialog = (fetch) => {
    const listeners = {};
    const createElement = (attributes = {}) => ({
        ...attributes,
        hidden: false,
        disabled: false,
        value: '',
        addEventListener: (event, callback) => { listeners[event] = callback; },
        focus: () => {},
        removeAttribute: () => {},
    });
    const form = createElement();
    const status = createElement({ value: 'Une lecture' });
    const visibility = createElement({ value: 'public' });
    const count = createElement();
    const directHelp = createElement();
    const error = createElement();
    const success = createElement();
    const link = createElement();
    const submit = createElement();
    const dialog = {
        querySelector: (selector) => ({
            '[data-mastodon-share-form]': form,
            '[data-mastodon-share-status]': status,
            '[data-mastodon-share-visibility]': visibility,
            '[data-mastodon-share-count]': count,
            '[data-mastodon-share-direct-help]': directHelp,
            '[data-mastodon-share-error]': error,
            '[data-mastodon-share-success]': success,
            '[data-mastodon-share-link]': link,
            '[data-mastodon-share-submit]': submit,
        })[selector],
        querySelectorAll: () => [],
        showModal: () => {},
    };
    const windowListeners = {};
    const context = {
        window: { addEventListener: (event, callback) => { windowListeners[event] = callback; } },
        document: { querySelector: () => dialog },
        URL,
        fetch,
    };
    installReadingApi(context);
    vm.runInContext(readSource(), context);

    windowListeners['zunaflux:mastodon-share']({ detail: { id: 42, title: 'Une lecture', url: 'https://example.test', mastodonCsrfToken: 'token' } });

    return { listeners, error, success, submit, context };
};

test('a successful Mastodon publication hides the publish button', async () => {
    const { listeners, success, submit } = openShareDialog(async () => jsonResponse({ url: 'https://mastodon.example/@reader/123' }));
    await listeners.submit({ preventDefault: () => {} });

    assert.equal(success.hidden, false);
    assert.equal(submit.hidden, true);
});

test('the server error is shown as is, and an expired session is explained instead of a parse error', async () => {
    const refused = openShareDialog(async () => jsonResponse({ error: 'Quota atteint.' }, { ok: false, status: 429 }));
    await refused.listeners.submit({ preventDefault: () => {} });
    assert.equal(refused.error.textContent, 'Quota atteint.');
    assert.equal(refused.success.hidden, true);

    const expired = openShareDialog(async () => ({ ok: true, status: 200, redirected: true, url: 'https://zunaflux.test/login', headers: { get: () => 'text/html' }, json: async () => { throw new SyntaxError('Unexpected token <'); } }));
    await expired.listeners.submit({ preventDefault: () => {} });
    assert.equal(expired.error.textContent, 'Votre session a expiré. Reconnectez-vous puis réessayez.');
});
