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

    for (const form of document.querySelectorAll("form[data-ann-form]")) {
        const field = (name) => form.querySelector(`[name="${name}"]`);
        const slot = (part) => form.querySelector(`[data-ann-preview="${part}"]`);
        const title = field("title");
        const body = field("body");
        const footer = field("footer");

        const date = slot("date");
        if (date) date.textContent = today;

        const render = () => {
            const titleSlot = slot("title");
            if (titleSlot) titleSlot.textContent = title?.value.trim() || "Entry title";
            const bodySlot = slot("body");
            if (bodySlot) bodySlot.innerHTML = body ? formatInline(body.value) : "";
            const footerSlot = slot("footer");
            if (footerSlot) {
                const value = footer?.value.trim() ?? "";
                footerSlot.innerHTML = value ? formatInline(value) : "";
                footerSlot.hidden = value === "";
            }
        };

        for (const input of [title, body, footer]) input?.addEventListener("input", render);
        render();
    }

    const dialog = document.getElementById("ann-delete-dialog");
    const dialogName = dialog?.querySelector("[data-ann-delete-name]");
    let pendingDeleteForm = null;

    for (const button of document.querySelectorAll("[data-ann-delete]")) {
        button.addEventListener("click", () => {
            pendingDeleteForm = document.getElementById(button.dataset.annDelete ?? "");
            if (dialogName) dialogName.textContent = button.dataset.annDeleteTitle ?? "";
            dialog?.showModal();
        });
    }

    dialog?.addEventListener("close", () => {
        if (dialog.returnValue === "confirm" && pendingDeleteForm) pendingDeleteForm.requestSubmit();
        pendingDeleteForm = null;
    });
})();
