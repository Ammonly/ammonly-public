/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file tomselect-fast-entry.js
 * @description Fast-entry enhancements for selection & relational UITypes:
 *              1. Batch Clipboard Paste (`Ctrl+V` from Excel/CSV/Email) on multi-selects (`6011`, `6013`, `6015`).
 *              2. Bulk `Select all / Clear` header actions inside multi-select dropdowns (`6015`).
 *              3. Live UTC Offset & full IANA catalog search for Timezone selector (`6006`).
 *              4. Multilingual i18n semantic keyword enrichment for Icon Picker (`6002`).
 * @module EngineUiTypes/TomSelectFastEntry
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const FQDN_RE = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i;
    const ICON_CONCEPTS = {
        receipt: ["Invoice", "Billing", "Receipt"],
        "cash-stack": ["Money", "Cash", "Currency", "Payment"],
        "currency-dollar": ["Currency", "Price", "Amount"],
        telephone: ["Phone", "Call", "Contact", "Mobile"],
        envelope: ["Email", "Mail", "Message"],
        person: ["User", "Person", "Client", "Contact"],
        people: ["Team", "Group", "Users", "Customers"],
        building: ["Company", "Organization", "Office"],
        calendar: ["Calendar", "Date", "Meeting", "Schedule"],
        clock: ["Time", "Hour", "Deadline"],
        lock: ["Password", "Security", "Lock", "Access"],
        shield: ["Protection", "Permissions", "Security"],
        cart: ["Cart", "Store", "Order", "Shopping"],
        box: ["Product", "Warehouse", "Package", "Catalog"],
        truck: ["Delivery", "Shipping", "Courier"],
        "bar-chart": ["Chart", "Report", "Analytics", "Statistics"],
        "file-earmark": ["Document", "File", "Attachment", "Contract"],
        tag: ["Tag", "Category", "Label"],
        gear: ["Settings", "Configuration", "System"],
    };

    /** Splits pasted clipboard text (`a, b; c\nd`) into deduplicated tokens. */
    function parseBatchClipboardTokens(rawText, options = {}) {
        const str = String(rawText || "").trim();
        if (!str || !/[,;\n\t]/.test(str)) return [];
        const tokens = str.split(/[,;\r\n\t]+/)
            .map((item) => item.trim().replace(/^["']+|["']+$/g, "").trim())
            .filter((item) => item.length > 0 && item.length <= 128);
        const unique = Array.from(new Set(tokens));
        if (options.validateDomain) {
            return unique.map((d) => d.toLowerCase()).filter((d) => FQDN_RE.test(d));
        }
        return unique;
    }

    /** Formats a live UTC offset label for an IANA timezone (`Europe/Warsaw` -> `UTC+01:00 · 18:45`). */
    function formatTimezoneOffsetInfo(tzName, refDate = new Date()) {
        try {
            const parts = new Intl.DateTimeFormat("en-GB", {
                timeZone: tzName,
                timeZoneName: "shortOffset",
                hour: "2-digit",
                minute: "2-digit",
                hour12: false,
            }).formatToParts(refDate);
            const offsetRaw = parts.find((p) => p.type === "timeZoneName")?.value || "UTC";
            const offset = offsetRaw.replace("GMT", "UTC");
            const hh = parts.find((p) => p.type === "hour")?.value || "";
            const mm = parts.find((p) => p.type === "minute")?.value || "";
            return hh && mm ? `${offset} · ${hh}:${mm}` : offset;
        } catch {
            return "UTC";
        }
    }

    /** Builds localized + English keyword string for an icon class (`bi bi-receipt-cutoff`). */
    function resolveIconKeywords(iconClass) {
        const clean = String(iconClass || "").replace(/^bi\s+bi-/, "").toLowerCase();
        const hits = [clean.replaceAll("-", " ")];
        for (const [stem, concepts] of Object.entries(ICON_CONCEPTS)) {
            if (clean.includes(stem)) {
                concepts.forEach((word) => {
                    hits.push(word.toLowerCase());
                    hits.push(String(__t(word)).toLowerCase());
                });
            }
        }
        return Array.from(new Set(hits)).join(" ");
    }

    function enrichIconTomSelect(selectEl) {
        const ts = selectEl?.tomselect || selectEl?._ammonlyTomSelect;
        if (!ts || ts._amIconSynonymsReady) return;
        ts._amIconSynonymsReady = true;
        if (Array.isArray(ts.settings?.searchField) && !ts.settings.searchField.includes("keywords")) {
            ts.settings.searchField.push("keywords");
        }
        Object.keys(ts.options || {}).forEach((val) => {
            ts.options[val].keywords = resolveIconKeywords(val);
        });
    }

    function insertSingleBatchToken(ts, tok, canCreate) {
        const lower = tok.toLowerCase();
        const existingKey = Object.keys(ts.options || {}).find((k) => (
            k.toLowerCase() === lower || String(ts.options[k]?.text || "").toLowerCase() === lower
        ));
        if (existingKey) { ts.addItem(existingKey, true); return; }
        if (!canCreate) return;
        if (typeof ts.settings?.create === "function") {
            ts.settings.create(tok, (created) => {
                if (created?.value) { ts.addOption(created); ts.addItem(created.value, true); }
            });
        } else {
            ts.addOption({ value: tok, text: tok });
            ts.addItem(tok, true);
        }
    }

    function attachBatchPasteToTomSelect(selectEl) {
        const ts = selectEl?.tomselect || selectEl?._ammonlyTomSelect;
        if (!ts || ts._amBatchPasteReady || !selectEl.multiple) return;
        ts._amBatchPasteReady = true;

        const isDomain = selectEl.classList.contains("engine-domain-tomselect");
        const canCreate = Boolean(ts.settings?.create);

        ts.control_input?.addEventListener?.("paste", (e) => {
            const raw = e.clipboardData?.getData?.("text/plain") || "";
            const tokens = parseBatchClipboardTokens(raw, { validateDomain: isDomain });
            if (tokens.length < 2 && !(isDomain && tokens.length === 1 && raw.includes("\n"))) return;
            e.preventDefault();
            tokens.forEach((tok) => insertSingleBatchToken(ts, tok, canCreate));
            ts.setTextboxValue?.("");
            ts.refreshOptions?.(false);
            selectEl.dispatchEvent(new Event("change", { bubbles: true }));
        });

        if (!canCreate && ts.dropdown && !ts.dropdown.querySelector?.(".js-am-ts-bulk-bar")) {
            const bar = document.createElement("div");
            bar.className = "d-flex align-items-center justify-content-between px-2 py-1 border-bottom "
                + "bg-body-tertiary extra-small js-am-ts-bulk-bar";
            const btnAll = Object.assign(document.createElement("button"), {
                type: "button", className: "btn btn-xs btn-ghost-primary py-0 px-1", textContent: __t("Select all"),
            });
            const btnClr = Object.assign(document.createElement("button"), {
                type: "button", className: "btn btn-xs btn-ghost-secondary py-0 px-1", textContent: __t("Clear"),
            });
            btnAll.addEventListener("mousedown", (ev) => {
                ev.preventDefault();
                Object.keys(ts.options || {}).filter((k) => k !== "").forEach((k) => ts.addItem(k, true));
                ts.refreshOptions?.(false);
                selectEl.dispatchEvent(new Event("change", { bubbles: true }));
            });
            btnClr.addEventListener("mousedown", (ev) => { ev.preventDefault(); ts.clear(); });
            bar.append(btnAll, btnClr);
            ts.dropdown.prepend?.(bar);
        }
    }

    function readOptionOffset(selectEl, val) {
        const safe = globalThis.CSS?.escape ? globalThis.CSS.escape(val) : String(val).replaceAll('"', '\\"');
        return selectEl.querySelector(`option[value="${safe}"]`)?.dataset?.offset || "";
    }

    function enhanceTimezoneSelect(selectEl) {
        if (!selectEl || selectEl.dataset?.amTzReady === "1" || selectEl.disabled) return;
        selectEl.dataset.amTzReady = "1";
        const currentVal = selectEl.value || "UTC";

        let allZones = [];
        if (typeof Intl !== "undefined" && typeof Intl.supportedValuesOf === "function") {
            try { allZones = Intl.supportedValuesOf("timeZone"); } catch { allZones = []; }
        }
        const existingValues = new Set(Array.from(selectEl.options || []).map((o) => o.value));
        allZones.forEach((tz) => {
            if (!existingValues.has(tz)) {
                const opt = document.createElement("option");
                opt.value = tz;
                opt.textContent = tz;
                if (tz === currentVal) opt.selected = true;
                selectEl.appendChild(opt);
                existingValues.add(tz);
            }
        });

        const now = new Date();
        Array.from(selectEl.options || []).forEach((opt) => {
            if (opt.value) opt.dataset.offset = formatTimezoneOffsetInfo(opt.value, now);
        });

        if (typeof globalThis.TomSelect === "function" && !selectEl.tomselect) {
            selectEl._ammonlyTomSelect = new globalThis.TomSelect(selectEl, {
                maxOptions: 250,
                searchField: ["text", "offset"],
                render: {
                    option: (data, escape) => {
                        const off = escape(readOptionOffset(selectEl, data.value));
                        const badgeCls = "badge bg-secondary-subtle text-body-secondary font-monospace extra-small";
                        return `<div class="d-flex align-items-center justify-content-between py-1 px-2">`
                            + `<span>${escape(data.text)}</span>`
                            + `<span class="${badgeCls}">${off}</span></div>`;
                    },
                    item: (data, escape) => {
                        const off = escape(readOptionOffset(selectEl, data.value));
                        return `<div class="d-inline-flex align-items-center gap-1.5">`
                            + `<span>${escape(data.text)}</span>`
                            + `<span class="text-body-secondary font-monospace extra-small">(${off})</span></div>`;
                    },
                },
            });
        }
    }

    function guardTomSelectEnterSubmit(selectEl) {
        const ts = selectEl?.tomselect || selectEl?._ammonlyTomSelect;
        if (!ts || ts._amEnterGuarded) return;
        ts._amEnterGuarded = true;
        ts.control_input?.addEventListener?.("keydown", (ev) => {
            if (ev.key === "Enter") ev.preventDefault();
        }, true);
    }

    function init(root = document) {
        const scope = root || document;
        scope.querySelectorAll?.("select.engine-timezone-select")?.forEach(enhanceTimezoneSelect);
        scope.querySelectorAll?.("select[multiple]")?.forEach(attachBatchPasteToTomSelect);
        scope.querySelectorAll?.("select.engine-icon-select, select[data-uitype='icon']")?.forEach(enrichIconTomSelect);
        scope.querySelectorAll?.("select.tomselected, select[data-ts-initialized]")?.forEach(guardTomSelectEnterSubmit);
    }

    if (typeof document !== "undefined") {
        const boot = () => setTimeout(() => init(document), 0);
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
        else boot();
        document.addEventListener?.("htmx:afterSwap", (e) => setTimeout(() => init(e?.detail?.target || document), 0));
    }

    globalThis.AmmonlyTomSelectFastEntry = Object.freeze({
        init, parseBatchClipboardTokens, formatTimezoneOffsetInfo, resolveIconKeywords,
    });
})();
