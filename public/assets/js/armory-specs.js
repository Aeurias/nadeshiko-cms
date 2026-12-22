/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Armory talent spec switching.
 */
(() => {
    const buttons = [...document.querySelectorAll('[data-spec]')];
    const panels = document.querySelectorAll('[data-spec-panel]');
    if (buttons.length === 0) {
        return;
    }

    const show = (spec) => {
        buttons.forEach((button) => {
            const selected = button.dataset.spec === spec;
            button.classList.toggle('is-active', selected);
            button.setAttribute('aria-selected', String(selected));
            button.tabIndex = selected ? 0 : -1;
        });
        panels.forEach((panel) => panel.classList.toggle('is-hidden', panel.dataset.specPanel !== spec));
    };

    buttons.forEach((button) => {
        button.tabIndex = button.classList.contains('is-active') ? 0 : -1;
    });

    buttons.forEach((button, index) => {
        button.addEventListener('click', () => show(button.dataset.spec));
        button.addEventListener('keydown', (event) => {
            let target = null;
            if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                target = buttons[(index + 1) % buttons.length];
            } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                target = buttons[(index - 1 + buttons.length) % buttons.length];
            } else if (event.key === 'Home') {
                target = buttons[0];
            } else if (event.key === 'End') {
                target = buttons[buttons.length - 1];
            }
            if (target !== null) {
                event.preventDefault();
                show(target.dataset.spec);
                target.focus();
            }
        });
    });
})();
