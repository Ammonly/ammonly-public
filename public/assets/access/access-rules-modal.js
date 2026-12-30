/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file access-rules-modal.js
 * @description Controller for the Access Rules dialog, rule creation form, and rule deletion.
 * @module Access/RulesModal
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));

    function getCurrentScope() {
        const table = document.getElementById("accessMatrixTable");
        return table?.dataset.scope || getCurrentTierCode() || "panel";
    }

    function getCurrentAccessId() {
        const select = document.getElementById("access-manager-select");
        if (select instanceof HTMLSelectElement && select.value) {
            return Number.parseInt(select.value, 10) || 1;
        }
        return globalThis.AmmonlyAccessManager?.getCurrentAccessId?.() || 1;
    }

    function getCurrentTierCode() {
        return globalThis.AmmonlyAccessManager?.getCurrentTierCode?.() || "panel";
    }

    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));

    function renderModalLoading(container, labelText) {
        container.replaceChildren();
        const wrapper = document.createElement("div");
        wrapper.className = "p-5 text-center text-secondary";
        const spinner = document.createElement("div");
        spinner.className = "spinner-border spinner-border-sm text-primary mb-2";
        spinner.setAttribute("role", "status");
        const text = document.createElement("div");
        text.textContent = labelText || __t("Loading...");
        wrapper.append(spinner, text);
        container.appendChild(wrapper);
    }

    function resolveTargetType(scopeType) {
        if (scopeType === "structure") {
            return "structure";
        }
        if (scopeType === "all") {
            return "all";
        }
        return "user";
    }

    function buildAccessRulePayload(form, moduleName) {
        const formData = new FormData(form);
        const scopeType = formData.get("scope_type") || "my_structure";
        let targetStructureId = null;
        let targetUserId = null;
        if (scopeType === "structure") {
            targetStructureId = Number.parseInt(formData.get("target_structure_id") || "0", 10);
        } else if (scopeType === "user") {
            targetUserId = Number.parseInt(formData.get("target_user_id") || "0", 10);
        }

        const isSubjectUser = formData.get("subject_type") === "user";
        const rawSubjectId = isSubjectUser ? formData.get("subject_user_id") : formData.get("subject_structure_id");
        const subjectId = Number.parseInt(rawSubjectId || "0", 10);
        const accessId = Number.parseInt(formData.get("access_id") || String(getCurrentAccessId()), 10) || 1;

        return {
            accessId,
            payload: {
                module_name: moduleName,
                scope: formData.get("scope") || getCurrentScope(),
                tier: getCurrentTierCode(),
                access_id: accessId,
                rule_type: formData.get("rule_type") || "record_sharing",
                scope_type: scopeType,
                target_structure_id: targetStructureId,
                target_user_id: targetUserId,
                subject_type: formData.get("subject_type") || "all",
                subject_id: subjectId,
                target_type: resolveTargetType(scopeType),
                target_id: targetStructureId || targetUserId || 0,
                can_read: formData.get("can_read") === "1",
                can_edit: formData.get("can_edit") === "1",
                can_delete: formData.get("can_delete") === "1",
                can_create: formData.get("can_create") === "1",
                is_deny: formData.get("is_deny") === "1",
                description: formData.get("description") || "",
            },
        };
    }

    function renderModalError(container, errorText) {
        container.replaceChildren();
        const alertEl = document.createElement("div");
        alertEl.className = "alert alert-danger m-4";
        alertEl.textContent = errorText;
        container.appendChild(alertEl);
    }

    function bindModalEvents(moduleName, moduleLabel = "") {
        const form = document.getElementById("formCreateRule");
        const ruleTypeSelect = document.getElementById("ruleTypeSelect");
        const subjectTypeSelect = document.getElementById("subjectTypeSelect");
        const targetTypeSelect = document.getElementById("targetTypeSelect");
        const targetContainer = document.getElementById("targetTypeContainer");
        const canCreateOption = document.getElementById("canCreateOption");
        const btnRecompileMod = document.getElementById("btnRecompileModuleRules");
        const scopeTypeSelect = document.getElementById("scopeTypeSelect");

        scopeTypeSelect?.addEventListener("change", (e) => {
            const val = e.target.value;
            document.getElementById("targetStructureContainer")?.classList.toggle("d-none", val !== "structure");
            document.getElementById("targetUserContainer")?.classList.toggle("d-none", val !== "user");
        });

        subjectTypeSelect?.addEventListener("change", (e) => {
            const isUser = e.target.value === "user";
            document.getElementById("subjectUserContainer")?.classList.toggle("d-none", !isUser);
            document.getElementById("subjectStructureContainer")?.classList.toggle("d-none", isUser);
        });

        targetTypeSelect?.addEventListener("change", (e) => {
            const val = e.target.value;
            document.getElementById("targetUserContainer")?.classList.toggle("d-none", val !== "user");
            document.getElementById("targetStructureContainer")?.classList.toggle("d-none", val !== "structure");
        });

        ruleTypeSelect?.addEventListener("change", (e) => {
            const isSharing = e.target.value === "record_sharing";
            targetContainer?.classList.toggle("d-none", !isSharing);
            canCreateOption?.classList.toggle("d-none", isSharing);
        });

        document.querySelectorAll(".btn-delete-rule").forEach((btn) => {
            btn.addEventListener("click", async (e) => {
                const ruleId = Number.parseInt(e.currentTarget.dataset.id || "0", 10);
                if (ruleId <= 0 || !(await askConfirm(__t("Are you sure you want to delete this rule?")))) {
                    return;
                }

                try {
                    const accessId = getCurrentAccessId();
                    const tierCode = getCurrentTierCode();
                    const deleteUrl = `/api/v1/access-definitions/${accessId}/rules/${ruleId}`;
                    const res = await globalThis.AmmonlyApiClient.raw(deleteUrl, {
                        method: "DELETE",
                        headers: {
                            "Accept": "application/json",
                            "X-CSRF-Token": getCsrfToken(),
                            ...(tierCode ? { "X-Admin-Tier": tierCode } : {}),
                        },
                    });
                    const data = await res.json();
                    if (data.success) {
                        globalThis.AmmonlyAccessManager?.refreshMatrix?.();
                        openRulesModal(moduleName, moduleLabel, accessId);
                    } else {
                        showToast(
                            globalThis.AmmonlyApiClient.extractError(data, __t("Failed to delete rule.")),
                            "danger"
                        );
                    }
                } catch (err) {
                    console.error("Delete rule error:", err);
                    showToast(__t("Server connection error."), "danger");
                }
            });
        });

        btnRecompileMod?.addEventListener("click", async () => {
            btnRecompileMod.disabled = true;
            const icon = btnRecompileMod.querySelector("i");
            icon?.classList.add("saving-pulse");
            try {
                const currentScope = getCurrentScope();
                const recompileUrl = `/api/v1/access/recompile?module=${encodeURIComponent(moduleName)}`
                    + `&scope=${encodeURIComponent(currentScope)}`;
                const res = await globalThis.AmmonlyApiClient.raw(recompileUrl, {
                    method: "POST",
                    headers: {
                        "Accept": "application/json",
                        "X-CSRF-Token": getCsrfToken(),
                    },
                });
                const data = await res.json();
                icon?.classList.remove("saving-pulse");
                btnRecompileMod.disabled = false;
                if (data.success) {
                    showToast(
                        data.message || `${__t("Permissions recalculated for module:")} ${moduleName}`,
                        "success"
                    );
                } else {
                    const fb = __t("Error recalculating module permissions.");
                    showToast(globalThis.AmmonlyApiClient.extractError(data, fb), "danger");
                }
            } catch (err) {
                console.error("Module recompile error:", err);
                icon?.classList.remove("saving-pulse");
                btnRecompileMod.disabled = false;
                showToast(__t("Server connection error."), "danger");
            }
        });

        form?.addEventListener("submit", async (e) => {
            e.preventDefault();
            const { accessId, payload } = buildAccessRulePayload(form, moduleName);

            try {
                const tierCode = getCurrentTierCode();
                const res = await globalThis.AmmonlyApiClient.raw(`/api/v1/access-definitions/${accessId}/rules`, {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        "Accept": "application/json",
                        "X-CSRF-Token": getCsrfToken(),
                        ...(tierCode ? { "X-Admin-Tier": tierCode } : {}),
                    },
                    body: JSON.stringify(payload),
                });
                const data = await res.json();
                if (data.success) {
                    globalThis.AmmonlyAccessManager?.refreshMatrix?.();
                    openRulesModal(moduleName, moduleLabel, accessId);
                } else {
                    showToast(globalThis.AmmonlyApiClient.extractError(data, __t("Failed to save rule.")), "danger");
                }
            } catch (err) {
                console.error("Access rule submit error:", err);
                showToast(__t("Network error."), "danger");
            }
        });

        globalThis.AmmonlyAccessRulesPagination?.init();
    }

    async function openRulesModal(moduleName, moduleLabel = "", explicitAccessId = null) {
        const modalEl = document.getElementById("accessRulesModal");
        const contentEl = document.getElementById("rulesModalContent");
        const subTitleEl = document.getElementById("rulesModalSubtitle");
        const accessId = explicitAccessId || getCurrentAccessId();

        if (!modalEl || !contentEl) {
            return;
        }

        if (subTitleEl) {
            const accessName = globalThis.AmmonlyAccessManager?.getCurrentAccessName?.()
                || `${__t("ID:")} ${accessId}`;
            const modText = moduleLabel ? `${moduleLabel} (${moduleName})` : moduleName;
            subTitleEl.textContent = `${modText} — ${accessName}`;
        }

        renderModalLoading(contentEl, document.querySelector(".modal-title")?.textContent.trim());

        const bsModal = globalThis.bootstrap?.Modal.getOrCreateInstance(modalEl);
        bsModal?.show();

        try {
            const currentScope = getCurrentScope();
            const tierCode = getCurrentTierCode();
            const drawerUrl = `/system/access/rules-drawer?module=${encodeURIComponent(moduleName)}`
                + `&scope=${encodeURIComponent(currentScope)}`
                + `&access_id=${encodeURIComponent(String(accessId))}`;
            const res = await globalThis.AmmonlyApiClient.raw(drawerUrl, {
                headers: {
                    "Accept": "text/html",
                    ...(tierCode ? { "X-Admin-Tier": tierCode } : {}),
                },
            });
            if (!res.ok) {
                renderModalError(contentEl, __t("Error loading module rules."));
                return;
            }
            globalThis.AmmonlyDom.swapServerFragment(contentEl, await res.text(), { dispatchAfterSwap: false });
            bindModalEvents(moduleName, moduleLabel);
        } catch (err) {
            console.error("Error loading rules modal:", err);
            renderModalError(contentEl, __t("Error loading module rules."));
        }
    }

    function initDrawerTriggers() {
        document.querySelectorAll(".btn-open-rules").forEach((btn) => {
            btn.addEventListener("click", (e) => {
                const mod = e.currentTarget.dataset.module;
                const label = e.currentTarget.dataset.label;
                if (mod) {
                    openRulesModal(mod, label || "");
                }
            });
        });
    }

    globalThis.AmmonlyAccessRules = {
        openRulesModal,
        initDrawerTriggers
    };
})();
