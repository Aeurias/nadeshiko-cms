/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Admin settings interactions: the anchor tabs upgraded to a tablist,
 * and the reveal buttons for secret fields. Without JavaScript the
 * anchors still jump to every panel.
 */

(function () {
    var tabBar = document.querySelector('[data-settings-tabs]');
    if (tabBar) {
        var tabs = Array.prototype.slice.call(tabBar.querySelectorAll('a[href^="#settings-"]'));
        var panels = tabs.map(function (tab) {
            return document.querySelector(tab.getAttribute('href'));
        });
        var usable = tabs.every(function (tab, index) {
            return panels[index] !== null;
        });

        if (usable && tabs.length > 0) {
            tabBar.setAttribute('role', 'tablist');
            tabs.forEach(function (tab, index) {
                tab.setAttribute('role', 'tab');
                tab.setAttribute('aria-controls', panels[index].id);
                panels[index].setAttribute('role', 'tabpanel');
                panels[index].setAttribute('aria-labelledby', tab.id);
            });

            var select = function (index, moveFocus) {
                tabs.forEach(function (tab, tabIndex) {
                    var active = tabIndex === index;
                    tab.classList.toggle('is-active', active);
                    tab.setAttribute('aria-selected', active ? 'true' : 'false');
                    tab.setAttribute('tabindex', active ? '0' : '-1');
                    panels[tabIndex].hidden = !active;
                });
                if (moveFocus) {
                    tabs[index].focus();
                }
            };

            tabs.forEach(function (tab, index) {
                tab.addEventListener('click', function (event) {
                    event.preventDefault();
                    select(index, false);
                });
                tab.addEventListener('keydown', function (event) {
                    var next = null;
                    if (event.key === 'ArrowRight') {
                        next = (index + 1) % tabs.length;
                    } else if (event.key === 'ArrowLeft') {
                        next = (index - 1 + tabs.length) % tabs.length;
                    } else if (event.key === 'Home') {
                        next = 0;
                    } else if (event.key === 'End') {
                        next = tabs.length - 1;
                    }
                    if (next !== null) {
                        event.preventDefault();
                        select(next, true);
                    }
                });
            });

            select(0, false);
        }
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-secret-toggle]'), function (button) {
        var input = document.getElementById(button.getAttribute('data-secret-toggle'));
        if (!input) {
            return;
        }
        var label = button.getAttribute('data-secret-label') || 'password';
        button.addEventListener('click', function () {
            var reveal = input.type === 'password';
            input.type = reveal ? 'text' : 'password';
            button.setAttribute('aria-pressed', reveal ? 'true' : 'false');
            button.setAttribute('aria-label', (reveal ? 'Hide ' : 'Show ') + label);
        });
    });

    /*
     * OAuth setup dialog: the Enable button opens the provider's setup
     * instructions, then the second step carries that provider's own
     * config fields (moved into the dialog, staying inside the form).
     */
    var setupDialog = document.getElementById('oauth-setup-dialog');
    if (setupDialog) {
        var stepOne = setupDialog.querySelector('[data-oauth-step="1"]');
        var stepTwo = setupDialog.querySelector('[data-oauth-step="2"]');
        var instructionsSlot = setupDialog.querySelector('[data-oauth-instructions]');
        var fieldsSlot = setupDialog.querySelector('[data-oauth-fields]');
        var callbackInput = setupDialog.querySelector('[data-oauth-callback]');
        var title = setupDialog.querySelector('#oauth-setup-title');
        var stepOneLabel = setupDialog.querySelector('[data-oauth-step-label="1"]');
        var stepTwoLabel = setupDialog.querySelector('[data-oauth-step-label="2"]');
        var callbackLabel = setupDialog.querySelector('[data-oauth-callback-label]');
        var markerOne = setupDialog.querySelector('[data-oauth-step-marker="1"]');
        var markerTwo = setupDialog.querySelector('[data-oauth-step-marker="2"]');
        var nextButton = setupDialog.querySelector('[data-oauth-next]');
        var backButton = setupDialog.querySelector('[data-oauth-back]');
        var enableButton = setupDialog.querySelector('[data-oauth-enable]');
        var appUrl = setupDialog.getAttribute('data-app-url') || '';
        var config = null;
        var configHome = null;
        var configWasHidden = false;
        var providerId = null;

        var showStep = function (step) {
            stepOne.hidden = step !== 1;
            stepTwo.hidden = step !== 2;
            markerOne.classList.toggle('is-current', step === 1);
            markerTwo.classList.toggle('is-current', step === 2);
        };

        var closeDialog = function () {
            if (config && configHome && config.parentNode !== configHome) {
                configHome.appendChild(config);
                config.hidden = configWasHidden;
            }
            setupDialog.close();
        };

        Array.prototype.forEach.call(document.querySelectorAll('[data-oauth-setup]'), function (button) {
            button.addEventListener('click', function () {
                providerId = button.getAttribute('data-oauth-setup');
                var name = button.getAttribute('data-oauth-name') || providerId;
                var path = button.getAttribute('data-oauth-path') || '';
                var instructions = document.getElementById('oauth-instructions-' + providerId);
                config = document.querySelector('[data-oauth-config="' + providerId + '"]');
                configHome = config ? config.parentNode : null;
                configWasHidden = config ? config.hidden : false;

                title.textContent = 'Enable ' + name;
                var isSteam = providerId === 'steam';
                stepOneLabel.textContent = isSteam ? 'No registration' : 'Create Application';
                stepTwoLabel.textContent = isSteam ? 'OpenID Config' : 'OAuth Config';
                callbackLabel.textContent = isSteam ? 'Steam return URL' : 'Callback URL';
                instructionsSlot.innerHTML = instructions ? instructions.innerHTML : '';
                callbackInput.value = appUrl + path;
                if (config) {
                    config.hidden = false;
                    fieldsSlot.appendChild(config);
                }
                showStep(1);
                setupDialog.showModal();
            });
        });

        nextButton.addEventListener('click', function () {
            showStep(2);
            var first = fieldsSlot.querySelector('input, select');
            if (first) {
                first.focus();
            }
        });

        backButton.addEventListener('click', function () {
            showStep(1);
        });

        setupDialog.querySelector('[data-oauth-close]').addEventListener('click', closeDialog);

        setupDialog.addEventListener('close', function () {
            if (config && configHome && config.parentNode !== configHome) {
                configHome.appendChild(config);
                config.hidden = configWasHidden;
            }
        });

        setupDialog.addEventListener('cancel', function (event) {
            event.preventDefault();
            closeDialog();
        });

        var copyButton = setupDialog.querySelector('[data-oauth-copy]');
        copyButton.addEventListener('click', function () {
            if (navigator.clipboard) {
                navigator.clipboard.writeText(callbackInput.value);
            }
            callbackInput.select();
        });

        enableButton.addEventListener('click', function () {
            if (!providerId) {
                return;
            }
            var field = document.querySelector(
                'input[name="oauth_' + providerId + '_enabled"]'
            );
            if (field) {
                field.value = '1';
                if (field.type === 'checkbox') {
                    field.checked = true;
                }
            }
        });
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-oauth-disable]'), function (button) {
        button.addEventListener('click', function () {
            var provider = button.getAttribute('data-oauth-disable');
            var field = document.querySelector('input[name="oauth_' + provider + '_enabled"]');
            if (field) {
                field.value = '0';
                if (field.type === 'checkbox') {
                    field.checked = false;
                }
            }
            var form = button.closest('form');
            if (form && form.requestSubmit) {
                form.requestSubmit();
            }
        });
    });
}());
