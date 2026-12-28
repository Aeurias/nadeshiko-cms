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

    const STEP = {
        ArrowRight: 1,
        ArrowDown: 1,
        ArrowLeft: -1,
        ArrowUp: -1
    };

    const gridTarget = (key, index, count) => {
        const step = STEP[key];
        if (step !== undefined) {
            return (index + step + count) % count;
        }
        if (key === 'Home') {
            return 0;
        }
        if (key === 'End') {
            return count - 1;
        }
        return null;
    };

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
        const target = gridTarget(event.key, index, buttons.length);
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
