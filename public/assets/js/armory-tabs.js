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
    const prefetched = new Map();

    const fetchPage = (url) =>
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' } }).then((response) => {
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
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
        for (const src of scriptSrcs) {
            loadScript(src);
        }
        for (const src of [
            '/assets/js/armory-icons.js',
            '/assets/js/armory-tooltips.js',
            '/assets/js/armory-stats.js',
            '/assets/js/armory-specs.js',
        ]) {
            if (!scriptSrcs.includes(src)) {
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
        current.replaceWith(next);
        document.title = doc.title;
        if (push) {
            history.pushState({}, '', url);
        }
        window.scrollTo(0, 0);
        initPageScripts(scriptSrcs);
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
