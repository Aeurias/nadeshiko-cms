/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Keeps the armory tooltips inside the viewport and flips them below
 * the trigger when there is not enough room above.
 */
(() => {
    const triggers = document.querySelectorAll('.cms-armory__slot, .cms-armory__talent-wrap');
    if (triggers.length === 0) {
        return;
    }

    const edge = 8;
    let active = null;

    const place = (trigger) => {
        const tooltip = trigger.querySelector('.cms-armory__tooltip');
        if (!tooltip) {
            return;
        }

        triggers.forEach((other) => {
            if (other !== trigger) {
                other.querySelector('.cms-armory__tooltip')?.classList.remove('is-positioned', 'is-below');
            }
        });
        tooltip.classList.add('is-positioned');
        const triggerRect = trigger.getBoundingClientRect();
        const width = tooltip.offsetWidth;
        const height = tooltip.offsetHeight;
        const centred = triggerRect.left + triggerRect.width / 2 - width / 2;
        const maximum = Math.max(edge, window.innerWidth - width - edge);
        const left = Math.min(Math.max(centred, edge), maximum);
        const below = triggerRect.top < height + edge;

        tooltip.style.setProperty('--cms-tooltip-x', `${Math.round(left - triggerRect.left)}px`);
        tooltip.classList.toggle('is-below', below);
        const overflow = below ? triggerRect.bottom + 8 + height - (window.innerHeight - edge) : 0;
        tooltip.style.setProperty('--cms-tooltip-y', `${overflow > 0 ? -Math.round(overflow) : 0}px`);
    };

    triggers.forEach((trigger) => {
        trigger.addEventListener('mouseenter', () => {
            active = trigger;
            place(trigger);
        });
        trigger.addEventListener('focusin', () => {
            active = trigger;
            place(trigger);
        });
        trigger.addEventListener('mouseleave', () => {
            if (active === trigger) {
                active = null;
            }
        });
        trigger.addEventListener('focusout', () => {
            if (active === trigger) {
                active = null;
            }
        });
    });

    // Re-run after every swap. Replace both resize and scroll listeners;
    // a fresh closure per run would stack them and keep dead DOM alive.
    if (window.__armoryTooltipResize) {
        window.removeEventListener('resize', window.__armoryTooltipResize);
    }
    if (window.__armoryTooltipScroll) {
        window.removeEventListener('scroll', window.__armoryTooltipScroll);
    }
    window.__armoryTooltipResize = () => {
        if (active !== null) {
            place(active);
        }
    };
    window.__armoryTooltipScroll = window.__armoryTooltipResize;
    window.addEventListener('resize', window.__armoryTooltipResize);
    window.addEventListener('scroll', window.__armoryTooltipScroll, { passive: true });
})();
