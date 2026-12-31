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
    function nextSettingsTab(key, index, count) {
        if (window.CmsTabNavigation && typeof window.CmsTabNavigation.target === 'function') {
            return window.CmsTabNavigation.target(key, index, count, false);
        }
        if (key === 'ArrowRight') return (index + 1) % count;
        if (key === 'ArrowLeft') return (index - 1 + count) % count;
        if (key === 'Home') return 0;
        if (key === 'End') return count - 1;
        return null;
    }

    function setTabAppearance(tab, active) {
        var selected = active ? 'true' : 'false';
        var stop = active ? '0' : '-1';
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', selected);
        tab.setAttribute('tabindex', stop);
    }

    function showTab(index, moveFocus, tabs, panels, updateHash) {
        tabs.forEach(function (tab, tabIndex) {
            setTabAppearance(tab, tabIndex === index);
            panels[tabIndex].hidden = tabIndex !== index;
        });
        if (moveFocus) {
            tabs[index].focus();
        }
        if (updateHash && window.history && window.history.replaceState) {
            window.history.replaceState(null, '', '#' + panels[index].id);
        }
    }

    function bindTabKey(tab, index, tabs, panels) {
        tab.addEventListener('keydown', function (event) {
            var next = nextSettingsTab(event.key, index, tabs.length);
            if (next !== null) {
                event.preventDefault();
                showTab(next, true, tabs, panels, true);
            }
        });
    }

    function wireTabs(tabBar, tabs, panels) {
        tabBar.setAttribute('role', 'tablist');
        tabs.forEach(function (tab, index) {
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-controls', panels[index].id);
            panels[index].setAttribute('role', 'tabpanel');
            panels[index].setAttribute('aria-labelledby', tab.id);
            tab.addEventListener('click', function (event) {
                event.preventDefault();
                showTab(index, false, tabs, panels, true);
            });
            bindTabKey(tab, index, tabs, panels);
        });
        var start = tabs.findIndex(function (tab) {
            return tab.getAttribute('href') === window.location.hash;
        });
        showTab(start === -1 ? 0 : start, false, tabs, panels, false);
        window.addEventListener('hashchange', function () {
            var next = tabs.findIndex(function (tab) {
                return tab.getAttribute('href') === window.location.hash;
            });
            if (next !== -1) {
                showTab(next, false, tabs, panels, false);
            }
        });
    }

    function tabsUsable(tabs, panels) {
        return tabs.length > 0 && panels.every(function (panel) {
            return panel !== null;
        });
    }

    function initTabs() {
        var tabBar = document.querySelector('[data-settings-tabs]');
        if (!tabBar) {
            return;
        }
        var tabs = Array.prototype.slice.call(tabBar.querySelectorAll('a[href^="#settings-"]'));
        var panels = tabs.map(function (tab) {
            return document.querySelector(tab.getAttribute('href'));
        });
        if (!tabsUsable(tabs, panels)) {
            return;
        }
        wireTabs(tabBar, tabs, panels);
    }

    function toggleSecretField(button, input, label) {
        var reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password';
        button.setAttribute('aria-pressed', reveal ? 'true' : 'false');
        button.setAttribute('aria-label', (reveal ? 'Hide ' : 'Show ') + label);
    }

    function bindSecretToggle(button) {
        var input = document.getElementById(button.getAttribute('data-secret-toggle'));
        if (!input) {
            return;
        }
        var label = button.getAttribute('data-secret-label') || 'password';
        button.addEventListener('click', function () {
            toggleSecretField(button, input, label);
        });
    }

    function initSecretToggles() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-secret-toggle]'), bindSecretToggle);
    }

    function createOAuthContext(dialog) {
        return {
            dialog: dialog,
            stepOne: dialog.querySelector('[data-oauth-step="1"]'),
            stepTwo: dialog.querySelector('[data-oauth-step="2"]'),
            instructionsSlot: dialog.querySelector('[data-oauth-instructions]'),
            fieldsSlot: dialog.querySelector('[data-oauth-fields]'),
            callbackInput: dialog.querySelector('[data-oauth-callback]'),
            title: dialog.querySelector('#oauth-setup-title'),
            stepOneLabel: dialog.querySelector('[data-oauth-step-label="1"]'),
            stepTwoLabel: dialog.querySelector('[data-oauth-step-label="2"]'),
            callbackLabel: dialog.querySelector('[data-oauth-callback-label]'),
            markerOne: dialog.querySelector('[data-oauth-step-marker="1"]'),
            markerTwo: dialog.querySelector('[data-oauth-step-marker="2"]'),
            nextButton: dialog.querySelector('[data-oauth-next]'),
            backButton: dialog.querySelector('[data-oauth-back]'),
            enableButton: dialog.querySelector('[data-oauth-enable]'),
            copyButton: dialog.querySelector('[data-oauth-copy]'),
            closeButton: dialog.querySelector('[data-oauth-close]'),
            appUrl: dialog.getAttribute('data-app-url') || '',
            config: null,
            configHome: null,
            configWasHidden: false,
            providerId: null
        };
    }

    function showOAuthStep(context, step) {
        context.stepOne.hidden = step !== 1;
        context.stepTwo.hidden = step !== 2;
        context.markerOne.classList.toggle('is-current', step === 1);
        context.markerTwo.classList.toggle('is-current', step === 2);
    }

    function isConfigElsewhere(context) {
        if (!context.config || !context.configHome) {
            return false;
        }
        return context.config.parentNode !== context.configHome;
    }

    function restoreConfig(context) {
        if (!isConfigElsewhere(context)) {
            return;
        }
        context.configHome.appendChild(context.config);
        context.config.hidden = context.configWasHidden;
    }

    function closeOAuthDialog(context) {
        restoreConfig(context);
        context.dialog.close();
    }

    function attrOr(element, name, fallback) {
        return element.getAttribute(name) || fallback;
    }

    function oauthLabels(isSteam) {
        return isSteam
            ? { stepOne: 'No registration', stepTwo: 'OpenID Config', callback: 'Steam return URL' }
            : { stepOne: 'Create Application', stepTwo: 'OAuth Config', callback: 'Callback URL' };
    }

    function applyOAuthLabels(context, providerId, name) {
        var labels = oauthLabels(providerId === 'steam');
        context.title.textContent = 'Enable ' + name;
        context.stepOneLabel.textContent = labels.stepOne;
        context.stepTwoLabel.textContent = labels.stepTwo;
        context.callbackLabel.textContent = labels.callback;
    }

    function mountOAuthConfig(context, config) {
        context.config = config;
        context.configHome = config ? config.parentNode : null;
        context.configWasHidden = Boolean(config && config.hidden);
        if (config) {
            config.hidden = false;
            context.fieldsSlot.appendChild(config);
        }
    }

    function openOAuthSetup(button, context) {
        var providerId = button.getAttribute('data-oauth-setup');
        var name = attrOr(button, 'data-oauth-name', providerId);
        var path = attrOr(button, 'data-oauth-path', '');
        var instructions = document.getElementById('oauth-instructions-' + providerId);
        var config = document.querySelector('[data-oauth-config="' + providerId + '"]');
        context.providerId = providerId;
        mountOAuthConfig(context, config);
        applyOAuthLabels(context, providerId, name);
        context.instructionsSlot.innerHTML = instructions ? instructions.innerHTML : '';
        context.callbackInput.value = context.appUrl + path;
        showOAuthStep(context, 1);
        context.dialog.showModal();
    }

    function focusFirstConfigField(context) {
        showOAuthStep(context, 2);
        var first = context.fieldsSlot.querySelector('input, select');
        if (first) {
            first.focus();
        }
    }

    function copyCallbackUrl(context) {
        if (navigator.clipboard) {
            navigator.clipboard.writeText(context.callbackInput.value);
        }
        context.callbackInput.select();
    }

    function setOAuthField(providerId, value, checked) {
        var field = document.querySelector('input[name="oauth_' + providerId + '_enabled"]');
        if (!field) {
            return;
        }
        field.value = value;
        if (field.type === 'checkbox') {
            field.checked = checked;
        }
    }

    function enableSelectedProvider(context) {
        if (!context.providerId) {
            return;
        }
        setOAuthField(context.providerId, '1', true);
    }

    function bindOAuthSetupButtons(context) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-oauth-setup]'), function (button) {
            button.addEventListener('click', function () {
                openOAuthSetup(button, context);
            });
        });
    }

    function initOAuthSetup() {
        var dialog = document.getElementById('oauth-setup-dialog');
        if (!dialog) {
            return;
        }
        var context = createOAuthContext(dialog);
        bindOAuthSetupButtons(context);
        context.nextButton.addEventListener('click', function () {
            focusFirstConfigField(context);
        });
        context.backButton.addEventListener('click', function () {
            showOAuthStep(context, 1);
            if (context.nextButton) {
                context.nextButton.focus();
            }
        });
        context.closeButton.addEventListener('click', function () {
            closeOAuthDialog(context);
        });
        dialog.addEventListener('close', function () {
            restoreConfig(context);
        });
        dialog.addEventListener('cancel', function (event) {
            event.preventDefault();
            closeOAuthDialog(context);
        });
        context.copyButton.addEventListener('click', function () {
            copyCallbackUrl(context);
        });
        context.enableButton.addEventListener('click', function () {
            enableSelectedProvider(context);
        });
    }

    function disableOAuthProvider(button) {
        var provider = button.getAttribute('data-oauth-disable');
        setOAuthField(provider, '0', false);
        var form = button.closest('form');
        if (form && form.requestSubmit) {
            form.requestSubmit();
        }
    }

    function initOAuthDisable() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-oauth-disable]'), function (button) {
            button.addEventListener('click', function () {
                disableOAuthProvider(button);
            });
        });
    }

    initTabs();
    initSecretToggles();
    initOAuthSetup();
    initOAuthDisable();
}());
