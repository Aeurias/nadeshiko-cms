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

    const KEY_TARGETS = {
        ArrowRight: (index, count) => (index + 1) % count,
        ArrowDown: (index, count) => (index + 1) % count,
        ArrowLeft: (index, count) => (index - 1 + count) % count,
        ArrowUp: (index, count) => (index - 1 + count) % count,
        Home: () => 0,
        End: (index, count) => count - 1
    };

    const targetFor = (key, index, count) => {
        const pick = KEY_TARGETS[key];
        return pick ? pick(index, count) : null;
    };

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
            const target = targetFor(event.key, index, buttons.length);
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
