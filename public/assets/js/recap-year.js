(() => {
    'use strict';
    for (const month of document.querySelectorAll('.year-month')) {
        const detail = month.querySelector('[data-year-detail]');
        const days = Array.from(month.querySelectorAll('[data-year-day]'));
        // Tab once per month. Arrow keys move among the recorded days.
        days.forEach((day, index) => {
            day.tabIndex = index ? -1 : 0;
            const show = () => { detail.textContent = day.dataset.yearDay; };
            day.addEventListener('focus', show);
            day.addEventListener('pointerenter', show);
            day.addEventListener('keydown', (event) => {
                const next = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: days.length - 1 }[event.key];
                if (next === undefined || !days[next]) return;
                event.preventDefault();
                day.tabIndex = -1;
                days[next].tabIndex = 0;
                days[next].focus();
            });
        });
    }
})();
