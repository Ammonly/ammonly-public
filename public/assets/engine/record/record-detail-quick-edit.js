/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record-detail-quick-edit.js
 * @description Coordinates in-place inline and modal quick editing on Record Detail views.
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SIMPLE_INLINE_UITYPES = new Set([
        "string_input", "text", "text_area", "textarea", "email", "email_input",
        "phone", "phone_input", "tel", "url", "url_input", "website", "link",
        "integer_number", "bigint_number", "decimal_number", "currency_amount",
        "date", "date_picker", "boolean", "toggle", "boolean_toggle", "ip_address"
    ]);
    function resolveTierPrefix() {
        const explicit = typeof globalThis.AmmonlyUtils?.resolveBasePath === "function"
            ? globalThis.AmmonlyUtils.resolveBasePath()
            : document.body?.dataset?.basePath;
        const clean = String(explicit ?? "").trim();
        if (clean !== "" && !/^[a-z]+_$/i.test(clean)) return clean.startsWith("/") ? clean : `/${clean}`;
        const m = /^\/(panel|helpdesk|crm|shop)(?=\/|$)/i.exec(String(globalThis.location?.pathname || ""));
        return m ? `/${m[1].toLowerCase()}` : "";
    }
    function buildEngineQuickUpdateUrl(moduleName, recordId) {
        const raw = `/htmx/engine/${encodeURIComponent(moduleName)}/${encodeURIComponent(recordId)}`;
        const tierPrefix = resolveTierPrefix();
        const fallbackPath = tierPrefix ? `${tierPrefix}${raw}` : raw;
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(raw) : fallbackPath;
    }
    function isSafeClientUrl(rawUrl) {
        const u = String(rawUrl || "").trim();
        if (u === "" || /[\u0000-\u001F\u007F\s]/.test(u)) return false;
        if (u.startsWith("/")) return !u.startsWith("//") && !u.startsWith("/\\");
        return /^(?:https?:\/\/|mailto:|tel:)/i.test(u);
    }
    function decodeOnceOrRaw(val) {
        try { return decodeURI(val); } catch { return val; }
    }
    function toSafeEncodedUrl(rawUrl, allowMailTel) {
        const trimmed = String(rawUrl || "").trim();
        if (!isSafeClientUrl(trimmed)) return null;
        const lower = trimmed.toLowerCase();
        const prefixes = allowMailTel
            ? ["https://", "http://", "mailto:", "tel:"]
            : ["https://", "http://"];
        if (trimmed.startsWith("/")) return "/" + encodeURI(decodeOnceOrRaw(trimmed.slice(1)));
        const matched = prefixes.find((p) => lower.startsWith(p));
        return matched ? matched + encodeURI(decodeOnceOrRaw(trimmed.slice(matched.length))) : null;
    }
    function syncAnchorElementHref(textEl, strVal) {
        const href = textEl.getAttribute("href") || "";
        const trimmed = strVal.trim();
        if (href.startsWith("mailto:")) {
            textEl.setAttribute("href", toSafeEncodedUrl(`mailto:${trimmed}`, true) || "#");
            textEl.dataset.email = strVal;
        } else if (href.startsWith("tel:")) {
            textEl.setAttribute("href", toSafeEncodedUrl(`tel:${trimmed}`, true) || "#");
        } else if (!textEl.id?.startsWith("link-record-")) {
            textEl.setAttribute("href", toSafeEncodedUrl(trimmed, true) || "#");
        }
        textEl.setAttribute("title", strVal);
    }
    function syncLogoThumbnailSrc(row, strVal) {
        const imgEl = row.querySelector("img.engine-logo-thumbnail");
        if (!imgEl || strVal === "") return;
        const safeSrc = toSafeEncodedUrl(strVal, false);
        if (safeSrc && !/[<>'"]/.test(strVal)) imgEl.setAttribute("src", safeSrc);
    }
    function syncRowDisplayValue(row, _fieldKey, rawValue) {
        const tagsBox = row.querySelector(".js-tags-badge-container");
        if (tagsBox && typeof globalThis.AmmonlyTagsInput?.renderTagsDetailBadges === "function") {
            globalThis.AmmonlyTagsInput.renderTagsDetailBadges(tagsBox, rawValue);
            return;
        }
        const strVal = rawValue !== null && rawValue !== undefined ? String(rawValue) : "";
        const textEl = row.querySelector(".engine-field-value-text");
        if (textEl) {
            textEl.textContent = strVal !== "" ? strVal : "-";
            if (textEl.tagName === "A") syncAnchorElementHref(textEl, strVal);
        }
        syncLogoThumbnailSrc(row, strVal);
    }

    function flashRowSuccess(row) {
        row.classList.remove("engine-detail-flash-success");
        row.getBoundingClientRect?.();
        row.classList.add("engine-detail-flash-success");
    }

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    function notify(type, message) {
        if (typeof globalThis.showToast === "function") globalThis.showToast(type, message);
        else if (typeof globalThis.AmmonlyToast?.show === "function") globalThis.AmmonlyToast.show(message, type);
    }

    /** Creates Save/Cancel inline action buttons container. */
    function createInlineActionsWrapper() {
        const actionsWrapper = document.createElement("div");
        actionsWrapper.className = "engine-detail-inline-actions";
        actionsWrapper.innerHTML = `<button type="button" class="btn btn-sm btn-icon btn-success js-inline-save"
            title="Save (Enter)" aria-label="Save field value"><i class="bi bi-check2 fs-5" aria-hidden="true"></i>
            </button><button type="button" class="btn btn-sm btn-icon btn-ghost-secondary js-inline-cancel"
            title="Cancel (Esc)" aria-label="Cancel editing"><i class="bi bi-x-lg fs-6" aria-hidden="true"></i>
            </button>`;
        return actionsWrapper;
    }

    async function putEngineQuickUpdate(moduleName, recordId, payload, saveBtn) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status"></span>';
        try {
            const res = await globalThis.AmmonlyApiClient.raw(buildEngineQuickUpdateUrl(moduleName, recordId), {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json", "Accept": "application/json",
                    "X-CSRF-Token": getCsrfToken(), "X-Requested-With": "XMLHttpRequest"
                },
                body: JSON.stringify(payload)
            });
            const json = await res.json();
            if (!res.ok || json.success === false) {
                notify("danger", json?.error || json?.message || __t("Failed to update field."));
                saveBtn.disabled = false;
                saveBtn.innerHTML = '<i class="bi bi-check2 fs-5"></i>';
                return null;
            }
            return json;
        } catch (err) {
            notify("danger", err instanceof Error ? err.message : __t("Network error."));
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<i class="bi bi-check2 fs-5"></i>';
            return null;
        }
    }

    /** Handles in-place inline editing for simple field controls. */
    function startInlineEdit(row, moduleName, recordId, fieldKey) {
        if (row.classList.contains("engine-detail-inline-active")) return;
        const input = row.querySelector(`#field-${fieldKey}`)
            || row.querySelector(`input[name="${fieldKey}"], select[name="${fieldKey}"], textarea[name="${fieldKey}"]`);
        if (!input) { openComplexModalEdit(row, moduleName, recordId, fieldKey); return; }
        const displayBox = row.querySelector(".js-detail-display-box");
        if (displayBox && input.classList.contains("js-detail-inline-input")) {
            displayBox.classList.add("d-none");
            input.classList.remove("d-none");
        }
        row.classList.add("engine-detail-inline-active");
        row.dataset.originalVal = String(input.type === "checkbox" ? input.checked : input.value);
        input.disabled = false;
        input.readOnly = false;
        input.focus();

        const actionsWrapper = createInlineActionsWrapper();
        row.appendChild(actionsWrapper);
        const saveBtn = actionsWrapper.querySelector(".js-inline-save");
        const cancelBtn = actionsWrapper.querySelector(".js-inline-cancel");
        const cancelHandler = () => {
            if (input.type === "checkbox") input.checked = row.dataset.originalVal === "true";
            else input.value = row.dataset.originalVal || "";
            cleanupInlineEdit(row, input, actionsWrapper);
        };
        const saveHandler = async () => {
            let newVal = input.value;
            if (input.type === "checkbox") newVal = input.checked ? 1 : 0;
            else if (input.type === "number") newVal = input.value !== "" ? Number(input.value) : null;
            if (!await putEngineQuickUpdate(moduleName, recordId, { [fieldKey]: newVal }, saveBtn)) return;
            notify("success", __t("Field updated successfully."));
            syncRowDisplayValue(row, fieldKey, newVal);
            cleanupInlineEdit(row, input, actionsWrapper);
            flashRowSuccess(row);
        };
        const keydownHandler = (e) => {
            if (e.key === "Enter" && input.tagName !== "TEXTAREA") { e.preventDefault(); saveHandler(); }
            else if (e.key === "Escape") { e.preventDefault(); cancelHandler(); }
        };
        input._inlineKeydownHandler = keydownHandler;
        saveBtn.addEventListener("click", saveHandler);
        cancelBtn.addEventListener("click", cancelHandler);
        input.addEventListener("keydown", keydownHandler);
    }

    /** Restores field controls back to read-only detail state. */
    function cleanupInlineEdit(row, input, actionsWrapper) {
        if (input._inlineKeydownHandler) {
            input.removeEventListener?.("keydown", input._inlineKeydownHandler);
            delete input._inlineKeydownHandler;
        }
        input.disabled = true;
        input.readOnly = true;
        const displayBox = row.querySelector(".js-detail-display-box");
        if (displayBox && input.classList.contains("js-detail-inline-input")) {
            input.classList.add("d-none");
            displayBox.classList.remove("d-none");
        }
        row.classList.remove("engine-detail-inline-active");
        actionsWrapper.remove();
    }

    /** Formats composite sub-input values into a single display string. */
    function formatCompositeValues(vals) {
        if ("address_street" in vals || "address_city" in vals || "address_postal_code" in vals) {
            const g = (k) => (vals[k] || "").trim();
            const numPart = g("address_building_number") && g("address_apartment_number")
                ? `${g("address_building_number")}/${g("address_apartment_number")}`
                : (g("address_building_number") || g("address_apartment_number"));
            return [
                [g("address_street"), numPart].filter(Boolean).join(" "),
                [g("address_postal_code"), g("address_city")].filter(Boolean).join(" "),
                g("address_country")
            ].filter(Boolean).join(", ");
        }
        return Object.values(vals).map((v) => v.trim()).filter(Boolean).join(" ");
    }

    /** Handles in-place 2-row inline editing for virtual composite fields. */
    function startCompositeInlineEdit(row, moduleName, recordId, fieldKey) {
        if (row.classList.contains("engine-detail-inline-active")) return;
        const editor = row.querySelector(".js-detail-composite-editor");
        const displayBox = row.querySelector(".js-detail-display-box");
        const inputs = editor ? Array.from(editor.querySelectorAll(".js-composite-sub-input")) : [];
        if (!editor || inputs.length === 0) { openComplexModalEdit(row, moduleName, recordId, fieldKey); return; }
        if (displayBox) displayBox.classList.add("d-none");
        editor.classList.remove("d-none");
        row.classList.add("engine-detail-inline-active");
        const origMap = {};
        inputs.forEach((inp) => { origMap[inp.name] = inp.value; inp.disabled = false; inp.readOnly = false; });
        inputs[0].focus();

        const actionsWrapper = createInlineActionsWrapper();
        row.appendChild(actionsWrapper);
        const saveBtn = actionsWrapper.querySelector(".js-inline-save");
        const cancelBtn = actionsWrapper.querySelector(".js-inline-cancel");
        const keydownHandler = (e) => {
            if (e.key === "Enter") { e.preventDefault(); saveHandler(); }
            else if (e.key === "Escape") { e.preventDefault(); cancelHandler(); }
        };
        const finishEdit = () => {
            inputs.forEach((inp) => {
                inp.removeEventListener("keydown", keydownHandler);
                inp.disabled = true;
                inp.readOnly = true;
            });
            editor.classList.add("d-none");
            if (displayBox) displayBox.classList.remove("d-none");
            row.classList.remove("engine-detail-inline-active");
            actionsWrapper.remove();
        };
        const cancelHandler = () => {
            inputs.forEach((inp) => { inp.value = origMap[inp.name] ?? ""; });
            finishEdit();
        };
        const saveHandler = async () => {
            const payload = {};
            inputs.forEach((inp) => { payload[inp.name] = inp.value; });
            const json = await putEngineQuickUpdate(moduleName, recordId, payload, saveBtn);
            if (!json) return;
            const formatted = json?.data?.[fieldKey] !== undefined
                ? String(json.data[fieldKey]) : formatCompositeValues(payload);
            notify("success", __t("Field updated successfully."));
            syncRowDisplayValue(row, fieldKey, formatted);
            const copyBtn = row.querySelector(".js-composite-copy-btn");
            if (copyBtn) copyBtn.dataset.copyValue = formatted;
            finishEdit();
            flashRowSuccess(row);
        };
        saveBtn.addEventListener("click", saveHandler);
        cancelBtn.addEventListener("click", cancelHandler);
        inputs.forEach((inp) => inp.addEventListener("keydown", keydownHandler));
    }

    function readFieldInputCurrentValue(input) {
        if (!input) return "";
        return input.type === "checkbox" ? input.checked : input.value;
    }

    function applySavedInputValue(input, savedVal) {
        if (!input) return;
        if (input.type === "checkbox") { input.checked = Boolean(savedVal); return; }
        input.value = savedVal !== null && savedVal !== undefined ? String(savedVal) : "";
    }

    function buildModalEditUrl(row, moduleName, recordId, fieldKey) {
        const defaultSlug = moduleName.startsWith("system_")
            ? `/system/${encodeURIComponent(moduleName.replace(/^system_/, "").replaceAll("_", "-"))}`
            : `/${encodeURIComponent(moduleName.replaceAll("_", "-"))}`;
        let routeBase = row.dataset.routeBase || defaultSlug;
        if (routeBase === "/system/system_administrators") routeBase = "/system/administrators";
        if (globalThis.AmmonlyUtils?.prefixPath) {
            routeBase = globalThis.AmmonlyUtils.prefixPath(routeBase);
        } else {
            const tierPrefix = resolveTierPrefix();
            if (tierPrefix && routeBase.startsWith("/")
                && !routeBase.startsWith(`${tierPrefix}/`) && routeBase !== tierPrefix) {
                routeBase = `${tierPrefix}${routeBase}`;
            }
        }
        const fieldQ = encodeURIComponent(fieldKey);
        return `${routeBase}/${encodeURIComponent(recordId)}/edit?modal=1&field=${fieldQ}`;
    }

    function applyGridModalEditSuccess(row, input, fieldKey, uitype, json, payload) {
        notify("success", __t("Field updated successfully."));
        let updatedVal = json?.data?.[fieldKey];
        if (updatedVal === undefined && uitype === "virtual_composite" && payload) {
            updatedVal = formatCompositeValues(payload);
        }
        if (updatedVal === undefined && payload && Object.hasOwn(payload, fieldKey)) {
            updatedVal = payload[fieldKey];
        }
        if (updatedVal !== undefined) {
            applySavedInputValue(input, updatedVal);
            let displayVal = updatedVal;
            const modalSel = document.querySelector(`#record-modal-form select[name="${fieldKey}"]`);
            const selectSrc = (input?.tagName === "SELECT" && input.options) ? input : modalSel;
            if (selectSrc?.options) {
                const matchOpt = Array.from(selectSrc.options).find((o) => String(o.value) === String(updatedVal));
                if (matchOpt?.textContent) displayVal = matchOpt.textContent.trim();
            }
            syncRowDisplayValue(row, fieldKey, displayVal);
        }
        flashRowSuccess(row);
    }

    function openComplexModalEdit(row, moduleName, recordId, fieldKey) {
        const uitype = row.dataset.uitype || "string_input";
        const label = row.dataset.label
            || row.querySelector(".engine-field-label-text")?.textContent?.replace(/:$/, "").trim() || fieldKey;
        const input = row.querySelector(`#field-${fieldKey}`)
            || row.querySelector(`input[name="${fieldKey}"], textarea[name="${fieldKey}"], select[name="${fieldKey}"]`);
        if (globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(
                buildModalEditUrl(row, moduleName, recordId, fieldKey), moduleName,
                (json, payload) => applyGridModalEditSuccess(row, input, fieldKey, uitype, json, payload), "edit"
            );
            return;
        }
        globalThis.AmmonlyQuickEditModal?.open?.({
            module: moduleName, recordId: Number.parseInt(recordId, 10), fieldKey, uitype,
            fieldLabel: label, currentValue: readFieldInputCurrentValue(input),
            relationModule: row.dataset.relationModule || "",
            onSuccess: (savedVal) => { applySavedInputValue(input, savedVal); flashRowSuccess(row); }
        });
    }

    function initDetailQuickEdit() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest(".engine-detail-quick-edit-btn");
            if (!btn) return;
            e.preventDefault();
            e.stopPropagation();
            const row = btn.closest(".engine-detail-editable");
            if (!row) return;
            const { module: moduleName, recordId, fieldKey, uitype = "" } = row.dataset;
            if (!moduleName || !recordId || !fieldKey) return;
            const pwdTrigger = row.querySelector(".js-trigger-record-password");
            if (pwdTrigger) { pwdTrigger.click(); return; }
            const isOmnibox = uitype === "virtual_relation_omnibox" || uitype === "7011"
                || Boolean(row.querySelector(".js-detail-omnibox-editor"));
            const isComposite = uitype === "virtual_composite" || uitype === "composite_field"
                || uitype === "1010" || Boolean(row.querySelector(".js-detail-composite-editor"));
            if (isOmnibox && globalThis.AmmonlyRelationOmnibox?.startDetailInlineEdit) {
                globalThis.AmmonlyRelationOmnibox.startDetailInlineEdit(row, moduleName, recordId, fieldKey);
            } else if (isComposite) startCompositeInlineEdit(row, moduleName, recordId, fieldKey);
            else if (SIMPLE_INLINE_UITYPES.has(uitype)) startInlineEdit(row, moduleName, recordId, fieldKey);
            else openComplexModalEdit(row, moduleName, recordId, fieldKey);
        });
    }

    initDetailQuickEdit();
    globalThis.AmmonlyDetailQuickEdit = {
        startInlineEdit, startCompositeInlineEdit, openComplexModalEdit, syncRowDisplayValue, isSafeClientUrl
    };
})();
