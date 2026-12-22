import test from 'node:test';
import assert from 'node:assert/strict';
import { mountBudgetCopy } from '../../public/js/monita/pencairan-budget-copy.js';

function fixture(rows) {
    let click;
    const classes = new Set();
    const button = { disabled: false, addEventListener: (event, handler) => { click = handler; } };
    const status = {
        textContent: '',
        classList: { add: (value) => classes.add(value), remove: (value) => classes.delete(value) },
    };
    const table = { querySelectorAll: () => rows };
    const elements = {
        '[data-budget-copy]': button,
        '[data-budget-copy-status]': status,
        '.dashboard-budget-table': table,
    };
    mountBudgetCopy({ querySelector: (selector) => elements[selector] });
    return { button, status, classes, click: () => click() };
}

function row(...cells) {
    return { cells: cells.map(([textContent, colSpan = 1]) => ({ textContent, colSpan })) };
}

function mockClipboard(t, clipboard) {
    const original = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { clipboard } });
    t.after(() => {
        if (original) Object.defineProperty(globalThis, 'navigator', original);
        else delete globalThis.navigator;
    });
}

test('copies all rows with headers, escaped values and aligned total', async (t) => {
    const copied = [];
    mockClipboard(t, { writeText: async (value) => copied.push(value) });
    const view = fixture([
        row(['Unit'], ['DRK'], ['Saldo']),
        row(['Unit\t"A"'], ['DRK1'], ['Rp 1.000,00']),
        row(['=rumus'], ['DRK2'], ['-Rp 500,00']),
        row(['Total', 2], ['Rp 500,00']),
    ]);
    await view.click();
    assert.equal(copied[0], 'Unit\tDRK\tSaldo\r\n"Unit\t""A"""\tDRK1\tRp 1.000,00\r\n\'=rumus\tDRK2\t\'-Rp 500,00\r\nTotal\t\tRp 500,00');
    assert.match(view.status.textContent, /berhasil disalin/);
    assert.ok(view.classes.has('text-success'));
    assert.equal(view.button.disabled, false);
});

test('reports denied or unavailable clipboard and permits retry', async (t) => {
    let denied = true;
    mockClipboard(t, { writeText: async () => { if (denied) throw new Error('Denied'); } });
    const view = fixture([row(['Data'])]);
    await view.click();
    assert.match(view.status.textContent, /Gagal menyalin/);
    assert.ok(view.classes.has('text-danger'));
    assert.equal(view.button.disabled, false);
    denied = false;
    await view.click();
    assert.ok(view.classes.has('text-success'));
    assert.equal(view.classes.has('text-danger'), false);
    globalThis.navigator.clipboard = undefined;
    await view.click();
    assert.match(view.status.textContent, /Gagal menyalin/);
});
