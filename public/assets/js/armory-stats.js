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

    const handleKeydown = (event, index) => {
        const target = window.CmsTabNavigation.target(event.key, index, buttons.length, true);
        if (target === null) {
            return;
        }
        event.preventDefault();
        show(buttons[target]);
        buttons[target].focus();
    };

    buttons.forEach((button, index) => {
        button.tabIndex = button.classList.contains('is-active') ? 0 : -1;
        button.addEventListener('click', () => show(button));
        button.addEventListener('keydown', (event) => handleKeydown(event, index));
    });
})();
