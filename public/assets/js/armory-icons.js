/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Fallback art for armory icons whose file is missing upstream.
 */
(() => {
    const fallbackIcon = '/assets/armory/icons/inv_misc_questionmark.webp';

    const applyFallback = (element) => {
        if (element instanceof HTMLImageElement) {
            element.src = fallbackIcon;
            return;
        }
        element.style.backgroundImage = `url('${fallbackIcon}')`;
    };

    const needsImmediateFallback = (image) =>
        image.complete && image.naturalWidth === 0;

    const bindImageFallback = (element) => {
        if (needsImmediateFallback(element)) {
            applyFallback(element);
            return;
        }
        element.addEventListener('error', () => applyFallback(element), { once: true });
    };

    const probeBackground = (element) => {
        const source = /url\(["']?(.+?)["']?\)/.exec(getComputedStyle(element).backgroundImage);
        if (source === null) {
            return;
        }
        const probe = new Image();
        probe.addEventListener('error', () => applyFallback(element), { once: true });
        probe.src = source[1];
    };

    document.querySelectorAll('.js-armory-icon').forEach((element) => {
        if (element instanceof HTMLImageElement) {
            // A deferred script runs after parsing, so an icon may already
            // have failed before its error listener could be attached.
            bindImageFallback(element);
            return;
        }
        probeBackground(element);
    });
})();
