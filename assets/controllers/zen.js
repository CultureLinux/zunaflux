import { articlesEndpoint, fetchCounters, fetchJson, sendJson, sourcesEndpoint } from '../reading/api.js';
import { shareArticle } from '../reading/share.js';
import { scopeUnread } from '../reading/sources.js';
const t = (key, params = {}) => (typeof window !== 'undefined' && window.zunaflux?.t ? window.zunaflux.t(key, params) : Object.entries(params).reduce((text, [name, value]) => text.replace(`%${name}%`, String(value)), key));

const classifyZenGesture = (dx, dy) => {
    if (Math.abs(dx) < 60 || Math.abs(dx) <= Math.abs(dy)) return null;
    return dx < 0 ? 'next' : 'previous';
};

const formatZenCount = (count, singular, plural) => (count === 1 ? singular : plural).replace('%count%', String(count));

const requestZenFullscreen = (element, isMobile) => {
    if (!isMobile || !document.fullscreenEnabled || document.fullscreenElement || typeof element?.requestFullscreen !== 'function') return Promise.resolve();
    return Promise.resolve(element.requestFullscreen()).catch(() => {});
};

const zen = document.querySelector('[data-zen-dialog]');
if (zen) {
    const messages = JSON.parse(zen.dataset.messages);
    const open = document.querySelector('[data-zen-open]');
    const count = document.querySelector('[data-zen-count]');
    const remaining = zen.querySelector('[data-zen-remaining]');
    const content = zen.querySelector('[data-zen-content]');
    const title = zen.querySelector('[data-zen-title]');
    const original = zen.querySelector('[data-zen-link]');
    const source = zen.querySelector('[data-zen-source]');
    const body = zen.querySelector('[data-zen-body]');
    const message = zen.querySelector('[data-zen-message]');
    const errorMessage = zen.querySelector('[data-zen-error]');
    const showError = (text) => { errorMessage.textContent = text; errorMessage.hidden = !text; };
    const complete = zen.querySelector('[data-zen-complete]');
    const guide = zen.querySelector('[data-zen-guide]');
    const previous = zen.querySelector('[data-zen-previous]');
    const next = zen.querySelector('[data-zen-next]');
    const favorite = zen.querySelector('[data-zen-favorite]');
    const save = zen.querySelector('[data-zen-save]');
    const share = zen.querySelector('[data-zen-share]');
    const mastodonShare = zen.querySelector('[data-zen-mastodon-share]');
    const controls = [previous, next, favorite, save, share];
    // null: global zen (sources included in zen); {subscription | category, name}: zen of one source or category.
    let scope = null;
    let items = [], cursor = null, hasMore = false, index = -1, article = null, busy = false, changed = false, finished = false;
    const refreshCount = async () => {
        try {
            const data = await fetchCounters();
            const globalCount = data.all.zen_unread_count ?? data.all.unread_count;
            count.textContent = String(globalCount);
            open.setAttribute('aria-label', formatZenCount(globalCount, messages.openOne, messages.openMany));
            if (scope) {
                const unread = scopeUnread(await fetchJson(sourcesEndpoint, { fallbackMessage: messages.unavailable }), scope);
                remaining.textContent = formatZenCount(unread, messages.scopeRemainingOne, messages.scopeRemainingMany).replace('%name%', scope.name);
            } else remaining.textContent = formatZenCount(globalCount, messages.remainingOne, messages.remainingMany);
        } catch (_) { count.textContent = '–'; remaining.textContent = messages.unavailable; }
    };
    const closeZen = () => {
        if (document.fullscreenElement === zen) Promise.resolve(document.exitFullscreen?.()).catch(() => {});
        zen.close();
    };
    const loadMore = async () => {
        const url = new URL(articlesEndpoint, location.origin);
        url.searchParams.set('read', '0');
        if (scope?.subscription) url.searchParams.set('subscription', scope.subscription);
        else if (scope?.category) url.searchParams.set('category', scope.category);
        else url.searchParams.set('zen', '1');
        if (cursor) url.searchParams.set('cursor', cursor);
        const page = await fetchJson(url, { fallbackMessage: messages.loadArticles });
        items.push(...page.items.filter(item => !items.some(existing => existing.id === item.id)));
        cursor = page.nextCursor;
        hasMore = page.hasMore;
    };
    let showRequest = null;
    const show = async () => {
        showRequest?.abort();
        const request = showRequest = new AbortController();
        article = await fetchJson(`${articlesEndpoint}/${encodeURIComponent(items[index].id)}?zen=1`, { signal: request.signal, fallbackMessage: messages.loadArticle });
        finished = false; complete.hidden = true; title.hidden = false; body.hidden = false; message.classList.remove('sr-only');
        title.textContent = article.title;
        original.hidden = true;
        try { const url = new URL(article.url); if (['http:', 'https:'].includes(url.protocol)) { original.href = url.href; original.hidden = false; } } catch (_) { /* Invalid links are not shown. */ }
        source.textContent = article.source || messages.untitled;
        body.innerHTML = article.safeHtml;
        content.scrollTop = 0;
        favorite.setAttribute('aria-pressed', String(article.isFavorite));
        save.setAttribute('aria-pressed', String(article.isSaved));
        favorite.textContent = article.isFavorite ? '★' : '☆';
        save.textContent = article.isSaved ? '◆' : '◇';
        previous.disabled = index <= 0;
        message.textContent = '';
        showError('');
    };
    const update = async changes => {
        Object.assign(article, await sendJson(`${articlesEndpoint}/${encodeURIComponent(article.id)}/state`, 'PATCH', changes, article.csrfToken, { fallbackMessage: messages.updateError }));
        changed = true;
        if (!zen.open) document.dispatchEvent(new Event('zen-state-changed'));
    };
    const act = async (action, swipe = false) => {
        if (busy || !article || guide.open) return;
        busy = true;
        controls.forEach(button => { button.disabled = true; });
        try {
            const previousIndex = index;
            const wasFinished = finished;
            if (action === 'next') {
                if (!article.isRead) await update({ isRead: true });
                if (index + 1 >= items.length && hasMore) await loadMore();
                if (index + 1 < items.length) { index++; await show(); }
                else { finished = true; complete.hidden = false; title.hidden = true; original.hidden = true; source.textContent = ''; body.hidden = true; message.classList.add('sr-only'); message.textContent = messages.complete; content.scrollTop = 0; }
            } else if (action === 'previous' && finished) { await show(); }
            else if (action === 'previous' && index > 0) { index--; await show(); }
            else if (action === 'favorite') { await update({ isFavorite: !article.isFavorite }); favorite.setAttribute('aria-pressed', String(article.isFavorite)); favorite.textContent = article.isFavorite ? '★' : '☆'; message.textContent = article.isFavorite ? messages.favorited : messages.unfavorited; }
            else if (action === 'save') { await update({ isSaved: !article.isSaved }); save.setAttribute('aria-pressed', String(article.isSaved)); save.textContent = article.isSaved ? '◆' : '◇'; message.textContent = article.isSaved ? messages.saved : messages.unsaved; }
            if (swipe && (index !== previousIndex || finished !== wasFinished) && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                content.animate?.([{ opacity: 0.7, transform: `translateX(${action === 'next' ? '12px' : '-12px'})` }, { opacity: 1, transform: 'translateX(0)' }], { duration: 200, easing: 'ease-out' });
            }
            if (action === 'next') await refreshCount();
        } catch (error) { if (error.name !== 'AbortError') showError(error.message || messages.error); }
        finally { busy = false; controls.forEach(button => { button.disabled = finished; }); previous.disabled = !finished && index <= 0; }
    };
    const startZen = async () => {
        if (busy) return;
        zen.showModal();
        requestZenFullscreen(zen, window.matchMedia('(max-width: 767px)').matches);
        refreshCount();
        showError('');
        let showGuide = false;
        try { showGuide = !localStorage.getItem('zunaflux-zen-guide'); } catch (_) { showGuide = true; }
        if (showGuide && !guide.open) guide.showModal();
        items = []; cursor = null; hasMore = false; index = -1; article = null; changed = false; finished = false; complete.hidden = true; title.hidden = false; body.hidden = false; message.classList.remove('sr-only');
        title.textContent = messages.title; original.hidden = true; source.textContent = ''; body.replaceChildren(); message.textContent = messages.loading;
        busy = true; controls.forEach(button => { button.disabled = true; });
        try { await loadMore(); if (items.length) { index = 0; await show(); } else message.textContent = messages.empty; }
        catch (error) { if (error.name !== 'AbortError') { message.textContent = ''; showError(error.message || messages.loadArticles); } }
        finally { busy = false; controls.forEach(button => { button.disabled = !article; }); previous.disabled = index <= 0; }
    };
    open.addEventListener('click', () => { scope = null; startZen(); });
    // The article list asks for the zen of the source or category it is filtered on.
    document.addEventListener('zunaflux:zen-open', event => {
        const { subscription = '', category = '', name = '' } = event.detail || {};
        if (!subscription && !category) return;
        scope = { subscription, category, name };
        startZen();
    });
    zen.querySelector('[data-zen-close]').addEventListener('click', closeZen);
    zen.querySelector('[data-zen-complete-close]').addEventListener('click', closeZen);
    zen.querySelector('[data-zen-help]').addEventListener('click', () => { if (!guide.open) guide.showModal(); });
    zen.querySelector('[data-zen-guide-close]').addEventListener('click', () => { guide.close(); try { localStorage.setItem('zunaflux-zen-guide', '1'); } catch (_) {} });
    zen.addEventListener('close', () => { if (guide.open) guide.close(); if (changed) document.dispatchEvent(new Event('zen-state-changed')); refreshCount(); });
    previous.addEventListener('click', () => act('previous'));
    next.addEventListener('click', () => act('next'));
    favorite.addEventListener('click', () => act('favorite'));
    save.addEventListener('click', () => act('save'));
    share.addEventListener('click', () => { void shareArticle(article).then((result) => { if (result === 'copied') window.dispatchEvent(new CustomEvent('zunaflux:toast', { detail: { type: 'success', message: t('Lien copié.') } })); }); });
    mastodonShare?.addEventListener('click', () => { if (article) window.dispatchEvent(new CustomEvent('zunaflux:mastodon-share', { detail: article })); });
    let start = null;
    content.addEventListener('touchstart', event => { start = event.touches.length === 1 ? [event.touches[0].clientX, event.touches[0].clientY] : null; }, { passive: true });
    content.addEventListener('touchend', event => { if (!start || event.changedTouches.length !== 1) { start = null; return; } const touch = event.changedTouches[0]; const action = classifyZenGesture(touch.clientX - start[0], touch.clientY - start[1]); start = null; if (action) act(action, true); }, { passive: true });
    content.addEventListener('touchcancel', () => { start = null; });
    document.addEventListener('article-state-changed', refreshCount);
    refreshCount();
    const url = new URL(location.href);
    if (url.searchParams.get('zen') === '1') {
        url.searchParams.delete('zen');
        history.replaceState(null, '', url);
        open.click();
    }
}
