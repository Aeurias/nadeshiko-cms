/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Prefetches a page when a link to it is hovered or focused: the HTML
 * first, then the scripts, stylesheets and icons it loads, so the click
 * renders without waiting. Each URL is fetched at most once, and
 * nothing runs on a data-saver connection.
 *
 * Links that change state (sign out) or leave the site are skipped, and
 * a link can opt out with data-no-prefetch. The 3D model data comes
 * from the viewer's own code at runtime, so it is only warmed once the
 * page is actually opened.
 *
 * It also exposes the shared HTML response guard and tablist keyboard
 * target lookup used by the other browser scripts.
 */
(() => {
    // The page scripts re-run after each armory tab swap; keep one instance.
    if (window.__armoryPrefetchInit === true) {
        return;
    }
    window.__armoryPrefetchInit = true;
    const seen = new Set();
    const saveData = navigator.connection?.saveData === true;
    const skipped = /\/(auth\/logout|logout|sign-out)(\/|$)/;
    const skippedPaths = ['/profile/data-export', '/auth/oauth/steam/start'];

    const prefetch = (url, as) => {
        if (saveData || seen.has(url)) {
            return;
        }
        seen.add(url);
        const link = document.createElement('link');
        link.rel = 'prefetch';
        link.href = url;
        if (as !== undefined) {
            link.as = as;
        }
        document.head.append(link);
    };

    let imageBudget = 20;

    const hasHtmlType = (response) => (response.headers.get('content-type') ?? '').includes('text/html');

    const isSameOrigin = (response) => new URL(response.url).origin === window.location.origin;

    function isUsablePageResponse(response) {
        return response.ok && isSameOrigin(response) && hasHtmlType(response);
    }

    window.__cmsUsablePageResponse = isUsablePageResponse;

    var HORIZONTAL_STEPS = {
        ArrowRight: 1,
        ArrowLeft: -1
    };
    var ALL_ARROW_STEPS = {
        ArrowRight: 1,
        ArrowDown: 1,
        ArrowLeft: -1,
        ArrowUp: -1
    };

    function tabOffsetTarget(steps, key, index, count) {
        var step = steps[key];
        if (step === undefined) {
            return null;
        }
        return (index + step + count) % count;
    }

    function tabEdgeTarget(key, count) {
        if (key === 'Home') {
            return 0;
        }
        if (key === 'End') {
            return count - 1;
        }
        return null;
    }

    function tabTarget(key, index, count, vertical) {
        var offset = tabOffsetTarget(vertical ? ALL_ARROW_STEPS : HORIZONTAL_STEPS, key, index, count);
        return offset === null ? tabEdgeTarget(key, count) : offset;
    }

    window.CmsTabNavigation = { target: tabTarget };

    const warmImage = (image) => {
        if (imageBudget <= 0 || image.getAttribute('loading') === 'lazy') {
            return;
        }
        imageBudget -= 1;
        prefetch(image.getAttribute('src'), 'image');
    };

    const warmDocument = (doc) => {
        doc.querySelectorAll('script[src]').forEach((script) => {
            const src = script.getAttribute('src') || '';
            if (!src.includes('wotlk-armory.js')) {
                prefetch(src, 'script');
            }
        });
        doc.querySelectorAll('link[rel=stylesheet]').forEach((style) => prefetch(style.getAttribute('href'), 'style'));
        doc.querySelectorAll('img[src]').forEach(warmImage);
    };

    window.__armoryWarmHtml = (html) => {
        warmDocument(new DOMParser().parseFromString(html, 'text/html'));
    };

    const warm = async (url) => {
        const response = await fetch(url, { credentials: 'same-origin' });
        if (!isUsablePageResponse(response)) {
            return;
        }
        warmDocument(new DOMParser().parseFromString(await response.text(), 'text/html'));
    };
    window.__armoryWarm = warm;

    const isOptOutLink = (link) =>
        link.dataset.noPrefetch !== undefined
        || link.classList.contains('cms-armory__tab')
        || link.target === '_blank'
        || link.hasAttribute('download');

    const isSkippedPath = (link) =>
        skipped.test(link.pathname) || skippedPaths.includes(link.pathname);

    const isInternalLink = (link) =>
        link.origin === window.location.origin && !isSkippedPath(link);

    const sameDocumentLink = (link) =>
        link.href.split('#')[0] === window.location.href.split('#')[0];

    const shouldSkipLink = (link) =>
        isOptOutLink(link)
        || sameDocumentLink(link)
        || !isInternalLink(link)
        || seen.has(link.href);

    const linkFromEvent = (event) => event.target.closest?.('a[href]') ?? null;

    const fromEvent = (event) => {
        const link = linkFromEvent(event);
        if (link === null || shouldSkipLink(link)) {
            return;
        }
        seen.add(link.href);
        warm(link.href).catch(() => {
            seen.delete(link.href);
        });
    };

    document.addEventListener('mouseover', fromEvent);
    document.addEventListener('focusin', fromEvent);
})();
