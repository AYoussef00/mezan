import { test } from 'node:test';
import assert from 'node:assert/strict';

import { compareItems, fileExplorer, matchesSearch, nextIndex } from '../../resources/js/file-explorer.js';

/** An explorer whose $wire records calls; `outcome` picks the upload callback that fires. */
function explorerWith(outcome, options = { canManage: true }) {
    const calls = [];
    const explorer = fileExplorer(options);

    explorer.$wire = {
        uploadMultiple(name, files, finish, error, progress, cancelled, append) {
            calls.push({ name, files, append });
            progress({ detail: { progress: 40 } });
            calls.push({ progress: explorer.progress, uploading: explorer.uploading });
            explorer.finished = { finish, error }[outcome]();
        },
        uploadFiles() {
            calls.push('uploadFiles');

            return Promise.resolve();
        },
    };

    return { explorer, calls };
}

test('chosen files are staged as a fresh batch, then saved', async () => {
    const { explorer, calls } = explorerWith('finish');
    explorer.upload(['a.pdf', 'b.pdf']);
    await explorer.finished;

    assert.deepEqual(calls, [
        { name: 'newFiles', files: ['a.pdf', 'b.pdf'], append: false },
        { progress: 40, uploading: true },
        'uploadFiles',
    ]);
    assert.equal(explorer.uploading, false);
    assert.equal(explorer.uploadFailed, false);
});

test('a failed transfer is reported and saves nothing', () => {
    const { explorer, calls } = explorerWith('error');
    explorer.upload(['a.pdf']);

    assert.equal(calls.includes('uploadFiles'), false);
    assert.equal(explorer.uploading, false);
    assert.equal(explorer.uploadFailed, true);
});

test('viewers cannot upload', () => {
    const { explorer, calls } = explorerWith('finish', { canManage: false });
    explorer.upload(['a.pdf']);

    assert.deepEqual(calls, []);
});

const item = (name, overrides = {}) => ({ kind: 'file', name, type: 'PDF', modified: 0, size: 0, ...overrides });
const names = (items, sort) => [...items].sort((a, b) => compareItems(a, b, sort)).map(({ name }) => name);

test('folders stay above files in either direction', () => {
    const items = [item('a.pdf'), item('z', { kind: 'folder' })];

    assert.deepEqual(names(items, { by: 'name', dir: 'asc' }), ['z', 'a.pdf']);
    assert.deepEqual(names(items, { by: 'name', dir: 'desc' }), ['z', 'a.pdf']);
});

test('names sort by number, not digit by digit', () => {
    assert.deepEqual(names([item('scan 10'), item('scan 2')]), ['scan 2', 'scan 10']);
});

test('size and date sort numerically and fall back to the name', () => {
    const items = [item('c', { size: 9 }), item('b', { size: 100 }), item('a', { size: 100 })];

    assert.deepEqual(names(items, { by: 'size', dir: 'asc' }), ['c', 'a', 'b']);
    assert.deepEqual(names([item('new', { modified: 2 }), item('old', { modified: 1 })], { by: 'modified' }), ['old', 'new']);
});

test('search ignores case and outer spaces', () => {
    assert.equal(matchesSearch('Invoice-2026.PDF', ' invoice '), true);
    assert.equal(matchesSearch('عقد الإيجار.pdf', 'عقد'), true);
    assert.equal(matchesSearch('Invoice.pdf', 'contract'), false);
    assert.equal(matchesSearch('Invoice.pdf', ''), true);
});

test('left and right swap in right-to-left layouts', () => {
    const at = { index: 1, count: 3 };

    assert.equal(nextIndex('ArrowRight', at), 2);
    assert.equal(nextIndex('ArrowRight', { ...at, rtl: true }), 0);
    assert.equal(nextIndex('ArrowLeft', { ...at, rtl: true }), 2);
});

test('up and down move by a row and stop at the edges', () => {
    assert.equal(nextIndex('ArrowDown', { index: 1, count: 8, columns: 4 }), 5);
    assert.equal(nextIndex('ArrowDown', { index: 6, count: 8, columns: 4 }), 6);
    assert.equal(nextIndex('ArrowUp', { index: 1, count: 8, columns: 4 }), 1);
});

test('the first key press with nothing selected lands on an end', () => {
    assert.equal(nextIndex('ArrowDown', { index: -1, count: 3 }), 0);
    assert.equal(nextIndex('End', { index: -1, count: 3 }), 2);
    assert.equal(nextIndex('ArrowDown', { index: -1, count: 0 }), null);
    assert.equal(nextIndex('a', { index: 0, count: 3 }), null);
});
