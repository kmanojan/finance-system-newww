function syncLoanExpandAll() {
    const toggles = [...document.querySelectorAll('.li-toggle')];
    const expanded = toggles.length > 0 && toggles.every(button => button.getAttribute('aria-expanded') === 'true');
    document.getElementById('btnToggleAll')?.setAttribute('aria-expanded', String(expanded));
    const text = document.getElementById('toggleAllText');
    if (text) text.textContent = expanded ? 'Collapse details' : 'Expand details';
}
function setLoanExpanded(item, expanded) {
    item.classList.toggle('expanded', expanded);
    item.querySelector('.li-toggle').setAttribute('aria-expanded', String(expanded));
    item.querySelector('.li-drawer').hidden = !expanded;
}
function toggleLoanAccordion(id) {
    const item = document.getElementById('loan-item-' + id);
    if (item) setLoanExpanded(item, !item.classList.contains('expanded'));
    syncLoanExpandAll();
}
function toggleAllAccordions() {
    const expand = document.getElementById('btnToggleAll')?.getAttribute('aria-expanded') !== 'true';
    document.querySelectorAll('.li-loan').forEach(item => setLoanExpanded(item, expand));
    syncLoanExpandAll();
}
(() => {
    const filters = document.querySelector('.li-more-filters');
    if (!filters) return;
    const mobile = matchMedia('(max-width: 700px)');
    const hasFilters = [...filters.querySelectorAll('input')].some(input => input.value);
    const sync = () => { filters.open = !mobile.matches || hasFilters; };
    sync();
    mobile.addEventListener('change', sync);
})();

(() => {
    const open = document.querySelector('[data-loan-summary-open]');
    const dialog = document.getElementById('loanWeeklySummaryModal');
    if (!open || !dialog) return;

    const preview = document.getElementById('loan-weekly-message');
    const copy = dialog.querySelector('[data-loan-summary-copy]');
    const status = dialog.querySelector('[data-loan-summary-status]');
    let request;

    open.addEventListener('click', async () => {
        request?.abort();
        const current = new AbortController();
        request = current;
        preview.value = '';
        copy.disabled = true;
        status.textContent = 'Preparing the loan update…';
        openModal(dialog.id);

        try {
            const response = await fetch(open.dataset.summaryUrl, {
                headers: {'Accept': 'application/json'},
                cache: 'no-store',
                signal: current.signal,
            });
            if (!response.ok) throw new Error('Could not load loan update');
            const result = await response.json();
            if (request !== current || current.signal.aborted) return;
            if (typeof result.message !== 'string' || !result.message) throw new Error('Loan update is empty');
            preview.value = result.message;
            copy.disabled = false;
            status.textContent = 'Ready to copy.';
        } catch {
            if (request !== current || current.signal.aborted) return;
            status.textContent = 'Could not load the loan update. Close this window and try again.';
        }
    });

    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(preview.value);
            status.textContent = 'Copied. Paste the message into WhatsApp.';
        } catch {
            preview.focus();
            preview.select();
            status.textContent = 'Message selected. Use your device’s Copy command.';
        }
    });
})();
