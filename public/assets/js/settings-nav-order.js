/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Drag or use Move up and Move down to reorder the header links. Row order
 * syncs into the hidden nav_order field. HTML5 drag is spotty on touch, so
 * the buttons are the real keyboard and touch path, not more drag code.
 */
(function () {
    var list = document.querySelector('[data-nav-order]');
    var input = document.querySelector('[data-nav-order-input]');
    if (!list || !input) {
        return;
    }

    var dragged = null;
    var status = document.querySelector('[data-nav-order-status]');

    var syncOrder = function () {
        var order = Array.prototype.map.call(
            list.querySelectorAll('[data-nav-key]'),
            function (row) {
                return row.getAttribute('data-nav-key');
            }
        );
        input.value = order.join(',');
    };

    var rows = Array.prototype.slice.call(list.querySelectorAll('[data-nav-key]'));
    var announce = function (row) {
        if (!status || !row) {
            return;
        }
        var index = rows.indexOf(row);
        var label = row.querySelector('.cms-admin-switch__label');
        status.textContent = (label ? label.textContent : 'Link') + ' moved to position ' + (index + 1) + ' of ' + rows.length + '.';
    };

    rows.forEach(function (row) {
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
            announce(row);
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

        row.querySelectorAll('[data-nav-move]').forEach(function (button) {
            button.addEventListener('click', function () {
                var direction = button.getAttribute('data-nav-move') === 'up' ? 'up' : 'down';
                var sibling = direction === 'up' ? row.previousElementSibling : row.nextElementSibling;
                if (!sibling) {
                    return;
                }
                if (direction === 'up') {
                    list.insertBefore(row, sibling);
                } else {
                    list.insertBefore(sibling, row);
                }
                syncOrder();
                announce(row);
                button.focus();
            });
        });
    });

    syncOrder();
})();
