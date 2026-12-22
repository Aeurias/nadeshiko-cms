/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Keeps the armory tooltips inside the viewport and flips them below
 * the trigger when there is not enough room above.
 */
(() => {
    const triggers = document.querySelectorAll('.cms-armory__slot, .cms-armory__talent-wrap');
    if (triggers.length === 0) {
        return;
    }

    const edge = 8;

    const place = (trigger) => {
        const tooltip = trigger.querySelector('.cms-armory__tooltip');
        if (!tooltip) {
            return;
        }

        tooltip.classList.add('is-positioned');
        const triggerRect = trigger.getBoundingClientRect();
        const width = tooltip.offsetWidth;
        const height = tooltip.offsetHeight;
        const centred = triggerRect.left + triggerRect.width / 2 - width / 2;
        const maximum = Math.max(edge, window.innerWidth - width - edge);
        const left = Math.min(Math.max(centred, edge), maximum);

        tooltip.style.setProperty('--cms-tooltip-x', `${Math.round(left - triggerRect.left)}px`);
        tooltip.classList.toggle('is-below', triggerRect.top < height + edge);
    };

    triggers.forEach((trigger) => {
        trigger.addEventListener('mouseenter', () => place(trigger));
        trigger.addEventListener('focusin', () => place(trigger));
    });
})();
