export const viewFromParams = (params) => {
    if (params.get('favorite') === '1') return 'favorite';
    if (params.get('saved') === '1') return 'saved';
    const read = params.get('read');
    return read === '0' || read === '1' || read === '' ? read : '0';
};

export const setViewParams = (params, view) => {
    for (const key of ['read', 'favorite', 'saved']) params.delete(key);
    if (view === 'favorite' || view === 'saved') params.set(view, '1');
    else params.set('read', view);
};

export const isReadingSourceVisible = ({ unread, read, favorite = 0, saved = 0 }, view, sourceCategoryId, selectedCategoryId) => {
    if (selectedCategoryId && sourceCategoryId !== selectedCategoryId) return false;
    return (view === '0' ? unread : view === '1' ? read : view === 'favorite' || view === 'saved' ? unread : unread + read) > 0;
};

export const updateSourceMarkReadControls = (forms, subscriptionId, categoryId) => {
    forms.forEach((form) => { form.hidden = categoryId ? form.dataset.categoryId !== categoryId : !subscriptionId || form.dataset.subscriptionId !== subscriptionId; });
};

export const updateReadingSources = (root, view, categoryFilter) => {
    root.querySelectorAll('[data-reading-category]').forEach((link) => {
        const url = new URL(link.href);
        setViewParams(url.searchParams, view);
        link.href = url.href;
    });
    root.querySelectorAll('[data-reading-source]').forEach((row) => {
        const unread = Number(row.dataset.unread);
        const read = Number(row.dataset.read);
        const favorite = Number(row.dataset.favorite);
        const saved = Number(row.dataset.saved);
        row.hidden = !isReadingSourceVisible({ unread, read, favorite, saved }, view, row.dataset.categoryId || '', categoryFilter);
        const link = row.querySelector('[data-source-link]');
        const url = new URL(link.href);
        setViewParams(url.searchParams, view);
        link.href = url.href;
    });
    root.querySelectorAll('[data-reading-category-group]').forEach((group) => {
        const outsideCategory = categoryFilter && group.dataset.readingCategoryGroup !== categoryFilter;
        const noUnread = view === '0' && ![...group.querySelectorAll('[data-reading-source]')].some((row) => Number(row.dataset.unread) > 0);
        group.hidden = !!outsideCategory || noUnread;
    });
};

/** Number of articles of a source (or an aggregate) in a reading view: unread, read, all, favorites or saved. */
export const countForView = (counts, view) => {
    if (view === '0') return counts.unread;
    if (view === '1') return counts.read;
    if (view === 'favorite') return counts.favorite;
    if (view === 'saved') return counts.saved;
    return counts.unread + counts.read;
};

const inScope = (source, { subscription = '', category = '' }) => (subscription ? source.id === subscription : category ? source.categoryId === category : true);

/** Articles matched by a source or category filter in the given view (the whole list when no filter). */
export const scopeCount = (data, scope, view) => data.sources.filter((source) => inScope(source, scope)).reduce((total, source) => total + countForView(source, view), 0);

/** Unread articles of the same scope, which a zen reading would walk through. */
export const scopeUnread = (data, scope) => data.sources.filter((source) => inScope(source, scope)).reduce((total, source) => total + source.unread, 0);

/** Display name of the filtered source or category, or '' when it is unknown. */
export const scopeName = (data, { subscription = '', category = '' }) => {
    if (subscription) return data.sources.find((source) => source.id === subscription)?.title ?? '';
    if (category) return data.categories.find((item) => item.id === category)?.name ?? '';
    return '';
};

/**
 * Sources of the mobile picker: only those with articles in the view, grouped by category
 * (categories alphabetically as served, uncategorised sources last with `id: null`).
 */
export const pickerGroups = (data, view) => {
    const withCount = (source) => ({ id: source.id, title: source.title, count: countForView(source, view) });
    const groups = data.categories.map((category) => {
        const sources = data.sources.filter((source) => source.categoryId === category.id).map(withCount).filter((source) => source.count > 0);
        return { id: category.id, name: category.name, count: sources.reduce((total, source) => total + source.count, 0), sources };
    });
    const loose = data.sources.filter((source) => !source.categoryId).map(withCount).filter((source) => source.count > 0);
    if (loose.length) groups.push({ id: null, name: '', count: loose.reduce((total, source) => total + source.count, 0), sources: loose });

    return groups.filter((group) => group.sources.length > 0);
};
