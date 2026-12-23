/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Stat group tabs on the armory character page.
 */
(() => {
    const buttons = [...document.querySelectorAll('[data-stat]')];
    if (buttons.length === 0) {
        return;
    }

    const show = (button) => {
        const group = button.closest('.cms-armory__stats');
        if (!group) {
            return;
        }
        group.querySelectorAll('[data-stat]').forEach((other) => {
            const selected = other === button;
            other.classList.toggle('is-active', selected);
            other.setAttribute('aria-selected', String(selected));
            other.tabIndex = selected ? 0 : -1;
        });
        group.querySelectorAll('[data-stat-panel]').forEach((panel) => {
            panel.classList.toggle('is-hidden', panel.dataset.statPanel !== button.dataset.stat);
        });
    };

    buttons.forEach((button) => {
        button.tabIndex = button.classList.contains('is-active') ? 0 : -1;
    });

    buttons.forEach((button, index) => {
        button.addEventListener('click', () => show(button));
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
                show(target);
                target.focus();
            }
        });
    });
})();
