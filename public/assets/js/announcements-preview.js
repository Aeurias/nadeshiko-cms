/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Live preview for the admin announcement editors. Each
 * form[data-ann-form] renders its title, body and footer into
 * the matching [data-ann-preview] slots, using the same inline
 * subset as the server (AnnouncementBodyFormatter): escape
 * first, then **bold**, *italic*, _italic_, __underline__,
 * ~~strike~~ and `code`, line breaks kept.
 */
(() => {
    const escapeHtml = (value) =>
        String(value).replace(
            /[&<>"']/g,
            (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]
        );

    const formatInline = (text) => {
        const stashed = [];
        const stash = (html) => {
            stashed.push(html);
            return `\uE000${stashed.length - 1}\uE001`;
        };
        let escaped = escapeHtml(text)
            .replace(/`([^`\n]+)`/g, (_match, inner) => stash(`<code>${inner}</code>`))
            .replace(/\\([*_~`\\])/g, (_match, char) => stash(char));
        const formatted = escaped
            .replace(/\*\*\*([\s\S]+?)\*\*\*/g, "<strong><em>$1</em></strong>")
            .replace(/___([\s\S]+?)___/g, "<strong><em><u>$1</u></em></strong>")
            .replace(/\*\*([\s\S]+?)\*\*/g, "<strong>$1</strong>")
            .replace(/(?<![A-Za-z0-9_])__([\s\S]+?)__(?![A-Za-z0-9_])/g, "<u>$1</u>")
            .replace(/~~([\s\S]+?)~~/g, "<s>$1</s>")
            .replace(/\*([^*\n]+)\*/g, "<em>$1</em>")
            .replace(/(?<![A-Za-z0-9_])_([^_\n]+)_(?![A-Za-z0-9_])/g, "<em>$1</em>");
        return formatted
            .replace(/\uE000(\d+)\uE001/g, (match, index) => stashed[Number(index)] ?? match)
            .replace(/\r\n|\r|\n/g, "<br>");
    };

    const today = new Intl.DateTimeFormat("en-GB", {
        day: "numeric",
        month: "long",
        year: "numeric",
        timeZone: "UTC"
    }).format(new Date());

    const renderTitle = (titleSlot, title) => {
        if (!titleSlot) return;
        titleSlot.textContent = title?.value.trim() || "Entry title";
    };

    const renderBody = (bodySlot, body) => {
        if (!bodySlot) return;
        bodySlot.innerHTML = body ? formatInline(body.value) : "";
    };

    const footerText = (footer) => footer?.value.trim() ?? "";

    const renderFooter = (footerSlot, footer) => {
        if (!footerSlot) return;
        const value = footerText(footer);
        footerSlot.innerHTML = value ? formatInline(value) : "";
        footerSlot.hidden = value === "";
    };

    const initEntryPreview = (form) => {
        const field = (name) => form.querySelector(`[name="${name}"]`);
        const slot = (part) => form.querySelector(`[data-ann-preview="${part}"]`);
        const title = field("title");
        const body = field("body");
        const footer = field("footer");
        const date = slot("date");
        if (date) date.textContent = today;
        const render = () => {
            renderTitle(slot("title"), title);
            renderBody(slot("body"), body);
            renderFooter(slot("footer"), footer);
        };
        for (const input of [title, body, footer]) input?.addEventListener("input", render);
        render();
    };

    const initPreviews = () => {
        for (const form of document.querySelectorAll("form[data-ann-form]")) {
            initEntryPreview(form);
        }
    };

    const initDeleteDialog = () => {
        const dialog = document.getElementById("ann-delete-dialog");
        const dialogName = dialog?.querySelector("[data-ann-delete-name]");
        let pendingDeleteForm = null;
        const openDeleteDialog = (button) => {
            pendingDeleteForm = document.getElementById(button.dataset.annDelete ?? "");
            if (dialogName) dialogName.textContent = button.dataset.annDeleteTitle ?? "";
            dialog?.showModal();
        };
        for (const button of document.querySelectorAll("[data-ann-delete]")) {
            button.addEventListener("click", () => openDeleteDialog(button));
        }
        dialog?.addEventListener("close", () => {
            if (dialog.returnValue === "confirm" && pendingDeleteForm) pendingDeleteForm.requestSubmit();
            pendingDeleteForm = null;
        });
    };

    initPreviews();
    initDeleteDialog();
})();
