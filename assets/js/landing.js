/* Finote landing page: nav on scroll, reveal-on-scroll, savings simulator. */
(function () {
    'use strict';
    const nav = document.querySelector('.lp-nav');
    const onScroll = () => nav.classList.toggle('is-scrolled', window.scrollY > 8);
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();

    const items = document.querySelectorAll('[data-reveal]');
    if (!('IntersectionObserver' in window)) {
        items.forEach((el) => el.classList.add('is-visible'));
    } else {
        const io = new IntersectionObserver((entries) => entries.forEach((en) => {
            if (!en.isIntersecting) return;
            en.target.classList.add('is-visible');
            io.unobserve(en.target);
        }), { threshold: 0.12 });
        items.forEach((el) => io.observe(el));
    }

    const range = document.getElementById('lp-range');
    if (range && window.Finote) {
        const $ = (s) => document.querySelector(s);
        const bars = document.querySelectorAll('.lp-sim__bars i');
        const TARGET = 10000000;
        const run = () => {
            const v = Number(range.value), max = Number(range.max), min = Number(range.min);
            const months = Math.ceil(TARGET / v);
            range.style.setProperty('--v', (v - min) / (max - min) * 100 + '%');
            $('[data-sim-month]').textContent = Finote.rp(v);
            $('[data-sim-year]').textContent = Finote.rp(v * 12);
            $('[data-sim-note]').textContent = Finote.t('A {price} laptop in {n} months.', { price: Finote.rp(TARGET), n: months });
            bars.forEach((b) => {
                const m = Number(b.dataset.m);
                b.style.setProperty('--h', m / 12 * v / max * 100 + '%');
                b.classList.toggle('is-goal', m >= months);
            });
        };
        range.addEventListener('input', run);
        run();
    }
})();
