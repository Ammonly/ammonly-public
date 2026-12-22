/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file picklist-stage-metadata.js
 * @description Stage process metadata extension for Picklist Value Modal (`stage_category`,
 *              `default_probability`, `sla_max_hours`, `requires_reason_picklist_id`, `stage_hint`),
 *              including stage-metadata-only saves on protected system stage picklists.
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const ALLOWED_CATEGORIES = new Set(["open", "won", "lost", "cancelled", "on_hold"]);
    let activeEditingId = null;
    let initialLockState = { locks_record_edit: 0, is_lock_irreversible: 0 };
    let lockListenersBound = false;

    function byId(id) {
        return document.getElementById(id);
    }

    function prefixPath(path) {
        if (typeof globalThis.AmmonlyUtils?.prefixPath === "function") {
            return globalThis.AmmonlyUtils.prefixPath(path);
        }
        const base = document.getElementById("picklist-values-card")?.dataset?.basePath
            || document.body?.dataset?.basePath
            || "";
        if (!base || base === "/" || path.startsWith(base + "/")) {
            return path;
        }
        let cleanBase = String(base);
        while (cleanBase.endsWith("/")) cleanBase = cleanBase.slice(0, -1);
        return cleanBase + path;
    }

    function parseNullableInt(raw, min, max = null) {
        if (raw === null || raw === undefined || String(raw).trim() === "") {
            return null;
        }
        const parsed = Number.parseInt(String(raw).trim(), 10);
        if (Number.isNaN(parsed) || parsed < min) {
            return null;
        }
        return max !== null ? Math.min(max, parsed) : parsed;
    }

    function setInputText(id, val) {
        const el = byId(id);
        if (el) {
            el.value = val !== null && val !== undefined ? String(val) : "";
        }
    }

    function populateStageInputs(item) {
        const cat = String(item?.stage_category || "open").toLowerCase();
        setInputText("val-modal-stage-category", ALLOWED_CATEGORIES.has(cat) ? cat : "open");
        setInputText("val-modal-default-probability", item?.default_probability);
        setInputText("val-modal-sla-max-hours", item?.sla_max_hours);
        setInputText("val-modal-requires-reason-picklist-id", item?.requires_reason_picklist_id);
        setInputText("val-modal-stage-hint", item?.stage_hint || "");
    }

    function toggleSystemCoreFieldLock(locked) {
        for (const id of ["val-modal-label", "val-modal-value", "val-modal-short-code"]) {
            const el = byId(id);
            if (el) {
                el.readOnly = locked;
            }
        }
        const disableIds = [
            "val-modal-default", "val-modal-active", "val-modal-editable",
            "btn-pick-val-icon", "btn-clear-val-icon"
        ];
        for (const id of disableIds) {
            const el = byId(id);
            if (el) {
                el.disabled = locked;
            }
        }
    }

    function readStagePayload() {
        const rawCat = String(byId("val-modal-stage-category")?.value || "open").trim().toLowerCase();
        const rawHint = String(byId("val-modal-stage-hint")?.value || "").trim();
        const irrev = byId("val-modal-lock-irreversible")?.checked ? 1 : 0;
        const locks = (irrev === 1 || byId("val-modal-locks-record-edit")?.checked) ? 1 : 0;
        const rawReqAct = String(byId("val-modal-required-transition-action")?.value || "").trim();
        const rawUnlockAct = String(byId("val-modal-unlock-action")?.value || "").trim();
        const rawExempt = String(byId("val-modal-lock-exempt-fields")?.value || "").trim();
        const exemptFields = rawExempt !== ""
            ? rawExempt.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean)
            : [];
        return {
            stage_category: ALLOWED_CATEGORIES.has(rawCat) ? rawCat : "open",
            default_probability: parseNullableInt(byId("val-modal-default-probability")?.value, 0, 100),
            sla_max_hours: parseNullableInt(byId("val-modal-sla-max-hours")?.value, 1),
            requires_reason_picklist_id: parseNullableInt(byId("val-modal-requires-reason-picklist-id")?.value, 1),
            stage_hint: rawHint !== "" ? rawHint.slice(0, 500) : null,
            locks_record_edit: locks,
            is_lock_irreversible: irrev,
            required_transition_action: rawReqAct !== "" ? rawReqAct : null,
            unlock_action: rawUnlockAct !== "" ? rawUnlockAct : null,
            lock_exempt_fields: exemptFields,
            confirm_lock_policy_change: byId("val-modal-confirm-lock-change")?.checked ? 1 : 0
        };
    }

    function buildFullPayload(label, isSystemEdit) {
        const stage = readStagePayload();
        if (isSystemEdit) {
            return { label, ...stage };
        }
        return {
            label,
            value: byId("val-modal-value")?.value?.trim() || "",
            short_code: byId("val-modal-short-code")?.value?.trim() || null,
            color: byId("val-modal-color")?.value?.trim() || null,
            icon_class: byId("val-modal-icon")?.value?.trim() || null,
            is_default: byId("val-modal-default")?.checked ? 1 : 0,
            is_active: byId("val-modal-active")?.checked ? 1 : 0,
            is_editable: byId("val-modal-editable")?.checked ? 1 : 0,
            ...stage
        };
    }

    function hideModal() {
        const modalEl = byId("modal-picklist-val-form");
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
        }
    }

    function showModalError(message) {
        const alertBox = byId("val-modal-alert");
        if (alertBox) {
            alertBox.textContent = message;
            alertBox.classList.remove("d-none");
        }
    }

    function readLockPair() {
        const irrev = byId("val-modal-lock-irreversible")?.checked ? 1 : 0;
        const locks = (irrev === 1 || byId("val-modal-locks-record-edit")?.checked) ? 1 : 0;
        return { locks, irrev };
    }

    function ensureLockListeners() {
        if (lockListenersBound) return;
        const locksEl = byId("val-modal-locks-record-edit");
        const irrevEl = byId("val-modal-lock-irreversible");
        if (!locksEl && !irrevEl) return;
        locksEl?.addEventListener("change", () => {
            if (!locksEl.checked && irrevEl) irrevEl.checked = false;
            const chk = byId("val-modal-confirm-lock-change");
            if (chk) chk.checked = false;
            syncLockConfirmationUi();
        });
        irrevEl?.addEventListener("change", () => {
            if (irrevEl.checked && locksEl) locksEl.checked = true;
            const chk = byId("val-modal-confirm-lock-change");
            if (chk) chk.checked = false;
            syncLockConfirmationUi();
        });
        lockListenersBound = true;
    }

    function initLockConfirmationState(editingId, item) {
        activeEditingId = editingId;
        ensureLockListeners();
        const irrev = Number(item?.is_lock_irreversible) === 1 || item?.is_lock_irreversible === true ? 1 : 0;
        const locks = (irrev === 1 || Number(item?.locks_record_edit) === 1 || item?.locks_record_edit === true)
            ? 1
            : 0;
        initialLockState = { locks_record_edit: locks, is_lock_irreversible: irrev };
        const chk = byId("val-modal-confirm-lock-change");
        if (chk) chk.checked = false;
        syncLockConfirmationUi();
    }

    function isLockPolicyConfirmationRequired() {
        const { locks, irrev } = readLockPair();
        if (activeEditingId === null) {
            return locks === 1 || irrev === 1;
        }
        return locks !== initialLockState.locks_record_edit || irrev !== initialLockState.is_lock_irreversible;
    }

    function syncLockConfirmationUi() {
        const box = byId("val-modal-lock-confirm-box");
        const desc = byId("val-modal-lock-confirm-desc");
        if (!box) return;
        const required = isLockPolicyConfirmationRequired();
        box.classList.toggle("d-none", !required);
        if (!required || !desc) return;
        const { locks, irrev } = readLockPair();
        if (irrev === 1) {
            desc.textContent = __t("picklist_lock_irrev_desc");
        } else if (locks === 1) {
            desc.textContent = __t("picklist_lock_edit_desc");
        } else {
            desc.textContent = __t("picklist_lock_remove_desc");
        }
    }

    function validateLockConfirmationBeforeSave() {
        if (!isLockPolicyConfirmationRequired()) {
            return true;
        }
        const chk = byId("val-modal-confirm-lock-change");
        if (chk?.checked) {
            return true;
        }
        syncLockConfirmationUi();
        chk?.focus?.();
        showModalError(__t("picklist_lock_confirm_required"));
        return false;
    }

    async function saveWithStageMetadata(picklistId, csrfToken, onSuccess) {
        const label = byId("val-modal-label")?.value?.trim() || "";
        if (!label) {
            showModalError(__t("The Label field is required."));
            return;
        }
        if (!validateLockConfirmationBeforeSave()) {
            return;
        }
        const btnSave = byId("btn-save-picklist-val");
        const isSystem = byId("picklist-values-card")?.dataset?.isSystem === "1";
        const payload = buildFullPayload(label, isSystem && activeEditingId !== null);
        const rawUrl = activeEditingId === null
            ? `/htmx/engine/system_picklists/${picklistId}/values`
            : `/htmx/engine/system_picklists/${picklistId}/values/${activeEditingId}`;
        if (btnSave) { btnSave.disabled = true; }
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(prefixPath(rawUrl), {
                method: activeEditingId === null ? "POST" : "PUT",
                headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken || "" },
                body: JSON.stringify(payload)
            });
            const result = await resp.json();
            if (!result.success) {
                showModalError(result.error || __t("An error occurred while saving."));
                return;
            }
            hideModal();
            await onSuccess?.();
        } catch {
            showModalError(__t("Server communication error."));
        } finally {
            if (btnSave) { btnSave.disabled = false; }
        }
    }

    function install() {
        const modalApi = globalThis.AmmonlyPicklistModal;
        if (!modalApi || modalApi.__stageMetadataInstalled) {
            return;
        }
        const origOpen = modalApi.openValueModal.bind(modalApi);
        modalApi.openValueModal = function (id, valuesCache) {
            activeEditingId = id;
            origOpen(id, valuesCache);
            const item = id === null ? null : (valuesCache || []).find((v) => v.id === id) || null;
            populateStageInputs(item);
            initLockConfirmationState(id, item || {});
            const isSystem = byId("picklist-values-card")?.dataset?.isSystem === "1";
            toggleSystemCoreFieldLock(Boolean(isSystem && id !== null));
        };
        modalApi.handleSaveValue = saveWithStageMetadata;
        modalApi.__stageMetadataInstalled = true;
    }

    globalThis.AmmonlyPicklistStageMetadata = {
        install,
        populateStageInputs,
        readStagePayload,
        saveWithStageMetadata,
        initLockConfirmationState,
        isLockPolicyConfirmationRequired,
        syncLockConfirmationUi,
        validateLockConfirmationBeforeSave
    };

    install();
    document.addEventListener("DOMContentLoaded", install);
    document.addEventListener("htmx:afterSwap", install);
})();
