/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Brief cooldown after clicking a download source link.
 */
(() => {
    const cooldownMs = 5000;
    const links = document.querySelectorAll('.cms-download-source');
    if (links.length === 0) {
        return;
    }

    links.forEach((link) => {
        const label = link.querySelector('[data-download-source-label]') ?? link.querySelector('span');
        const originalLabel = label?.textContent ?? '';

        link.addEventListener('click', (event) => {
            if (link.dataset.coolingDown === 'true') {
                event.preventDefault();
                return;
            }

            link.dataset.coolingDown = 'true';
            link.setAttribute('aria-disabled', 'true');
            link.classList.add('is-cooling-down');
            if (label) {
                label.textContent = 'Download starting…';
            }

            window.setTimeout(() => {
                delete link.dataset.coolingDown;
                link.removeAttribute('aria-disabled');
                link.classList.remove('is-cooling-down');
                if (label) {
                    label.textContent = originalLabel;
                }
            }, cooldownMs);
        });
    });
})();
