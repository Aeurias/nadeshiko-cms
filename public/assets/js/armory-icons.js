/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Fallback art for armory icons whose file is missing upstream.
 */
document.querySelectorAll('img.cms-armory__achievement-icon, img.cms-armory__slot-icon').forEach((image) => {
    image.addEventListener(
        'error',
        () => {
            image.src = 'https://wow.zamimg.com/images/wow/icons/medium/inv_misc_questionmark.jpg';
        },
        { once: true },
    );
});
