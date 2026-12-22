/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Stat group tabs on the armory character page.
 */
document.querySelectorAll("[data-stat]").forEach((button) => {
	button.addEventListener("click", () => {
		const group = button.closest(".cms-armory__stats");
		if (!group) return;
		group.querySelectorAll("[data-stat]").forEach((other) => {
			const selected = other === button;
			other.classList.toggle("is-active", selected);
			other.setAttribute("aria-selected", String(selected));
		});
		group.querySelectorAll("[data-stat-panel]").forEach((panel) => {
			panel.classList.toggle("is-hidden", panel.dataset.statPanel !== button.dataset.stat);
		});
	});
});
