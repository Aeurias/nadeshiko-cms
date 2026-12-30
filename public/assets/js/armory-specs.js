/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Armory talent spec switching.
 */
(() => {
    const nextTabTarget = (key, index, count, vertical) => {
        if (window.CmsTabNavigation && typeof window.CmsTabNavigation.target === 'function') {
            return window.CmsTabNavigation.target(key, index, count, vertical);
        }
        const steps = vertical
            ? { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }
            : { ArrowRight: 1, ArrowLeft: -1 };
        if (Object.prototype.hasOwnProperty.call(steps, key)) {
            return (index + steps[key] + count) % count;
        }
        if (key === 'Home') return 0;
        if (key === 'End') return count - 1;
        return null;
    };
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

    const bindKeydown = (button, index) => {
        button.addEventListener('keydown', (event) => {
            const target = nextTabTarget(event.key, index, buttons.length, true);
            if (target === null) {
                return;
            }
            event.preventDefault();
            show(buttons[target].dataset.spec);
            buttons[target].focus();
        });
    };

    buttons.forEach((button) => {
        button.tabIndex = button.classList.contains('is-active') ? 0 : -1;
    });

    buttons.forEach((button, index) => {
        button.addEventListener('click', () => show(button.dataset.spec));
        bindKeydown(button, index);
    });
})();
