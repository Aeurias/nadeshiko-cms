/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * One-click email verification: the confirmation page submits its
 * own form as soon as it loads, so opening the mail link completes
 * the verification. The button stays for clients without scripts.
 * The post is still a CSRF-checked POST, so a link prefetcher that
 * only follows GETs can never consume the token.
 */
document.addEventListener("DOMContentLoaded", function () {
    var form = document.querySelector("form[data-auto-submit]");
    if (form) {
        form.submit();
    }
});
