(() => {
    const timeline = document.querySelector('[data-timeline-table]');
    if (!timeline) return;

    const batches = [...timeline.querySelectorAll('.timeline-batch-row')].map(row => ({
        row,
        toggle: row.querySelector('.timeline-batch-toggle'),
        details: document.getElementById(`timeline-view-${row.dataset.rfpId}`),
    }));

    function setExpanded(batch, expanded) {
        batch.toggle.setAttribute('aria-expanded', String(expanded));
        batch.toggle.setAttribute('aria-label', `${expanded ? 'Hide' : 'Show'} processing steps for ${batch.toggle.dataset.batchLabel}`);
        batch.toggle.querySelector('[data-toggle-label]').textContent = expanded ? 'Hide steps' : 'View steps';
        batch.row.classList.toggle('is-expanded', expanded);
        batch.details.hidden = batch.row.hidden || !expanded;
    }

    let initialExpanded = null;
    batches.forEach(batch => {
        const isInitiallyExpanded = batch.toggle.getAttribute('aria-expanded') === 'true';
        setExpanded(batch, isInitiallyExpanded);
        if (isInitiallyExpanded && !batch.row.hidden && !initialExpanded) {
            initialExpanded = batch;
        }
        batch.toggle.hidden = false;
        batch.toggle.addEventListener('click', () => {
            const expanded = batch.toggle.getAttribute('aria-expanded') !== 'true';
            setExpanded(batch, expanded);

            const url = new URL(window.location.href);
            if (expanded) {
                url.searchParams.set('selected_rfp', batch.row.dataset.rfpId);
            } else if (url.searchParams.get('selected_rfp') === batch.row.dataset.rfpId) {
                const lastOpen = [...batches].reverse().find(item => !item.row.hidden && item.toggle.getAttribute('aria-expanded') === 'true');
                if (lastOpen) url.searchParams.set('selected_rfp', lastOpen.row.dataset.rfpId);
                else url.searchParams.delete('selected_rfp');
            }
            window.history.replaceState(null, '', url.toString());
        });
    });

})();
