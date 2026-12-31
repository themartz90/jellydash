document.querySelectorAll('.stats-trend-bars').forEach((chart) => {
    const bars = [...chart.children];
    const labels = bars.map((bar) => bar.querySelector('b'));
    const fitLabels = () => {
        labels.forEach((label) => {
            label.hidden = false;
            label.style.marginLeft = '';
        });
        if (labels.length < 2) return;
        const area = chart.getBoundingClientRect();
        const bounds = labels.map((label) => label.getBoundingClientRect());
        const last = bounds.length - 1;
        const shiftFirst = Math.max(0, area.left - bounds[0].left);
        const shiftLast = Math.min(0, area.right - bounds[last].right);
        if (shiftFirst) labels[0].style.marginLeft = shiftFirst + 'px';
        if (shiftLast) labels[last].style.marginLeft = shiftLast + 'px';
        const lastLeft = bounds[last].left + shiftLast;
        let right = bounds[0].right + shiftFirst;
        for (let index = 1; index < last; index += 1) {
            const fits = bounds[index].left >= right + 12
                && bounds[index].right + 12 <= lastLeft;
            labels[index].hidden = !fits;
            if (fits) right = bounds[index].right;
        }
        labels[last].hidden = lastLeft < right + 12;
    };
    const detail = chart.nextElementSibling;
    bars.forEach((bar) => {
        const show = () => { detail.textContent = bar.getAttribute('data-trend-detail') || bar.getAttribute('aria-label'); };
        bar.addEventListener('focus', show);
        bar.addEventListener('pointerenter', show);
        bar.addEventListener('click', show);
    });
    new ResizeObserver(fitLabels).observe(chart);
    document.fonts.ready.then(fitLabels);
    fitLabels();
});

document.querySelectorAll('[data-stats-heatmap]').forEach((heatmap) => {
    const detail = heatmap.querySelector('[data-heatmap-output]');
    if (!detail) return;
    heatmap.querySelectorAll('[data-heatmap-cell]').forEach((cell) => {
        const show = () => {
            const text = cell.getAttribute('data-heatmap-detail') || cell.getAttribute('aria-label') || '';
            if (text) detail.textContent = text;
        };
        cell.addEventListener('focus', show);
        cell.addEventListener('pointerenter', show);
        cell.addEventListener('click', show);
    });
});
