/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Instant tab switching on the armory character pages: the tabs are
 * fetched ahead (on hover/focus and when the browser is idle) and
 * swapped into the page without a full reload. Any failure falls
 * back to a normal navigation.
 */
(() => {
    // The page scripts re-run after each swap; keep one instance.
    if (window.__armoryTabsInit === true) {
        return;
    }
    window.__armoryTabsInit = true;
    const prefetched = new Map();
    // Parks the 3D viewer's container while another tab is shown.
    const modelHolder = document.createElement('div');
    modelHolder.hidden = true;
    document.body.append(modelHolder);
    window.addEventListener('pagehide', (event) => {
        // A page entering the back/forward cache must keep its viewer,
        // or Back restores a permanently frozen preview.
        if (!event.persisted) {
            window.__armoryViewerDispose?.();
        }
    });

    const fetchPage = (url) =>
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' } }).then((response) => {
            if (!response.ok || new URL(response.url).origin !== window.location.origin
                || !(response.headers.get('content-type') ?? '').includes('text/html')) {
                throw new Error(`unusable response for ${url}`);
            }
            return response.text();
        });

    const preload = (url) => {
        if (!prefetched.has(url)) {
            const promise = fetchPage(url).catch((error) => {
                prefetched.delete(url);
                throw error;
            });
            prefetched.set(url, promise);
            // Warm the page's scripts, styles and icons too, so the swap
            // does not have to fetch them.
            promise.then(() => window.__armoryWarm?.(url)).catch(() => {});
        }
        return prefetched.get(url);
    };

    const loadScript = (src) => {
        const script = document.createElement('script');
        script.src = src;
        script.defer = true;
        document.body.append(script);
    };

    const initPageScripts = (scriptSrcs) => {
        const known = new Set(scriptSrcs.map((src) => src.split('?')[0]));
        for (const src of scriptSrcs) {
            loadScript(src);
        }
        for (const src of [
            '/assets/js/armory-icons.js',
            '/assets/js/armory-tooltips.js',
            '/assets/js/armory-stats.js',
            '/assets/js/armory-specs.js',
        ]) {
            if (!known.has(src)) {
                loadScript(src);
            }
        }
    };

    const swapPage = (html, url, push) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const next = doc.querySelector('.cms-armory');
        const current = document.querySelector('.cms-armory');
        if (next === null || current === null) {
            window.location.href = url;
            return;
        }
        // Capture before replaceWith moves the node out of the parsed
        // document; afterwards it can no longer be queried there.
        const scriptSrcs = [...next.querySelectorAll('script[src]')].map((script) => script.getAttribute('src'));
        // Keep the live 3D viewer across swaps: park its container, put
        // it back when the next page has one, and skip re-loading the
        // viewer bundle then. One WebGL context, no reload, instant 3D.
        const targetModel = next.querySelector('#model');
        const keptModel = current.querySelector('#model') ?? modelHolder.querySelector('#model');
        if (keptModel !== null) {
            modelHolder.append(keptModel);
            window.__armoryViewerPause?.();
        }
        const reuseViewer = targetModel !== null && keptModel !== null;
        if (reuseViewer) {
            targetModel.replaceWith(keptModel);
            window.__armoryViewerResume?.();
        }
        current.replaceWith(next);
        document.title = doc.title;
        if (push) {
            history.pushState({}, '', url);
        }
        window.scrollTo(0, 0);
        window.__cmsResponsiveRefresh?.();
        initPageScripts(reuseViewer ? scriptSrcs.filter((src) => !src.includes('wotlk-armory.js')) : scriptSrcs);
        // The focused tab was inside the replaced subtree; put focus
        // back on the active tab so keyboard users stay oriented.
        next.querySelector('a.cms-armory__tab[aria-current="page"]')?.focus({ preventScroll: true });
    };

    const navigate = async (url, push) => {
        try {
            const html = await (prefetched.get(url) ?? fetchPage(url));
            swapPage(html, url, push);
        } catch {
            window.location.href = url;
        }
    };

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a.cms-armory__tab');
        if (link === null || event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) {
            return;
        }
        if (link.getAttribute('aria-current') === 'page' || link.href === window.location.href) {
            return;
        }
        event.preventDefault();
        void navigate(link.href, true);
    });

    const preloadFrom = (event) => {
        const link = event.target.closest('a.cms-armory__tab');
        if (link !== null) {
            preload(link.href).catch(() => {});
        }
    };
    document.addEventListener('mouseover', preloadFrom);
    document.addEventListener('focusin', preloadFrom);

    window.addEventListener('popstate', () => {
        void navigate(window.location.href, false);
    });

    const idle = window.requestIdleCallback ?? ((callback) => window.setTimeout(callback, 1500));
    idle(() => {
        if (navigator.connection?.saveData) {
            return;
        }
        document.querySelectorAll('a.cms-armory__tab').forEach((link) => {
            if (link.href !== window.location.href) {
                preload(link.href).catch(() => {});
            }
        });
    }, { timeout: 3000 });
})();
