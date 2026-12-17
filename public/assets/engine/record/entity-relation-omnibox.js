/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";
/** @file entity-relation-omnibox.js - Multi-Module Omnibox (UIType 7011) search, pills, cascade, inline edit. */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const debounceTimers = new WeakMap();
    const PILL_CLS = "badge bg-primary-subtle text-primary-emphasis border border-primary-subtle "
        + "d-inline-flex align-items-center gap-1 fw-medium engine-omnibox-pill";
    function prefixUrl(rawUrl) {
        if (!rawUrl) return "";
        if (globalThis.AmmonlyUtils?.prefixPath) return globalThis.AmmonlyUtils.prefixPath(rawUrl);
        const m = /^\/(panel|helpdesk|crm|shop)(?=\/|$)/i.exec(String(globalThis.location?.pathname || ""));
        const tier = document.body?.dataset?.basePath || (m ? `/${m[1].toLowerCase()}` : "");
        return tier && rawUrl.startsWith("/") && !rawUrl.startsWith(`${tier}/`) ? `${tier}${rawUrl}` : rawUrl;
    }

    function parseSlotsMeta(box) {
        try {
            const parsed = JSON.parse(box?.dataset?.slots || "[]");
            return Array.isArray(parsed) ? parsed : [];
        } catch { return []; }
    }
    function resolveSlotForModule(box, targetModule, hintedSlotKey) {
        const slots = parseSlotsMeta(box);
        if (hintedSlotKey && slots.some((s) => s.slot_key === hintedSlotKey)) {
            return slots.find((s) => s.slot_key === hintedSlotKey) || null;
        }
        return slots.find((s) => Array.isArray(s.modules) && s.modules.some((m) => m.name === targetModule)) || null;
    }
    function findSlotInput(box, slotKey) {
        const local = Array.from(box.querySelectorAll(".js-omnibox-slot-input"))
            .find((el) => el.dataset.slotKey === slotKey);
        if (local) return local;
        const scope = box.closest("form") || document;
        return Array.from(scope.querySelectorAll("input[type='hidden'], input"))
            .find((el) => el.name === slotKey) || null;
    }
    const readSlotValue = (box, slotKey) => String(findSlotInput(box, slotKey)?.value || "").trim();

    function writeSlotValue(box, slotKey, nextVal) {
        const inp = findSlotInput(box, slotKey);
        if (inp) {
            inp.value = nextVal;
            inp.dispatchEvent(new Event("change", { bubbles: true }));
        }
        const scope = box.closest("form") || document;
        const standalone = Array.from(scope.querySelectorAll(".engine-polymorphic-group"))
            .find((g) => g.dataset.fieldKey === slotKey);
        if (standalone && nextVal.includes(":") && globalThis.AmmonlyRelationPolymorphic) {
            const [tMod, rId] = nextVal.split(":");
            globalThis.AmmonlyRelationPolymorphic.setPolymorphicGroupValue(standalone, tMod, rId);
        }
    }

    function buildBadgeContent(node, iconCls, moduleLabel, labelText) {
        const icon = document.createElement("i");
        icon.className = iconCls || "bi bi-link-45deg";
        icon.setAttribute("aria-hidden", "true");
        const modSpan = document.createElement("span");
        modSpan.className = "opacity-75";
        modSpan.textContent = `${moduleLabel}:`;
        const lblSpan = document.createElement("span");
        lblSpan.className = "text-truncate";
        lblSpan.textContent = labelText;
        node.append(icon, modSpan, lblSpan);
    }
    function createPillElement(item, removable) {
        const pill = document.createElement("span");
        pill.className = `${PILL_CLS} js-omnibox-pill`;
        Object.assign(pill.dataset, {
            slotKey: item.slotKey, targetModule: item.targetModule, recordId: String(item.id),
            moduleLabel: item.moduleLabel, icon: item.icon || "bi bi-link-45deg", label: item.label
        });
        buildBadgeContent(pill, pill.dataset.icon, item.moduleLabel, item.label);
        if (removable) {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "btn-close btn-close-sm ms-1 p-0 js-omnibox-pill-remove";
            btn.dataset.slotKey = item.slotKey;
            btn.setAttribute("aria-label", __t("Clear"));
            pill.appendChild(btn);
        }
        return pill;
    }
    function upsertPill(box, item) {
        const container = box.querySelector(".js-omnibox-pills");
        if (!container) return;
        Array.from(container.querySelectorAll(".js-omnibox-pill"))
            .filter((el) => el.dataset.slotKey === item.slotKey)
            .forEach((el) => el.remove());
        container.appendChild(createPillElement(item, true));
    }
    function closeDropdown(box) {
        const dd = box?.querySelector(".js-omnibox-dropdown");
        if (dd) { dd.classList.remove("show"); dd.replaceChildren(); }
    }

    function fetchRecordSummary(moduleName, recordId) {
        if (!globalThis.AmmonlyApiClient?.raw || !moduleName || !recordId) return Promise.resolve(null);
        return globalThis.AmmonlyApiClient.raw(prefixUrl(`/api/v1/engine/${moduleName}/${recordId}`), {
            headers: { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" }
        })
            .then((res) => (res.ok ? res.json() : null))
            .then((json) => json?.data?.record || json?.data || null)
            .catch(() => null);
    }

    function extractRecordTitle(rec, fallbackId) {
        if (!rec || typeof rec !== "object") return `#${fallbackId}`;
        const keys = [
            "company_name", "partner_name", "supplier_name", "opportunity_name", "contract_name",
            "project_name", "campaign_name", "subject", "title", "name", "quote_number",
            "order_number", "invoice_number", "ticket_number"
        ];
        for (const k of keys) {
            if (typeof rec[k] === "string" && rec[k].trim() !== "") return rec[k].trim();
        }
        const full = [rec.first_name, rec.last_name].filter(Boolean).join(" ").trim();
        return full !== "" ? full : `#${fallbackId}`;
    }

    async function cascadeParentIfEmpty(box, targetModule, recordId) {
        const slot = resolveSlotForModule(box, targetModule, "");
        if (!slot || readSlotValue(box, slot.slot_key) !== "") return null;
        const rec = await fetchRecordSummary(targetModule, recordId);
        if (!rec) return null;
        const modMeta = slot.modules.find((m) => m.name === targetModule);
        applyOmniboxSelection(box, {
            id: recordId, target_module: targetModule, slot_field_key: slot.slot_key,
            module_label: modMeta?.label || targetModule,
            module_icon: modMeta?.icon || "bi bi-link-45deg",
            label: extractRecordTitle(rec, recordId)
        }, false);
        return rec;
    }

    async function runUpwardCascade(box, targetModule, recordId) {
        const rec = await fetchRecordSummary(targetModule, recordId);
        if (!rec) return;
        const processMap = [
            ["opportunity_id", "opportunities"], ["contract_id", "contracts"],
            ["project_id", "projects"], ["campaign_id", "campaigns"]
        ];
        let parentRec = null;
        for (const [fk, mod] of processMap) {
            if (Number(rec[fk]) > 0) {
                parentRec = await cascadeParentIfEmpty(box, mod, Number(rec[fk]));
                break;
            }
        }
        const partyPairs = [["company_id", "companies"], ["partner_id", "partners"], ["supplier_id", "suppliers"]];
        for (const [fk, mod] of partyPairs) {
            const pId = Number(rec[fk] || parentRec?.[fk] || 0);
            if (pId > 0) { await cascadeParentIfEmpty(box, mod, pId); break; }
        }
    }
    function applyOmniboxSelection(box, rawItem, allowCascade = true) {
        const targetModule = String(rawItem.target_module || "");
        const id = rawItem.record_id ?? rawItem.id;
        if (!box || !targetModule || !id) return;
        const hintedSlot = String(rawItem.slot_field_key || rawItem.slot_field || "");
        const slot = resolveSlotForModule(box, targetModule, hintedSlot);
        if (!slot) return;
        const modMeta = slot.modules.find((m) => m.name === targetModule);
        const pillData = {
            slotKey: slot.slot_key, targetModule, id,
            moduleLabel: String(rawItem.module_label || rawItem.target_label || modMeta?.label || targetModule),
            icon: String(rawItem.module_icon || rawItem.target_icon || modMeta?.icon || "bi bi-link-45deg"),
            label: String(rawItem.label || rawItem.text || `#${id}`)
        };
        writeSlotValue(box, slot.slot_key, `${targetModule}:${id}`);
        upsertPill(box, pillData);
        const input = box.querySelector(".js-omnibox-search-input");
        if (input) input.value = "";
        closeDropdown(box);
        box.dispatchEvent(new CustomEvent("omnibox:change", { bubbles: true, detail: pillData }));
        if (allowCascade) runUpwardCascade(box, targetModule, id);
    }

    function renderDropdownItems(box, items) {
        const dd = box.querySelector(".js-omnibox-dropdown");
        if (!dd) return;
        dd.replaceChildren();
        if (!Array.isArray(items) || items.length === 0) {
            const empty = document.createElement("div");
            empty.className = "px-2 py-1 text-body-secondary small fst-italic";
            empty.textContent = __t("No results");
            dd.appendChild(empty);
            dd.classList.add("show");
            return;
        }
        items.forEach((item, idx) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "dropdown-item d-flex align-items-center justify-content-between gap-2 py-1 px-2 small"
                + (idx === 0 ? " active" : "");
            btn.setAttribute("role", "option");
            const left = document.createElement("span");
            left.className = "d-inline-flex align-items-center gap-1 text-truncate";
            const ic = document.createElement("i");
            ic.className = `${item.module_icon || item.target_icon || "bi bi-link-45deg"} text-primary`;
            const modBadge = document.createElement("span");
            modBadge.className = "badge bg-body-secondary text-body-secondary border";
            modBadge.textContent = String(item.module_label || item.target_label || item.target_module || "");
            const txt = document.createElement("span");
            txt.className = "fw-medium text-truncate";
            txt.textContent = String(item.label || item.text || "");
            left.append(ic, modBadge, txt);
            btn.appendChild(left);
            if (item.sublabel) {
                const sub = document.createElement("span");
                sub.className = "text-body-secondary extra-small text-truncate ms-2";
                sub.textContent = String(item.sublabel);
                btn.appendChild(sub);
            }
            btn.addEventListener("mousedown", (e) => { e.preventDefault(); applyOmniboxSelection(box, item, true); });
            dd.appendChild(btn);
        });
        dd.classList.add("show");
    }

    function queryOmniboxOptions(box, query) {
        const rawUrl = box.dataset.autocompleteUrl || "";
        if (!rawUrl || query.length < 2 || !globalThis.AmmonlyApiClient?.raw) { closeDropdown(box); return; }
        const base = prefixUrl(rawUrl);
        const sep = base.includes("?") ? "&" : "?";
        const ctxParty = encodeURIComponent(readSlotValue(box, "related_party_ref"));
        const ctxProc = encodeURIComponent(readSlotValue(box, "process_ref"));
        const url = `${base}${sep}q=${encodeURIComponent(query)}&limit=20`
            + (ctxParty ? `&context_party=${ctxParty}` : "") + (ctxProc ? `&context_process=${ctxProc}` : "");
        globalThis.AmmonlyApiClient.raw(url, {
            headers: { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" }
        })
            .then((res) => res.json())
            .then((json) => renderDropdownItems(box, json?.data?.items || []))
            .catch(() => closeDropdown(box));
    }

    function removeSlotPill(box, slotKey) {
        if (!box || !slotKey) return;
        writeSlotValue(box, slotKey, "");
        Array.from(box.querySelectorAll(".js-omnibox-pill"))
            .filter((el) => el.dataset.slotKey === slotKey).forEach((el) => el.remove());
        box.dispatchEvent(new CustomEvent("omnibox:change", { bubbles: true, detail: { slotKey, cleared: true } }));
    }

    function syncDisplayBoxFromEditor(displayBox, editor, serverBadges) {
        if (!displayBox) return;
        displayBox.replaceChildren();
        const pills = Array.isArray(serverBadges) && serverBadges.length > 0
            ? serverBadges.map((b) => ({
                module: b.module, id: b.id, label: b.label, moduleLabel: b.module_label || b.module,
                icon: b.icon || "bi bi-link-45deg", linkable: b.linkable !== false,
            }))
            : Array.from(editor.querySelectorAll(".js-omnibox-pill")).map((el) => ({
                module: el.dataset.targetModule, id: el.dataset.recordId, label: el.dataset.label,
                moduleLabel: el.dataset.moduleLabel, icon: el.dataset.icon, linkable: true,
            }));
        if (pills.length === 0) {
            const dash = document.createElement("span");
            dash.className = "engine-field-value-text text-body-secondary";
            dash.textContent = "-";
            displayBox.appendChild(dash);
            return;
        }
        pills.forEach((p) => {
            const node = document.createElement(p.linkable ? "a" : "span");
            node.className = `${PILL_CLS} text-decoration-none`;
            if (p.linkable) node.href = prefixUrl(`/${encodeURIComponent(p.module)}/${encodeURIComponent(p.id)}`);
            buildBadgeContent(node, p.icon, p.moduleLabel, p.label);
            displayBox.appendChild(node);
        });
    }

    function startDetailInlineEdit(row, moduleName, recordId, fieldKey) {
        if (row.classList.contains("engine-detail-inline-active")) return;
        const editor = row.querySelector(".js-detail-omnibox-editor");
        const displayBox = row.querySelector(".js-detail-display-box");
        const inputs = editor ? Array.from(editor.querySelectorAll(".js-omnibox-slot-input")) : [];
        if (!editor || inputs.length === 0) return;
        const orig = new Map(inputs.map((inp) => [inp.dataset.slotKey, inp.value]));
        const origPills = editor.querySelector(".js-omnibox-pills")?.cloneNode(true);
        inputs.forEach((inp) => { inp.disabled = false; });
        displayBox?.classList.add("d-none");
        editor.classList.remove("d-none");
        row.classList.add("engine-detail-inline-active");
        const actions = document.createElement("div");
        actions.className = "engine-detail-inline-actions";
        actions.innerHTML = '<button type="button" class="btn btn-sm btn-icon btn-success js-inline-save">'
            + '<i class="bi bi-check2 fs-5" aria-hidden="true"></i></button>'
            + '<button type="button" class="btn btn-sm btn-icon btn-ghost-secondary js-inline-cancel">'
            + '<i class="bi bi-x-lg fs-6" aria-hidden="true"></i></button>';
        row.appendChild(actions);
        const saveBtn = actions.querySelector(".js-inline-save");
        const cancelBtn = actions.querySelector(".js-inline-cancel");
        editor.querySelector(".js-omnibox-search-input")?.focus();
        const finish = () => {
            closeDropdown(editor);
            inputs.forEach((inp) => { inp.disabled = true; });
            editor.classList.add("d-none");
            displayBox?.classList.remove("d-none");
            row.classList.remove("engine-detail-inline-active");
            actions.remove();
        };
        cancelBtn.addEventListener("click", () => {
            inputs.forEach((inp) => { inp.value = orig.get(inp.dataset.slotKey) || ""; });
            if (origPills) editor.querySelector(".js-omnibox-pills")?.replaceWith(origPills);
            finish();
        });
        saveBtn.addEventListener("click", async () => {
            const payload = Object.fromEntries(inputs.map((inp) => [inp.dataset.slotKey, inp.value]));
            saveBtn.disabled = true;
            const csrf = globalThis.AmmonlyApiClient?.getCsrfToken?.()
                || document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
            const url = prefixUrl(`/htmx/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}`);
            try {
                const res = await globalThis.AmmonlyApiClient.raw(url, {
                    method: "PUT",
                    headers: {
                        "Content-Type": "application/json", "Accept": "application/json",
                        "X-CSRF-Token": csrf, "X-Requested-With": "XMLHttpRequest"
                    },
                    body: JSON.stringify(payload)
                });
                const json = await res.json();
                if (!res.ok || json.success === false) { saveBtn.disabled = false; return; }
                syncDisplayBoxFromEditor(displayBox, editor, json?.data?.[`${fieldKey}_badges`]);
                finish();
            } catch { saveBtn.disabled = false; }
        });
    }

    document.addEventListener("input", (e) => {
        const input = e.target?.closest?.(".js-omnibox-search-input");
        const box = input?.closest(".engine-relation-omnibox");
        if (!input || !box) return;
        clearTimeout(debounceTimers.get(input));
        debounceTimers.set(input, setTimeout(() => queryOmniboxOptions(box, input.value.trim()), 180));
    });

    function stepActiveDropdownOption(opts, step) {
        const curIdx = opts.findIndex((o) => o.classList.contains("active"));
        const prevIdx = curIdx <= 0 ? opts.length - 1 : curIdx - 1;
        const nextIdx = step > 0 ? (curIdx + 1) % opts.length : prevIdx;
        opts.forEach((o, i) => o.classList.toggle("active", i === nextIdx));
    }

    function triggerActiveDropdownOption(opts) {
        const curIdx = opts.findIndex((o) => o.classList.contains("active"));
        (opts[curIdx >= 0 ? curIdx : 0])?.dispatchEvent(new MouseEvent("mousedown", { bubbles: true }));
    }

    function handleOmniboxKeydown(e) {
        const input = e.target?.closest?.(".js-omnibox-search-input");
        const box = input?.closest(".engine-relation-omnibox");
        const dd = box?.querySelector(".js-omnibox-dropdown");
        if (!input || !box || !dd) return;
        const opts = Array.from(dd.querySelectorAll(".dropdown-item"));
        if ((e.key === "ArrowDown" || e.key === "ArrowUp") && opts.length > 0) {
            e.preventDefault();
            stepActiveDropdownOption(opts, e.key === "ArrowDown" ? 1 : -1);
        } else if (e.key === "Enter" && dd.classList.contains("show") && opts.length > 0) {
            e.preventDefault();
            triggerActiveDropdownOption(opts);
        } else if (e.key === "Escape") {
            closeDropdown(box);
        } else if (e.key === "Backspace" && input.value === "") {
            const last = Array.from(box.querySelectorAll(".js-omnibox-pill")).at(-1);
            if (last?.dataset?.slotKey) removeSlotPill(box, last.dataset.slotKey);
        }
    }

    const boundKeydownInputs = new WeakSet();
    document.addEventListener("focusin", (e) => {
        const inp = e.target?.closest?.(".js-omnibox-search-input");
        if (inp && !boundKeydownInputs.has(inp)) {
            boundKeydownInputs.add(inp); inp.addEventListener("keydown", handleOmniboxKeydown);
        }
    });
    document.addEventListener("click", (e) => {
        const rmBtn = e.target?.closest?.(".js-omnibox-pill-remove");
        if (rmBtn) {
            e.preventDefault(); e.stopPropagation();
            removeSlotPill(rmBtn.closest(".engine-relation-omnibox"), rmBtn.dataset.slotKey || "");
            return;
        }
        if (e.target?.closest?.(".js-omnibox-control") && !e.target?.closest?.("a, button")) {
            e.target.closest(".js-omnibox-control").querySelector(".js-omnibox-search-input")?.focus();
        }
        document.querySelectorAll(".engine-relation-omnibox")
            .forEach((b) => { if (!b.contains(e.target)) closeDropdown(b); });
    });

    globalThis.AmmonlyRelationOmnibox = {
        applyOmniboxSelection, removeSlotPill, queryOmniboxOptions, startDetailInlineEdit
    };
})();
