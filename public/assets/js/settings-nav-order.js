/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Drag to reorder the header links on the admin settings page.
 * The row order is written back into the hidden nav_order field,
 * which the settings form saves as nav.order, and the layout reads
 * that order when it renders the header.
 */
(function () {
    var list = document.querySelector('[data-nav-order]');
    var input = document.querySelector('[data-nav-order-input]');
    if (!list || !input) {
        return;
    }

    var dragged = null;

    var syncOrder = function () {
        var order = Array.prototype.map.call(
            list.querySelectorAll('[data-nav-key]'),
            function (row) {
                return row.getAttribute('data-nav-key');
            }
        );
        input.value = order.join(',');
    };

    Array.prototype.forEach.call(list.querySelectorAll('[data-nav-key]'), function (row) {
        row.addEventListener('dragstart', function (event) {
            dragged = row;
            row.classList.add('is-dragging');
            list.classList.add('is-dragging');
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', row.getAttribute('data-nav-key'));
            }
        });

        row.addEventListener('dragend', function () {
            row.classList.remove('is-dragging');
            list.classList.remove('is-dragging');
            dragged = null;
            syncOrder();
        });

        row.addEventListener('dragover', function (event) {
            if (!dragged || dragged === row) {
                return;
            }

            event.preventDefault();
            var rect = row.getBoundingClientRect();
            var after = event.clientY - rect.top > rect.height / 2;
            list.insertBefore(dragged, after ? row.nextSibling : row);
        });
    });

    syncOrder();
})();
