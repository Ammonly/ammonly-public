/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file shared-emails-widget.js
 * @description Interactive multi-person email selector and autocomplete widget for UIType 7009 (shared_emails).
 */
(() => {
    const EMAIL_PATTERN = /^[^\s@]+@(?:[^\s@.]+\.)+[^\s@.]{2,}$/;

    function normalizeEmail(raw) {
        const clean = String(raw ?? "").trim().toLowerCase();
        if (clean.length === 0 || clean.length > 190) {
            return "";
        }
        return EMAIL_PATTERN.test(clean) ? clean : "";
    }

    function normalizeName(raw) {
        return String(raw ?? "").replaceAll(/[<>]/g, "").trim().slice(0, 128);
    }

    function parseEntries(raw) {
        let list = [];
        if (Array.isArray(raw)) {
            list = raw;
        } else if (typeof raw === "string" && raw.trim().startsWith("[")) {
            try {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) {
                    list = parsed;
                }
            } catch {
                list = [];
            }
        }
        const byEmail = new Map();
        for (const item of list) {
            if (!item || typeof item !== "object") {
                continue;
            }
            const email = normalizeEmail(item.email);
            if (!email || byEmail.has(email)) {
                continue;
            }
            byEmail.set(email, {
                first_name: normalizeName(item.first_name ?? item.firstName ?? ""),
                last_name: normalizeName(item.last_name ?? item.lastName ?? ""),
                email,
            });
        }
        return Array.from(byEmail.values());
    }

    function buildChipElement(entry, isReadonly, onRemove, removeLabel = "Remove person") {
        const chip = document.createElement("span");
        chip.className = "badge bg-info-subtle text-info border border-info-subtle "
            + "d-inline-flex align-items-center gap-1 py-1 px-2 js-shared-email-chip";
        chip.dataset.email = entry.email;
        chip.dataset.firstName = entry.first_name;
        chip.dataset.lastName = entry.last_name;

        const icon = document.createElement("i");
        icon.className = "bi bi-envelope-check small";
        icon.setAttribute("aria-hidden", "true");
        chip.appendChild(icon);

        const fullName = `${entry.first_name} ${entry.last_name}`.trim();
        const text = document.createElement("span");
        text.textContent = fullName ? `${fullName} (${entry.email})` : entry.email;
        chip.appendChild(text);

        if (!isReadonly && typeof onRemove === "function") {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "btn-close btn-close-sm ms-1 p-0 js-shared-email-remove";
            btn.dataset.email = entry.email;
            btn.title = removeLabel;
            btn.setAttribute("aria-label", `${removeLabel}: ${entry.email}`);
            btn.addEventListener("click", () => onRemove(entry.email));
            chip.appendChild(btn);
        }
        return chip;
    }

    function initWidget(root) {
        if (!root || root.dataset.sharedEmailsBound === "1") {
            return;
        }
        root.dataset.sharedEmailsBound = "1";

        const hidden = root.querySelector(".js-shared-emails-hidden");
        const chipsBox = root.querySelector(".js-shared-emails-chips");
        if (!hidden || !chipsBox) {
            return;
        }
        const isReadonly = root.dataset.readonly === "1";
        const initialEmpty = root.querySelector(".js-shared-emails-placeholder")?.textContent?.trim();
        const emptyText = root.dataset.emptyLabel || initialEmpty || "No external email recipients assigned.";
        const removeLabel = root.dataset.removeLabel || "Remove person";
        let entries = parseEntries(hidden.value);

        const syncState = () => {
            hidden.value = entries.length > 0 ? JSON.stringify(entries) : "";
            chipsBox.replaceChildren();
            if (entries.length === 0) {
                const empty = document.createElement("span");
                empty.className = "text-secondary small js-shared-emails-placeholder";
                empty.textContent = emptyText;
                chipsBox.appendChild(empty);
                return;
            }
            for (const entry of entries) {
                chipsBox.appendChild(buildChipElement(entry, isReadonly, removeByEmail, removeLabel));
            }
        };

        const removeByEmail = (email) => {
            const norm = normalizeEmail(email);
            entries = entries.filter((item) => item.email !== norm);
            syncState();
            hidden.dispatchEvent(new Event("change", { bubbles: true }));
        };

        const addEntry = (rawEntry) => {
            const email = normalizeEmail(rawEntry?.email);
            if (!email) {
                return false;
            }
            const next = {
                first_name: normalizeName(rawEntry?.first_name),
                last_name: normalizeName(rawEntry?.last_name),
                email,
            };
            const existingIdx = entries.findIndex((item) => item.email === email);
            if (existingIdx >= 0) {
                entries[existingIdx] = {
                    first_name: next.first_name || entries[existingIdx].first_name,
                    last_name: next.last_name || entries[existingIdx].last_name,
                    email,
                };
            } else {
                entries.push(next);
            }
            syncState();
            hidden.dispatchEvent(new Event("change", { bubbles: true }));
            return true;
        };

        syncState();
        if (isReadonly) {
            return;
        }

        const fnameInput = root.querySelector(".js-shared-email-fname");
        const lnameInput = root.querySelector(".js-shared-email-lname");
        const emailInput = root.querySelector(".js-shared-email-addr");
        const addBtn = root.querySelector(".js-shared-email-add");
        const searchInput = root.querySelector(".js-shared-emails-search");
        const resultsMenu = root.querySelector(".js-shared-emails-results");

        const handleManualAdd = () => {
            if (!emailInput) {
                return;
            }
            const added = addEntry({
                first_name: fnameInput?.value ?? "",
                last_name: lnameInput?.value ?? "",
                email: emailInput.value,
            });
            if (added) {
                emailInput.classList.remove("is-invalid");
                emailInput.value = "";
                if (fnameInput) fnameInput.value = "";
                if (lnameInput) lnameInput.value = "";
            } else {
                emailInput.classList.add("is-invalid");
            }
        };

        addBtn?.addEventListener("click", handleManualAdd);
        emailInput?.addEventListener("keydown", (ev) => {
            if (ev.key === "Enter") {
                ev.preventDefault();
                handleManualAdd();
            }
        });

        let debounceTimer = null;
        searchInput?.addEventListener("input", () => {
            if (debounceTimer) clearTimeout(debounceTimer);
            const q = searchInput.value.trim();
            if (q.length < 2 || !resultsMenu) {
                resultsMenu?.classList.remove("show");
                return;
            }
            debounceTimer = setTimeout(async () => {
                const baseUrl = root.dataset.autocompleteUrl || "/api/v1/engine/shared-emails/autocomplete";
                try {
                    const resp = await globalThis.AmmonlyApiClient.raw(`${baseUrl}?q=${encodeURIComponent(q)}`, {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                    });
                    if (!resp.ok) return;
                    const payload = await resp.json();
                    const items = Array.isArray(payload?.data) ? payload.data : [];
                    resultsMenu.replaceChildren();
                    if (items.length === 0) {
                        resultsMenu.classList.remove("show");
                        return;
                    }
                    for (const cand of items) {
                        const btn = document.createElement("button");
                        btn.type = "button";
                        btn.className = "dropdown-item d-flex justify-content-between align-items-center small";
                        const label = `${normalizeName(cand.first_name)} ${normalizeName(cand.last_name)}`.trim();
                        const left = document.createElement("span");
                        left.textContent = label ? `${label} <${cand.email}>` : String(cand.email || "");
                        btn.appendChild(left);
                        btn.addEventListener("click", () => {
                            addEntry(cand);
                            searchInput.value = "";
                            resultsMenu.classList.remove("show");
                        });
                        resultsMenu.appendChild(btn);
                    }
                    resultsMenu.classList.add("show");
                } catch {
                    resultsMenu.classList.remove("show");
                }
            }, 220);
        });
    }

    function initAll(scope = document) {
        if (!scope?.querySelectorAll) return;
        scope.querySelectorAll("[data-shared-emails-widget='1']").forEach(initWidget);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => initAll(document));
        } else {
            initAll(document);
        }
        document.addEventListener("htmx:afterSwap", (ev) => initAll(ev.target || document));
    }

    globalThis.AmmonlySharedEmailsWidget = {
        normalizeEmail,
        normalizeName,
        parseEntries,
        buildChipElement,
        initWidget,
        initAll,
    };
})();
