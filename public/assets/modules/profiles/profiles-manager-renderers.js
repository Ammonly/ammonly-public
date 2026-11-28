/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file profiles-manager-renderers.js
 * @description DOM rendering helpers and HTML builders for Profiles & Permissions visual manager.
 * @module Modules/Profiles/Renderers
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => globalThis.AmmonlyUtils?.escapeHtml?.(s) ?? String(s ?? "")
        .replaceAll("&", "&amp;").replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#39;");

    function notifyToast(type, message) {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(message, type);
            return;
        }
        if (typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification(type, message);
            return;
        }
        const toastEl = document.getElementById("liveToast");
        if (toastEl && globalThis.bootstrap?.Toast) {
            const body = toastEl.querySelector(".toast-body");
            if (body) {
                body.textContent = message;
            }
            new globalThis.bootstrap.Toast(toastEl).show();
        }
    }

    function updateTierCounts(cachedMatrix) {
        const counts = { 1: 0, 2: 0, 3: 0, all: cachedMatrix.length };
        cachedMatrix.forEach((m) => {
            const tid = Number.parseInt(m.tier_id, 10);
            if (counts[tid] !== undefined) {
                counts[tid] += 1;
            }
        });
        const p1 = document.getElementById("profiles-tier-pill-1");
        const p2 = document.getElementById("profiles-tier-pill-2");
        const p3 = document.getElementById("profiles-tier-pill-3");
        const pAll = document.getElementById("profiles-tier-pill-all");
        if (p1) { p1.textContent = String(counts[1]); }
        if (p2) { p2.textContent = String(counts[2]); }
        if (p3) { p3.textContent = String(counts[3]); }
        if (pAll) { pAll.textContent = String(counts.all); }
    }

    function renderSwitch(action, moduleName, isChecked, isEnabled = true, mfaOp = "", mfaActive = false) {
        if (!isEnabled) {
            return '<span class="text-secondary small">—</span>';
        }
        const checkedAttr = isChecked ? "checked" : "";
        const mfaCls = mfaActive ? "btn-warning" : "btn-ghost-secondary";
        const mfaIcon = mfaActive ? "bi-shield-lock-fill" : "bi-shield-lock";
        const mfaActiveVal = mfaActive ? "1" : "0";
        const mfaBtn = mfaOp ? `<button type="button"
                class="btn btn-sm p-0 px-1 ms-1 profiles-mfa-toggle ${mfaCls}"
                data-mfa-op="${escapeHtml(mfaOp)}" data-module="${escapeHtml(moduleName)}"
                data-mfa-active="${mfaActiveVal}"
                title="${__t("Require MFA confirmation")}" aria-label="${__t("Require MFA confirmation")}">
                <i class="bi ${mfaIcon} small" aria-hidden="true"></i>
            </button>` : "";
        return `<div class="d-inline-flex align-items-center justify-content-center gap-1">
            <div class="form-check form-switch d-inline-block m-0">
                <input type="checkbox" class="form-check-input profiles-perm-switch"
                       data-action="${escapeHtml(action)}" data-module="${escapeHtml(moduleName)}" ${checkedAttr}>
            </div>${mfaBtn}
        </div>`;
    }

    function resolveModuleTypeBadge(type) {
        if (type === "crud") {
            return '<span class="badge bg-primary-subtle text-primary border border-primary-subtle">CRUD</span>';
        }
        if (type === "dynamic") {
            return '<span class="badge bg-purple-subtle text-purple border border-purple-subtle">Dynamic</span>';
        }
        return '<span class="badge bg-secondary-subtle text-secondary">Log</span>';
    }

    function buildModuleRow(m) {
        const tr = document.createElement("tr");
        tr.className = "profiles-module-row";
        tr.dataset.moduleName = m.name;
        tr.id = `row-module-${m.name}`;

        const typeBadgeHtml = resolveModuleTypeBadge(m.type);
        const safeModName = escapeHtml(m.name);
        const fldCount = Number(m.fields_count || 0);

        const fieldsBtn = m.is_crud && fldCount > 0
            ? `<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 btn-toggle-fields"
                       data-target="fields-subrow-${safeModName}"
                       title="${__t("Module fields (")}${fldCount})"
                       aria-label="${__t("Module fields (")}${fldCount})">
                   <i class="bi bi-chevron-down me-1" aria-hidden="true"></i>
                   <span>${__t("Fields (")}${fldCount})</span>
               </button>`
            : "";

        const actionsCount = Number(Array.isArray(m.actions) ? m.actions.length : (m.actions_count || 0));
        const actionsBtn = m.is_crud && actionsCount > 0
            ? `<button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 btn-toggle-actions"
                       data-target="actions-subrow-${safeModName}"
                       title="${__t("Module actions (")}${actionsCount})"
                       aria-label="${__t("Module actions (")}${actionsCount})">
                   <i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>
                   <span>${__t("Actions (")}${actionsCount})</span>
               </button>`
            : "";

        const expandCellHtml = (fieldsBtn || actionsBtn)
            ? `<div class="d-inline-flex align-items-center gap-1 flex-wrap justify-content-center">`
                + `${fieldsBtn}${actionsBtn}</div>`
            : '<span class="text-secondary small">—</span>';
        const viewSwitchHtml = renderSwitch("can_view", m.name, m.can_view, true);
        const createSwitchHtml = renderSwitch(
            "can_create", m.name, m.can_create, m.is_crud, "mfa_create", Boolean(m.mfa_create)
        );
        const editSwitchHtml = renderSwitch(
            "can_edit", m.name, m.can_edit, m.is_crud, "mfa_edit", Boolean(m.mfa_edit)
        );
        const deleteSwitchHtml = renderSwitch(
            "can_delete", m.name, m.can_delete, m.is_crud, "mfa_delete", Boolean(m.mfa_delete)
        );

        tr.innerHTML = `
            <td class="text-start ps-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="avatar avatar-xs bg-primary-subtle text-primary rounded">
                        <i class="${escapeHtml(m.icon_class || 'bi bi-box')}" aria-hidden="true"></i>
                    </span>
                    <div>
                        <div class="fw-semibold text-body">${escapeHtml(m.label)}</div>
                        <div class="text-secondary small font-monospace">${safeModName}</div>
                    </div>
                </div>
            </td>
            <td class="text-center">${typeBadgeHtml}</td>
            <td class="text-center">${viewSwitchHtml}</td>
            <td class="text-center">${createSwitchHtml}</td>
            <td class="text-center">${editSwitchHtml}</td>
            <td class="text-center">${deleteSwitchHtml}</td>
            <td class="text-center pe-3">${expandCellHtml}</td>
        `;
        return tr;
    }

    function renderFieldRadioGroup(m, f) {
        const p = f.permission;
        const eChk = p === "edit" ? "checked" : "";
        const vChk = p === "view" ? "checked" : "";
        const nChk = p === "none" ? "checked" : "";
        const safeMod = escapeHtml(m.name);
        const safeField = escapeHtml(f.field_key);
        const idPrefix = `fp_${safeMod}_${safeField}`;
        const name = `field_perm_${safeMod}_${safeField}`;

        return `<div class="btn-group btn-group-sm profiles-field-radio-group shadow-none" role="group">
            <input type="radio" class="btn-check field-perm-radio" name="${name}" id="${idPrefix}_edit"
                   value="edit" data-module="${safeMod}" data-field="${safeField}" ${eChk}>
            <label class="btn btn-outline-success btn-sm py-0 px-2" for="${idPrefix}_edit">${__t("Full")}</label>
            <input type="radio" class="btn-check field-perm-radio" name="${name}" id="${idPrefix}_view"
                   value="view" data-module="${safeMod}" data-field="${safeField}" ${vChk}>
            <label class="btn btn-outline-info btn-sm py-0 px-2" for="${idPrefix}_view">${__t("Read")}</label>
            <input type="radio" class="btn-check field-perm-radio" name="${name}" id="${idPrefix}_none"
                   value="none" data-module="${safeMod}" data-field="${safeField}" ${nChk}>
            <label class="btn btn-outline-secondary btn-sm py-0 px-2" for="${idPrefix}_none">${__t("None")}</label>
        </div>`;
    }

    function buildFieldsSubRow(m) {
        const tr = document.createElement("tr");
        tr.className = "profiles-field-subrow d-none";
        tr.id = `fields-subrow-${m.name}`;

        const fieldRowsHtml = (m.fields || []).map((f) => {
            const radioHtml = renderFieldRadioGroup(m, f);
            return `
            <tr>
                <td class="ps-3 py-1"><span class="fw-medium">${escapeHtml(f.label)}</span></td>
                <td class="py-1 font-monospace text-secondary small"><code>${escapeHtml(f.field_key)}</code></td>
                <td class="text-end pe-3 py-1">${radioHtml}</td>
            </tr>
        `;
        }).join("");

        tr.innerHTML = `
            <td colspan="7" class="p-3">
                <div class="card shadow-none border border-secondary-subtle profiles-field-card m-0">
                    <div class="card-header bg-body-tertiary py-2 px-3 d-flex justify-content-between">
                        <span class="small fw-semibold text-secondary">
                            <i class="bi bi-list-columns me-1" aria-hidden="true"></i>
                            ${__t("Module fields:")} <strong>${escapeHtml(m.label)}</strong>
                        </span>
                        <div class="btn-group btn-group-sm">
                            <button type="button"
                                    class="btn btn-link btn-sm p-0 text-decoration-none btn-bulk-fields me-2"
                                    data-module="${escapeHtml(m.name)}" data-perm="edit">${__t("All: Full")}</button>
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none btn-bulk-fields"
                                    data-module="${escapeHtml(m.name)}" data-perm="view">${__t("All: Read")}</button>
                        </div>
                    </div>
                    <div class="table-responsive m-0">
                        <table class="table table-sm table-hover m-0 align-middle">
                            <tbody>${fieldRowsHtml}</tbody>
                        </table>
                    </div>
                </div>
            </td>
        `;
        return tr;
    }

    function buildActionsSubRow(m) {
        const tr = document.createElement("tr");
        tr.className = "profiles-action-subrow d-none";
        tr.id = `actions-subrow-${m.name}`;

        const actions = Array.isArray(m.actions) ? m.actions : [];
        const actionRowsHtml = actions.map((act) => {
            const safeActName = escapeHtml(act.action_name || act.name);
            const safeActLabel = escapeHtml(act.label);
            const isChecked = (act.is_permitted ?? act.is_granted) ? "checked" : "";
            const reqMfa = Boolean(act.require_mfa);
            const actMfaCls = reqMfa ? "btn-warning" : "btn-ghost-secondary";
            const actMfaIcon = reqMfa ? "bi-shield-lock-fill" : "bi-shield-lock";
            return `
                <tr>
                    <td class="ps-3 py-1">
                        <i class="${escapeHtml(act.icon_class || 'bi bi-lightning')} text-primary me-1"
                           aria-hidden="true"></i>
                        <span class="fw-medium">${safeActLabel}</span>
                    </td>
                    <td class="py-1 font-monospace text-secondary small"><code>${safeActName}</code></td>
                    <td class="text-end pe-3 py-1">
                        <div class="d-inline-flex align-items-center gap-1">
                            <div class="form-check form-switch d-inline-block m-0">
                                <input type="checkbox" class="form-check-input action-perm-switch"
                                       data-module="${escapeHtml(m.name)}" data-action-name="${safeActName}"
                                       aria-label="${safeActLabel}" ${isChecked}>
                            </div>
                            <button type="button"
                                    class="btn btn-sm p-0 px-1 action-mfa-toggle ${actMfaCls}"
                                    data-module="${escapeHtml(m.name)}" data-action-name="${safeActName}"
                                    data-mfa-active="${reqMfa ? '1' : '0'}"
                                    title="${__t("Require MFA confirmation")}"
                                    aria-label="${__t("Require MFA confirmation")}">
                                <i class="bi ${actMfaIcon} small" aria-hidden="true"></i>
                            </button>
                        </div>
                    </td>
                </tr>
            `;
        }).join("");

        tr.innerHTML = `
            <td colspan="7" class="p-3">
                <div class="card shadow-none border border-primary-subtle profiles-action-card m-0">
                    <div class="card-header bg-body-tertiary py-2 px-3 d-flex justify-content-between">
                        <span class="small fw-semibold text-secondary">
                            <i class="bi bi-lightning-charge text-primary me-1" aria-hidden="true"></i>
                            ${__t("Module actions:")} <strong>${escapeHtml(m.label)}</strong>
                        </span>
                    </div>
                    <div class="table-responsive m-0">
                        <table class="table table-sm table-hover m-0 align-middle">
                            <tbody>${actionRowsHtml}</tbody>
                        </table>
                    </div>
                </div>
            </td>
        `;
        return tr;
    }

    globalThis.AmmonlyProfilesRenderers = {
        notifyToast,
        updateTierCounts,
        renderSwitch,
        buildModuleRow,
        renderFieldRadioGroup,
        buildFieldsSubRow,
        buildActionsSubRow,
    };
})();
