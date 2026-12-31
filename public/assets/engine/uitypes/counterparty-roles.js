/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file counterparty-roles.js
 * @description Interactive multi-party selector & immutable snapshot copy controller for UIType 7012
 *              (`counterparty_roles`: Buyer, optional Recipient, optional Payer).
 */
(() => {
    const __t = (key) => (globalThis.AmmonlyUtils?.t || globalThis.t || globalThis.AmmonlyI18n?.t)?.(key) ?? key;

    function parseSnap(raw) {
        if (!raw || typeof raw !== "string" || !raw.trim().startsWith("{")) return {};
        try {
            const obj = JSON.parse(raw);
            return obj && typeof obj === "object" && !Array.isArray(obj) ? obj : {};
        } catch {
            return {};
        }
    }

    function formatCopySummary(snap) {
        if (!snap || typeof snap !== "object") return "";
        const parts = [];
        const tax = String(snap.nip || snap.eu_vat_id || snap.foreign_tax_id || snap.tax_identifier || "").trim();
        if (tax) parts.push(`NIP/ID: ${tax}`);
        const addr = [snap.address_line_1, snap.address_line_2].filter(Boolean).join(" ").trim();
        if (addr) parts.push(addr);
        const rawCountry = String(snap.country_code || "").trim();
        if (rawCountry) {
            const cat = globalThis.AmmonlyCountryCatalog;
            const iso = cat?.normalizeCode ? (cat.normalizeCode(rawCountry) || rawCountry) : rawCountry;
            const name = cat?.getDisplayName ? cat.getDisplayName(iso) : "";
            parts.push(name && name !== iso ? `${name} [${iso}]` : `[${iso}]`);
        }
        return parts.join(" • ");
    }

    function syncRolePanel(widget, role) {
        const snapInput = widget.querySelector(`.js-cp-snap-input[data-role="${role}"]`);
        const panel = widget.querySelector(`.js-cp-role-panel[data-role="${role}"]`);
        if (!snapInput || !panel) return;
        const snap = parseSnap(snapInput.value);
        const summaryEl = panel.querySelector(".js-cp-copy-summary");
        if (summaryEl) {
            const summaryText = formatCopySummary(snap);
            summaryEl.textContent = summaryText ? `${__t("Copied on document")}: ${summaryText}` : "";
        }
        panel.querySelectorAll(".js-cp-snap-field").forEach((inp) => {
            const key = inp.dataset.snapKey;
            if (key && document.activeElement !== inp) {
                const nextVal = String(snap[key] ?? "");
                inp.value = nextVal;
                if (inp.tomselect && inp.tomselect.getValue() !== nextVal) {
                    inp.tomselect.setValue(nextVal, true);
                }
            }
        });
    }

    function writeSnapPatch(widget, role, patch) {
        const snapInput = widget.querySelector(`.js-cp-snap-input[data-role="${role}"]`);
        if (!snapInput) return;
        const merged = { ...parseSnap(snapInput.value), ...patch };
        snapInput.value = Object.keys(merged).some((k) => String(merged[k] ?? "").trim() !== "")
            ? JSON.stringify(merged)
            : "";
        syncRolePanel(widget, role);
    }

    async function fetchPartySnapshot(widget, entityType, entityId) {
        const base = widget.dataset.snapshotEndpoint || "/api/v1/accounting/counterparty-snapshot";
        const url = `${base}?entity_type=${encodeURIComponent(entityType)}&id=${encodeURIComponent(entityId)}`;
        const client = globalThis.AmmonlyApiClient;
        if (!client?.get) return null;
        try {
            const res = await client.get(url);
            return res?.data?.snapshot || null;
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            return null;
        }
    }

    async function fetchRelationOptions(widget, role, query) {
        const buyerType = widget.querySelector(".js-cp-buyer-type")?.value || "company";
        const fieldKey = role === "buyer" && buyerType === "person" ? "contact_id" : "company_id";
        const targetMod = fieldKey === "contact_id" ? "contacts" : "companies";
        const base = widget.dataset.optionsEndpoint || "/api/v1/engine/invoices/relation-options";
        const url = `${base}?field_key=${encodeURIComponent(fieldKey)}`
            + `&target_module=${encodeURIComponent(targetMod)}&q=${encodeURIComponent(query)}&limit=15`;
        const client = globalThis.AmmonlyApiClient;
        if (!client?.get) return [];
        try {
            const res = await client.get(url);
            const list = res?.data?.options || res?.data?.items || res?.options || res?.data || [];
            return Array.isArray(list) ? list : [];
        } catch {
            return [];
        }
    }

    function applySelectedRoleId(widget, role, id, isPersonBuyer) {
        if (role !== "buyer") {
            const roleInp = widget.querySelector(`.js-cp-id-input[data-role="${role}"]`);
            if (roleInp) roleInp.value = id;
            return;
        }
        const compInp = widget.querySelector('.js-cp-id-input[data-role="buyer"]');
        const contInp = widget.querySelector(".js-cp-contact-input");
        if (compInp) compInp.value = isPersonBuyer ? "" : id;
        if (contInp) contInp.value = isPersonBuyer ? id : "";
    }

    function applyFetchedSnapshot(widget, role, searchInp, snap) {
        if (!snap || typeof snap !== "object") return;
        const snapInput = widget.querySelector(`.js-cp-snap-input[data-role="${role}"]`);
        if (snapInput) snapInput.value = JSON.stringify(snap);
        if (searchInp && snap.name) searchInp.value = String(snap.name);
        syncRolePanel(widget, role);
    }

    function selectCounterpartyOption(widget, role, item) {
        const id = String(item.id ?? item.value ?? "").trim();
        const label = String(item.label ?? item.text ?? item.name ?? "").trim();
        const buyerType = widget.querySelector(".js-cp-buyer-type")?.value || "company";
        const isPersonBuyer = role === "buyer" && buyerType === "person";

        applySelectedRoleId(widget, role, id, isPersonBuyer);
        const searchInp = widget.querySelector(`.js-cp-search-input[data-role="${role}"]`);
        if (searchInp) searchInp.value = label;
        writeSnapPatch(widget, role, { name: label, source_id: Number(id) || null });
        if (id) {
            fetchPartySnapshot(widget, isPersonBuyer ? "person" : "company", id)
                .then((snap) => applyFetchedSnapshot(widget, role, searchInp, snap));
        }
    }

    function renderDropdown(widget, role, dropdown, options) {
        dropdown.textContent = "";
        if (!options.length) {
            dropdown.classList.remove("show");
            return;
        }
        options.forEach((opt) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "dropdown-item small text-truncate py-1 px-2";
            btn.textContent = String(opt.label ?? opt.text ?? opt.name ?? `#${opt.id}`);
            btn.addEventListener("mousedown", (e) => {
                e.preventDefault();
                dropdown.classList.remove("show");
                selectCounterpartyOption(widget, role, opt);
            });
            dropdown.appendChild(btn);
        });
        dropdown.classList.add("show");
    }

    function bindRolePanel(widget, role) {
        const panel = widget.querySelector(`.js-cp-role-panel[data-role="${role}"]`);
        if (!panel) return;
        syncRolePanel(widget, role);

        const searchInp = panel.querySelector(".js-cp-search-input");
        const dropdown = panel.querySelector(".js-cp-dropdown");
        let timer = null;
        if (searchInp && dropdown && widget.dataset.readonly !== "1") {
            const triggerSearch = () => {
                clearTimeout(timer);
                timer = setTimeout(async () => {
                    const opts = await fetchRelationOptions(widget, role, searchInp.value.trim());
                    renderDropdown(widget, role, dropdown, opts);
                }, 180);
            };
            searchInp.addEventListener("focus", triggerSearch);
            searchInp.addEventListener("input", triggerSearch);
            searchInp.addEventListener("blur", () => {
                setTimeout(() => dropdown.classList.remove("show"), 160);
            });
        }

        const editBtn = panel.querySelector(".js-cp-edit-copy-btn");
        const editor = panel.querySelector(".js-cp-copy-editor");
        if (editBtn && editor) {
            editBtn.addEventListener("click", () => editor.classList.toggle("d-none"));
        }

        panel.querySelectorAll(".js-cp-snap-field").forEach((inp) => {
            const syncField = () => {
                const key = inp.dataset.snapKey;
                if (!key) return;
                const val = key === "country_code" ? inp.value.toUpperCase().trim() : inp.value;
                writeSnapPatch(widget, role, { [key]: val });
                if (key === "name" && searchInp) searchInp.value = val;
            };
            inp.addEventListener("input", syncField);
            inp.addEventListener("change", syncField);
        });
    }

    function initWidget(widget) {
        if (!widget || widget.dataset.cpBound === "1") return;
        widget.dataset.cpBound = "1";

        ["buyer", "recipient", "payer"].forEach((role) => bindRolePanel(widget, role));

        widget.querySelectorAll(".js-cp-type-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                const entityType = btn.dataset.entityType || "company";
                const typeInp = widget.querySelector(".js-cp-buyer-type");
                if (typeInp) typeInp.value = entityType;
                widget.querySelectorAll(".js-cp-type-btn").forEach((b) => {
                    b.classList.toggle("active", b === btn);
                });
                const compInp = widget.querySelector('.js-cp-id-input[data-role="buyer"]');
                const contInp = widget.querySelector(".js-cp-contact-input");
                const snapInp = widget.querySelector('.js-cp-snap-input[data-role="buyer"]');
                const searchInp = widget.querySelector('.js-cp-search-input[data-role="buyer"]');
                if (compInp) compInp.value = "";
                if (contInp) contInp.value = "";
                if (snapInp) snapInp.value = "";
                if (searchInp) searchInp.value = "";
                syncRolePanel(widget, "buyer");
            });
        });

        widget.querySelectorAll(".js-cp-role-toggle").forEach((toggle) => {
            toggle.addEventListener("change", () => {
                const role = toggle.dataset.role;
                const panel = widget.querySelector(`.js-cp-role-panel[data-role="${role}"]`);
                const idInp = widget.querySelector(`.js-cp-id-input[data-role="${role}"]`);
                const snapInp = widget.querySelector(`.js-cp-snap-input[data-role="${role}"]`);
                const searchInp = widget.querySelector(`.js-cp-search-input[data-role="${role}"]`);
                if (panel) panel.classList.toggle("d-none", !toggle.checked);
                if (!toggle.checked) {
                    if (idInp) idInp.value = "";
                    if (snapInp) snapInp.value = "";
                    if (searchInp) searchInp.value = "";
                    syncRolePanel(widget, role);
                }
            });
        });
    }

    function initAll(scope = document) {
        if (!scope?.querySelectorAll) return;
        scope.querySelectorAll(".js-counterparty-roles-widget").forEach(initWidget);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => initAll(document));
        } else {
            initAll(document);
        }
        document.addEventListener("htmx:afterSwap", (e) => initAll(e.detail?.target || document));
    }

    globalThis.AmmonlyCounterpartyRoles = { initAll, initWidget, formatCopySummary };
})();
