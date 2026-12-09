const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { countForView, scopeCount, scopeUnread, scopeName, pickerGroups } = require('../../assets/reading/sources.js');

const source = (id, title, categoryId, unread, read, favorite = 0, saved = 0) => ({ id, title, categoryId, unread, read, favorite, saved, zen: true });
const data = {
    categories: [{ id: 'dev', name: 'DevOps' }, { id: 'empty', name: 'Vide' }, { id: 'sec', name: 'Security' }],
    sources: [source('a', '4sysops', 'dev', 9, 3, 1), source('b', 'CERT-FR', 'sec', 21, 0), source('c', 'Quiet', 'sec', 0, 4, 0, 2), source('d', 'Loose', null, 2, 0)],
};

test('the count of a source follows the reading view', () => {
    const counts = source('a', 'x', null, 9, 3, 1, 2);
    assert.deepEqual(['0', '1', '', 'favorite', 'saved'].map((view) => countForView(counts, view)), [9, 3, 12, 1, 2]);
});

test('the label count covers the filtered source or category, and the whole list without a filter', () => {
    assert.equal(scopeCount(data, { subscription: 'a' }, '0'), 9);
    assert.equal(scopeCount(data, { category: 'sec' }, '0'), 21);
    assert.equal(scopeCount(data, { category: 'sec' }, ''), 25);
    assert.equal(scopeCount(data, {}, '0'), 32);
    assert.equal(scopeUnread(data, { category: 'sec' }), 21);
    assert.equal(scopeUnread(data, { subscription: 'c' }), 0);
});

test('the filter name comes from the loaded sources', () => {
    assert.equal(scopeName(data, { subscription: 'a' }), '4sysops');
    assert.equal(scopeName(data, { category: 'sec' }), 'Security');
    assert.equal(scopeName(data, { subscription: 'unknown' }), '');
    assert.equal(scopeName(data, {}), '');
});

test('the picker lists only sources and categories that have articles in the view', () => {
    const unread = pickerGroups(data, '0');
    assert.deepEqual(unread.map((group) => [group.id, group.count, group.sources.map((item) => item.title)]), [['dev', 9, ['4sysops']], ['sec', 21, ['CERT-FR']], [null, 2, ['Loose']]]);
    const read = pickerGroups(data, '1');
    assert.deepEqual(read.map((group) => [group.id, group.sources.map((item) => item.title)]), [['dev', ['4sysops']], ['sec', ['Quiet']]]);
    assert.deepEqual(pickerGroups(data, 'saved').map((group) => group.id), ['sec']);
    assert.deepEqual(pickerGroups({ categories: [], sources: [] }, '0'), []);
});

test('the article page wires the picker sheet, the filter count and the scoped zen button', () => {
    const template = fs.readFileSync('templates/article/index.html.twig', 'utf8');
    for (const hook of ['data-sources-open', 'data-sources-sheet', 'data-sources-list', 'data-source-filter-count', 'data-source-zen']) assert.ok(template.includes(hook), hook);
    const list = fs.readFileSync('assets/controllers/article-list.js', 'utf8');
    assert.match(list, /new CustomEvent\('zunaflux:zen-open'/);
    const zen = fs.readFileSync('assets/controllers/zen.js', 'utf8');
    assert.match(zen, /addEventListener\('zunaflux:zen-open'/);
    assert.match(zen, /searchParams\.set\('zen', '1'\)/);
});
