import { test } from 'node:test';
import assert from 'node:assert/strict';

import { compareItems, fileExplorer, nextIndex, passesFilters } from '../../resources/js/file-explorer.js';

/** An explorer whose $wire records calls; `outcome` picks the upload callback that fires. */
function explorerWith(outcome, options = { canUpload: true }, saved = true) {
    const calls = [];
    const explorer = fileExplorer(options);

    explorer.$wire = {
        uploadMultiple(name, files, finish, error, progress, cancelled, append) {
            calls.push({ name, files, append });
            progress({ detail: { progress: 40 } });
            calls.push({ progress: explorer.transfer.progress, state: explorer.transfer.state });
            ({ finish, error })[outcome]();
        },
        uploadFiles() {
            calls.push('uploadFiles');

            return Promise.resolve(saved);
        },
    };

    return { explorer, calls };
}

const settled = () => new Promise((resolve) => setTimeout(resolve));

test('chosen files are staged as a fresh batch, then saved', async () => {
    const { explorer, calls } = explorerWith('finish');
    explorer.upload([{ name: 'a.pdf' }, { name: 'b.pdf' }]);
    await settled();

    assert.deepEqual(calls, [
        { name: 'newFiles', files: [{ name: 'a.pdf' }, { name: 'b.pdf' }], append: false },
        { progress: 40, state: 'uploading' },
        'uploadFiles',
    ]);
    assert.equal(explorer.transfer.state, 'done');
    assert.deepEqual(explorer.transfer.files, ['a.pdf', 'b.pdf']);
});

test('files refused by validation are reported as rejected', async () => {
    const { explorer } = explorerWith('finish', { canUpload: true }, null);
    explorer.upload([{ name: 'a.exe' }]);
    await settled();

    assert.equal(explorer.transfer.state, 'rejected');
});

test('a failed transfer is reported and saves nothing', () => {
    const { explorer, calls } = explorerWith('error');
    explorer.upload([{ name: 'a.pdf' }]);

    assert.equal(calls.includes('uploadFiles'), false);
    assert.equal(explorer.transfer.state, 'failed');
});

test('a batch dropped during an upload waits its turn', async () => {
    const { explorer, calls } = explorerWith('finish');
    explorer.upload([{ name: 'a.pdf' }]);
    explorer.upload([{ name: 'b.pdf' }]);
    assert.equal(calls.filter((call) => call.files).length, 1);
    await settled();

    assert.deepEqual(calls.filter((call) => call.files).map((call) => call.files[0].name), ['a.pdf', 'b.pdf']);
    assert.equal(explorer.transfer.state, 'done');
});

test('viewers cannot upload', () => {
    const { explorer, calls } = explorerWith('finish', { canUpload: false });
    explorer.upload([{ name: 'a.pdf' }]);

    assert.deepEqual(calls, []);
});

const item = (name, overrides = {}) => ({ kind: 'file', group: 'pdf', name, modified: 0, size: 0, ...overrides });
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
    assert.equal(passesFilters(item('Invoice-2026.PDF'), { search: ' invoice ' }), true);
    assert.equal(passesFilters(item('عقد الإيجار.pdf'), { search: 'عقد' }), true);
    assert.equal(passesFilters(item('Invoice.pdf'), { search: 'contract' }), false);
    assert.equal(passesFilters(item('Invoice.pdf')), true);
});

test('the type and modified chips narrow the list together', () => {
    const now = new Date(2026, 11, 28, 14);
    const at = (...date) => new Date(...date).getTime() / 1000;
    const today = item('a', { modified: at(2026, 11, 28, 0, 5) });
    const yesterday = item('b', { modified: at(2026, 11, 27, 23, 55) });

    assert.equal(passesFilters(today, { type: 'image' }, now), false);
    assert.equal(passesFilters(today, { type: 'pdf', modified: '1' }, now), true);
    assert.equal(passesFilters(yesterday, { modified: '1' }, now), false);
    assert.equal(passesFilters(yesterday, { modified: '7' }, now), true);
});

// Two folders on one row above three files on the next.
const boxes = [{ x: 100, y: 0 }, { x: 300, y: 0 }, { x: 100, y: 80 }, { x: 200, y: 80 }, { x: 300, y: 80 }];

test('left and right swap in right-to-left layouts', () => {
    assert.equal(nextIndex('ArrowRight', boxes, 1), 2);
    assert.equal(nextIndex('ArrowRight', boxes, 1, true), 0);
    assert.equal(nextIndex('ArrowLeft', boxes, 1, true), 2);
    assert.equal(nextIndex('ArrowRight', boxes, 4), 4);
});

test('up and down go to the nearest item in the next row and stop at the edges', () => {
    assert.equal(nextIndex('ArrowDown', boxes, 1), 4);
    assert.equal(nextIndex('ArrowUp', boxes, 2), 0);
    assert.equal(nextIndex('ArrowDown', boxes, 3), 3);
    assert.equal(nextIndex('ArrowUp', boxes, 0), 0);
});

test('the first key press with nothing selected lands on an end', () => {
    assert.equal(nextIndex('ArrowDown', boxes, -1), 0);
    assert.equal(nextIndex('End', boxes, -1), 4);
    assert.equal(nextIndex('ArrowDown', [], -1), null);
    assert.equal(nextIndex('a', boxes, 0), null);
});
