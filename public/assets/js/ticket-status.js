document.addEventListener('DOMContentLoaded', () => {
    const status = document.querySelector('select[name="status"]');
    const date = document.querySelector('[data-status-date]');
    const opening = document.querySelector('input[name="occurred_at"]');
    if (date && opening) {
        const updateMinimum = () => { date.min = opening.value.slice(0, 10); };
        updateMinimum();
        opening.addEventListener('change', updateMinimum);
    }
    if (status && date) {
        let manualDate = false;
        date.addEventListener('input', () => { manualDate = true; });
        date.addEventListener('change', () => { manualDate = true; });
        status.addEventListener('change', () => {
            if (!status.disabled && !date.disabled && (!manualDate || !date.value)) {
                date.value = date.dataset.statusToday;
                manualDate = false;
            }
        });
    }
    for (const row of document.querySelectorAll('[data-ticket-edit]')) {
        const interactive = target => target.closest('a,button,input,select,textarea,label');
        row.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || interactive(event.target) || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            if (window.getSelection()?.toString()) return;
            window.location.assign(row.dataset.ticketEdit);
        });
        row.addEventListener('keydown', event => {
            if (event.target !== row || !['Enter', ' '].includes(event.key)) return;
            event.preventDefault();
            window.location.assign(row.dataset.ticketEdit);
        });
    }
});
