/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Copy a command from the server commands page to the clipboard.
 */
(() => {
    const buttons = document.querySelectorAll('.cms-command-copy');
    if (buttons.length === 0) {
        return;
    }

    const resetDelay = 1600;

    const copyWithFallback = (text) => {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'absolute';
        textarea.style.left = '-9999px';
        document.body.appendChild(textarea);
        textarea.select();
        try {
            return document.execCommand('copy');
        } finally {
            document.body.removeChild(textarea);
        }
    };

    const writeText = (text) => {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text).catch(() => {
                if (!copyWithFallback(text)) {
                    throw new Error('Copy failed');
                }
            });
        }

        if (!copyWithFallback(text)) {
            throw new Error('Copy failed');
        }

        return Promise.resolve();
    };

    buttons.forEach((button) => {
        const block = button.closest('.cms-command-block');
        const code = block?.querySelector('code');
        if (!code) {
            return;
        }

        const command = code.textContent.trim();
        button.setAttribute('aria-label', `Copy command: ${command}`);
        let timer = null;

        button.addEventListener('click', () => {
            writeText(command).then(() => {
                button.classList.add('is-copied');
                button.setAttribute('aria-label', `Copied command: ${command}`);
                button.title = 'Copied';
                if (timer !== null) {
                    window.clearTimeout(timer);
                }
                timer = window.setTimeout(() => {
                    button.classList.remove('is-copied');
                    button.setAttribute('aria-label', `Copy command: ${command}`);
                    button.title = 'Copy command';
                    timer = null;
                }, resetDelay);
            }).catch(() => {});
        });
    });
})();
