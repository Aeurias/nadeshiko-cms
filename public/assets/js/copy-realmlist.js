// Copy the realmlist line from the connection guide.
// Uses the Clipboard API when available and falls back to a
// temporary textarea with execCommand for older browsers.
(function () {
    'use strict';

    var button = document.getElementById('copy-realmlist');
    var line = document.getElementById('realmlist-line');
    if (!button || !line) {
        return;
    }

    var originalText = button.textContent;
    var revertTimer = null;

    function showCopied() {
        button.textContent = 'Copied';
        if (revertTimer !== null) {
            window.clearTimeout(revertTimer);
        }
        revertTimer = window.setTimeout(function () {
            button.textContent = originalText;
            revertTimer = null;
        }, 2000);
    }

    function copyWithFallback(text) {
        var textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'absolute';
        textarea.style.left = '-9999px';
        document.body.appendChild(textarea);
        textarea.select();
        try {
            document.execCommand('copy');
            showCopied();
        } finally {
            document.body.removeChild(textarea);
        }
    }

    button.addEventListener('click', function () {
        var text = line.textContent.trim();
        if (!text) {
            return;
        }

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(showCopied, function () {
                copyWithFallback(text);
            });
        } else {
            copyWithFallback(text);
        }
    });
})();
