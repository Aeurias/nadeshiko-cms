/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Fallback art for armory icons whose file is missing upstream.
 */
(() => {
    const fallbackIcon = 'https://wow.zamimg.com/images/wow/icons/medium/inv_misc_questionmark.jpg';

    const applyFallback = (element) => {
        if (element instanceof HTMLImageElement) {
            element.src = fallbackIcon;
            return;
        }
        element.style.backgroundImage = `url('${fallbackIcon}')`;
    };

    document.querySelectorAll('.js-armory-icon').forEach((element) => {
        if (element instanceof HTMLImageElement) {
            // A deferred script runs after parsing, so an icon may already
            // have failed before its error listener could be attached.
            if (element.complete && element.naturalWidth === 0) {
                applyFallback(element);
                return;
            }
            element.addEventListener('error', () => applyFallback(element), { once: true });
            return;
        }

        const source = /url\(["']?(.+?)["']?\)/.exec(getComputedStyle(element).backgroundImage);
        if (source === null) {
            return;
        }
        const probe = new Image();
        probe.addEventListener('error', () => applyFallback(element), { once: true });
        probe.src = source[1];
    });
})();
