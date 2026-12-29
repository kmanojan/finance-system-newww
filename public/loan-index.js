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

    const form = dialog.querySelector('.li-summary-range');
    const generate = form.querySelector('button');
    const from = form.elements.due_from;
    const to = form.elements.due_to;
    const preview = document.getElementById('loan-weekly-message');
    const review = dialog.querySelector('.li-principal-review');
    const reviewList = review.querySelector('ul');
    const formatDate = date => new Date(date + 'T00:00:00').toLocaleDateString('en-GB', {
        day: 'numeric', month: 'short', year: 'numeric',
    });
    const copy = dialog.querySelector('[data-loan-summary-copy]');
    const status = dialog.querySelector('[data-loan-summary-status]');
    let request;

    function clearPreview() {
        request?.abort();
        request = null;
        to.min = from.value;
        generate.removeAttribute('aria-disabled');
        preview.value = '';
        preview.parentElement.hidden = true;
        review.hidden = true;
        review.open = false;
        reviewList.replaceChildren();
        copy.disabled = true;
        status.textContent = '';
    }

    open.addEventListener('click', () => {
        clearPreview();
        openModal(dialog.id);
    });

    form.addEventListener('input', clearPreview);
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (generate.hasAttribute('aria-disabled')) return;
        clearPreview();
        const current = new AbortController();
        request = current;
        generate.setAttribute('aria-disabled', 'true');
        status.textContent = 'Checking due dates…';
        const url = new URL(open.dataset.summaryUrl, window.location.href);
        url.searchParams.set('due_from', from.value);
        url.searchParams.set('due_to', to.value);
        url.searchParams.set('include_overdue', form.elements.include_overdue.checked ? '1' : '0');

        try {
            const response = await fetch(url, {
                headers: {'Accept': 'application/json'},
                cache: 'no-store',
                signal: current.signal,
            });
            if (!response.ok) throw new Error('Could not load loan update');
            const result = await response.json();
            if (request !== current || current.signal.aborted) return;
            const conflicts = result.principal_review || [];
            if (conflicts.length) {
                review.querySelector('[data-review-count]').textContent = conflicts.length;
                for (const loan of conflicts) {
                    const item = document.createElement('li');
                    const link = document.createElement('a');
                    link.href = '/loans/' + encodeURIComponent(loan.loan_id);
                    link.target = '_blank';
                    link.rel = 'noopener';
                    link.textContent = loan.loan_code;
                    item.append(link, ' · Principal date ' + formatDate(loan.maturity_date)
                        + ' · Next interest ' + formatDate(loan.next_interest_due));
                    reviewList.append(item);
                }
                review.hidden = false;
            }
            if (result.count === 0) {
                status.textContent = conflicts.length ? 'No payments to copy. Check the principal dates above.'
                    : 'No matching loans. Try a different date range.';
                return;
            }
            if (typeof result.message !== 'string' || !result.message) throw new Error('Loan update is empty');
            preview.value = result.message;
            preview.parentElement.hidden = false;
            preview.scrollTop = 0;
            copy.disabled = false;
            status.textContent = result.count + (result.count === 1 ? ' loan' : ' loans') + ' · Ready to copy.';
        } catch {
            if (request !== current || current.signal.aborted) return;
            status.textContent = 'Could not load the loan update. Check your dates and try again.';
        } finally {
            if (request === current) generate.removeAttribute('aria-disabled');
        }
    });

    copy.addEventListener('click', async () => {
        const current = request;
        try {
            await navigator.clipboard.writeText(preview.value);
            if (request !== current) return;
            status.textContent = 'Copied. Paste the message into WhatsApp.';
        } catch {
            if (request !== current) return;
            preview.focus();
            preview.select();
            status.textContent = 'Message selected. Use your device’s Copy command.';
        }
    });
})();
