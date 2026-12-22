/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Armory talent spec switching.
 */
(() => {
    const buttons = document.querySelectorAll('.cms-armory__spec');
    const panels = document.querySelectorAll('.cms-armory__spec-panel');
    if (buttons.length === 0) {
        return;
    }

    const show = (spec) => {
        buttons.forEach((button) => {
            const selected = button.dataset.spec === spec;
            button.classList.toggle('is-active', selected);
            button.setAttribute('aria-selected', String(selected));
        });
        panels.forEach((panel) => panel.classList.toggle('is-hidden', panel.dataset.specPanel !== spec));
    };

    buttons.forEach((button) => button.addEventListener('click', () => show(button.dataset.spec)));
})();
