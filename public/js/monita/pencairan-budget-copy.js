import { toTsv } from './pencairan-grid.js';

export function mountBudgetCopy(panel) {
    const button = panel.querySelector('[data-budget-copy]');
    const status = panel.querySelector('[data-budget-copy-status]');
    const table = panel.querySelector('.dashboard-budget-table');

    button.addEventListener('click', async () => {
        status.textContent = '';
        button.disabled = true;
        try {
            if (!navigator.clipboard?.writeText) throw new Error('Clipboard tidak tersedia.');
            const rows = [...table.querySelectorAll('thead tr, tbody tr[data-budget-row], tfoot tr')].map((row) =>
                [...row.cells].flatMap((cell) => {
                    const text = cell.textContent.trim();
                    const safeText = /^[=+\-@]/.test(text) ? `'${text}` : text;
                    return [safeText, ...Array(cell.colSpan - 1).fill('')];
                }));
            await navigator.clipboard.writeText(toTsv(rows));
            status.classList.remove('text-danger');
            status.classList.add('text-success');
            status.textContent = 'Data berhasil disalin. Tempelkan ke Excel.';
        } catch (error) {
            status.classList.remove('text-success');
            status.classList.add('text-danger');
            status.textContent = 'Gagal menyalin. Pilih tabel lalu tekan Ctrl+C atau Cmd+C.';
        } finally {
            button.disabled = false;
        }
    });
}
