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

    const isUsablePageResponse = (response) => {
        if (typeof window.__cmsUsablePageResponse === 'function') {
            return window.__cmsUsablePageResponse(response);
        }
        return response.ok
            && new URL(response.url).origin === window.location.origin
            && (response.headers.get('content-type') ?? '').includes('text/html');
    };

    const fetchPage = (url) =>
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' } }).then((response) => {
            if (!isUsablePageResponse(response)) {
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
        script.async = false;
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

    const extractArmoryPage = (html) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return { doc, next: doc.querySelector('.cms-armory') };
    };

    const scriptSources = (next) => [...next.querySelectorAll('script[src]')].map((script) => script.getAttribute('src'));

    const parkModelViewer = (current) => {
        const keptModel = current.querySelector('#model') ?? modelHolder.querySelector('#model');
        if (keptModel !== null) {
            modelHolder.append(keptModel);
            window.__armoryViewerPause?.();
        }
        return keptModel;
    };

    const restoreModelViewer = (next, keptModel) => {
        const targetModel = next.querySelector('#model');
        const reuseViewer = targetModel !== null && keptModel !== null;
        if (reuseViewer) {
            targetModel.replaceWith(keptModel);
            window.__armoryViewerResume?.();
        }
        return reuseViewer;
    };

    const scriptsToLoad = (scriptSrcs, reuseViewer) => {
        if (!reuseViewer) {
            return scriptSrcs;
        }
        return scriptSrcs.filter((src) => !src.includes('wotlk-armory.js'));
    };

    const focusActiveTab = (next) => {
        next.querySelector('a.cms-armory__tab[aria-current="page"]')?.focus({ preventScroll: true });
    };

    const armoryPageUsable = (next, current) => next !== null && current !== null;

    const pushHistoryIf = (push, url) => {
        if (push) {
            history.pushState({}, '', url);
        }
    };

    const swapPage = (html, url, push) => {
        const { doc, next } = extractArmoryPage(html);
        const current = document.querySelector('.cms-armory');
        if (!armoryPageUsable(next, current)) {
            window.location.href = url;
            return;
        }
        // Capture before replaceWith moves the node out of the parsed
        // document; afterwards it can no longer be queried there.
        const scriptSrcs = scriptSources(next);
        // Keep the live 3D viewer across swaps: park its container, put
        // it back when the next page has one, and skip re-loading the
        // viewer bundle then. One WebGL context, no reload, instant 3D.
        const keptModel = parkModelViewer(current);
        const reuseViewer = restoreModelViewer(next, keptModel);
        current.replaceWith(next);
        document.title = doc.title;
        pushHistoryIf(push, url);
        window.scrollTo(0, 0);
        window.__cmsResponsiveRefresh?.();
        initPageScripts(scriptsToLoad(scriptSrcs, reuseViewer));
        // The focused tab was inside the replaced subtree; put focus
        // back on the active tab so keyboard users stay oriented.
        focusActiveTab(next);
    };

    const navigate = async (url, push) => {
        try {
            const html = await (prefetched.get(url) ?? fetchPage(url));
            swapPage(html, url, push);
        } catch {
            window.location.href = url;
        }
    };

    const tabLinkFromEvent = (event) => event.target.closest?.('a.cms-armory__tab') ?? null;

    const isPlainClick = (event) =>
        !event.metaKey && !event.ctrlKey && !event.shiftKey && event.button === 0;

    const isCurrentTab = (link) =>
        link.getAttribute('aria-current') === 'page' || link.href === window.location.href;

    const handleTabClick = (event) => {
        const link = tabLinkFromEvent(event);
        if (link === null || !isPlainClick(event) || isCurrentTab(link)) {
            return;
        }
        event.preventDefault();
        void navigate(link.href, true);
    };

    document.addEventListener('click', handleTabClick);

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
