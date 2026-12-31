/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Passkey registration and sign-in for the pages that carry a
 * #passkey-register-button (passkey/manage.twig) or a
 * #passkey-login-button. Served as a same-origin script file, so
 * no inline JavaScript is needed. Every message shown to the
 * reader goes through textContent only.
 */
(function () {
    'use strict';

    var registerButton = document.getElementById('passkey-register-button');
    var loginButton = document.getElementById('passkey-login-button');
    var errorBox = document.getElementById('passkey-error');
    var statusBox = document.getElementById('passkey-status');
    var csrfInput = document.getElementById('passkey-csrf-token');

    var REGISTRATION_OPTIONS_URL = '/profile/passkeys/registration/options';
    var REGISTRATION_FINISH_URL = '/profile/passkeys/registration/finish';
    var AUTHENTICATION_OPTIONS_URL = '/auth/passkey/authentication/options';
    var AUTHENTICATION_FINISH_URL = '/auth/passkey/authentication/finish';
    var AFTER_SIGN_IN_URL = '/profile';

    function csrfToken() {
        return csrfInput && typeof csrfInput.value === 'string' ? csrfInput.value : '';
    }

    function showError(message) {
        if (errorBox) {
            errorBox.textContent = message;
            errorBox.hidden = false;
        }
    }

    function clearError() {
        if (errorBox) {
            errorBox.textContent = '';
            errorBox.hidden = true;
        }
    }

    function showStatus(message) {
        if (statusBox) {
            statusBox.textContent = message;
        }
    }

    var ERROR_MESSAGES = {
        step_up_required: 'Please confirm your password again, then try adding or managing your passkey again.',
        passkey_verification_failed: 'That passkey check failed. Try again.',
        csrf_failed: 'This page has gone stale. Reload the page, then try again.',
        authentication_required: 'You are signed out. Sign in again, then try again.',
        credential_not_found: 'That passkey could not be found. Reload the page to see your current passkeys.',
        invalid_name: 'Choose a name of 64 characters or fewer.'
    };

    function messageForCode(code) {
        return Object.prototype.hasOwnProperty.call(ERROR_MESSAGES, code)
            ? ERROR_MESSAGES[code]
            : 'Something went wrong. Try again.';
    }

    function errorText(error) {
        return error && typeof error.message === 'string' ? error.message : '';
    }

    function messageForError(error) {
        if (error && error.name === 'AbortError') {
            return 'That was cancelled.';
        }
        return errorText(error) || 'Something went wrong. Try again.';
    }

    function base64UrlToArrayBuffer(value) {
        var padding = '='.repeat((4 - (value.length % 4)) % 4);
        var base64 = (value + padding).replace(/-/g, '+').replace(/_/g, '/');
        var raw = window.atob(base64);
        var bytes = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) {
            bytes[i] = raw.charCodeAt(i);
        }
        return bytes.buffer;
    }

    function arrayBufferToBase64Url(buffer) {
        var bytes = new Uint8Array(buffer);
        var binary = '';
        bytes.forEach(function (byte) {
            binary += String.fromCharCode(byte);
        });
        return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    var RESPONSE_FIELDS = ['clientDataJSON', 'attestationObject', 'authenticatorData', 'signature', 'userHandle'];

    function encodeResponseFields(response) {
        var encoded = {};
        RESPONSE_FIELDS.forEach(function (field) {
            if (response[field]) {
                encoded[field] = arrayBufferToBase64Url(response[field]);
            }
        });
        return encoded;
    }

    function credentialToJson(credential) {
        if (typeof credential.toJSON === 'function') {
            return credential.toJSON();
        }
        var response = credential.response || {};
        return {
            id: credential.id,
            rawId: arrayBufferToBase64Url(credential.rawId),
            type: credential.type,
            response: encodeResponseFields(response)
        };
    }

    function decodeId(holder) {
        if (holder && typeof holder.id === 'string') {
            holder.id = base64UrlToArrayBuffer(holder.id);
        }
    }

    function decodeDescriptors(descriptors) {
        if (Array.isArray(descriptors)) {
            descriptors.forEach(decodeId);
        }
    }

    function decodeCreationOptions(options) {
        if (typeof options.challenge === 'string') {
            options.challenge = base64UrlToArrayBuffer(options.challenge);
        }
        decodeId(options.user);
        decodeDescriptors(options.excludeCredentials);
        return options;
    }

    function decodeRequestOptions(options) {
        if (typeof options.challenge === 'string') {
            options.challenge = base64UrlToArrayBuffer(options.challenge);
        }
        decodeDescriptors(options.allowCredentials);
        return options;
    }

    async function readJson(response) {
        try {
            return await response.json();
        } catch (ignored) {
            return null;
        }
    }

    function responseError(data) {
        var code = data && typeof data.error === 'string' ? data.error : '';
        return new Error(messageForCode(code));
    }

    async function postJson(url, payload) {
        var response = await window.fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            credentials: 'same-origin',
            body: JSON.stringify(payload)
        });
        var data = await readJson(response);
        if (!response.ok) {
            throw responseError(data);
        }
        return data;
    }

    function hasCredentialMethod(name) {
        return navigator.credentials && typeof navigator.credentials[name] === 'function';
    }

    function hasPasskeySupport() {
        if (!window.PublicKeyCredential || !navigator.credentials) {
            return false;
        }
        return hasCredentialMethod('create') && hasCredentialMethod('get');
    }

    function passkeysAvailable() {
        if (!hasPasskeySupport()) {
            showError('Passkeys are not available in this browser. Use a browser with passkey support on a secure connection.');
            return false;
        }
        if (!window.isSecureContext) {
            showError('Passkeys need a secure connection. Open this page over HTTPS, then try again.');
            return false;
        }
        return true;
    }

    async function registerPasskey() {
        if (!passkeysAvailable()) {
            return;
        }
        clearError();
        try {
            showStatus('Follow your device prompt to add a passkey.');
            var options = decodeCreationOptions(await postJson(REGISTRATION_OPTIONS_URL, { _csrf: csrfToken() }));
            var credential = await navigator.credentials.create({ publicKey: options });
            if (!credential) {
                throw new Error('No passkey was created. Try again.');
            }
            var payload = credentialToJson(credential);
            payload._csrf = csrfToken();
            await postJson(REGISTRATION_FINISH_URL, payload);
            window.location.reload();
        } catch (error) {
            showStatus('');
            showError(messageForError(error));
        }
    }

    async function finishPasskeySignIn(credential) {
        var payload = credentialToJson(credential);
        payload._csrf = csrfToken();
        var result = await postJson(AUTHENTICATION_FINISH_URL, payload);
        return result && typeof result.redirect === 'string'
            ? result.redirect
            : AFTER_SIGN_IN_URL;
    }

    async function signInWithPasskey() {
        if (!passkeysAvailable()) {
            return;
        }
        clearError();
        try {
            showStatus('Follow your device prompt to sign in with a passkey.');
            var options = decodeRequestOptions(await postJson(AUTHENTICATION_OPTIONS_URL, { _csrf: csrfToken() }));
            var credential = await navigator.credentials.get({ publicKey: options });
            if (!credential) {
                throw new Error('No passkey sign-in was completed. Try again.');
            }
            window.location.href = await finishPasskeySignIn(credential);
        } catch (error) {
            showStatus('');
            showError(messageForError(error));
        }
    }

    async function submitPasskeyForm(form) {
        clearError();
        try {
            var response = await window.fetch(form.action, {
                method: form.method || 'POST',
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: new FormData(form)
            });
            var data = await readJson(response);
            if (!response.ok) {
                throw responseError(data);
            }
            window.location.reload();
        } catch (error) {
            showError(messageForError(error));
        }
    }

    if (registerButton) {
        registerButton.addEventListener('click', function () {
            registerPasskey();
        });
    }

    if (loginButton) {
        loginButton.addEventListener('click', function () {
            signInWithPasskey();
        });
    }

    document.querySelectorAll('form[data-passkey-action]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submitPasskeyForm(form);
        });
    });
})();
