/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file access-manager-renderers.js
 * @description Safe HTML & DOM row renderers for the module access matrix table.
 * @module Modules/Access/ManagerRenderers
 */

(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));

    function sanitizeIconClass(iconClass) {
        const raw = String(iconClass || "").trim();
        return /^[a-zA-Z0-9_\-\s]+$/.test(raw) && raw !== "" ? raw : "bi bi-box";
    }

    function resolveTypeBadge(type) {
        if (type === "crud") {
            return `<span class="badge bg-primary-subtle text-primary border border-primary-subtle">${
                escapeHtml(__t("CRUD"))
            }</span>`;
        }
        if (type === "dynamic") {
            return `<span class="badge bg-purple-subtle text-purple border border-purple-subtle">${
                escapeHtml(__t("Dynamic"))
            }</span>`;
        }
        return `<span class="badge bg-secondary-subtle text-secondary">${escapeHtml(__t("Log"))}</span>`;
    }

    function renderRadioCell(modName, level, currentLevel, enabled = true) {
        if (!enabled) {
            return '<span class="text-secondary small">&mdash;</span>';
        }
        const safeMod = escapeHtml(modName);
        const safeLevel = escapeHtml(level);
        const checked = currentLevel === level ? "checked" : "";
        return `<label class="form-check form-check-inline m-0 cursor-pointer">
            <input type="radio" class="form-check-input access-manager-level-radio"
                   name="access_level_${safeMod}" value="${safeLevel}"
                   data-module="${safeMod}" aria-label="${safeMod} ${safeLevel}" ${checked}>
        </label>`;
    }

    function renderRulesCellContent(m) {
        if (m.access_level !== "private") {
            return `<span class="badge bg-secondary-subtle text-secondary">${escapeHtml(__t("Public"))}</span>`;
        }
        const count = Number.parseInt(m.rules_count || 0, 10);
        const safeName = escapeHtml(m.name);
        const safeLabel = escapeHtml(m.label);
        const safeType = escapeHtml(m.type);
        const rulesText = escapeHtml(`${__t("Rules")} (${count})`);
        return `<button type="button" class="btn btn-sm btn-outline-primary px-2 btn-open-rules"
                        data-module="${safeName}" data-label="${safeLabel}" data-type="${safeType}"
                        title="${rulesText}" aria-label="${rulesText}">
                    <i class="bi bi-sliders me-1" aria-hidden="true"></i>
                    <span>${rulesText}</span>
                </button>`;
    }

    function buildModuleRow(m) {
        const tr = document.createElement("tr");
        tr.className = "access-module-row";
        tr.id = `row-access-module-${String(m.name || "")}`;
        const isCrud = Boolean(m.is_crud ?? (m.type === "crud"));
        const safeIcon = escapeHtml(sanitizeIconClass(m.icon_class));
        const safeLabel = escapeHtml(m.label);
        const safeName = escapeHtml(m.name);

        const typeBadgeHtml = resolveTypeBadge(m.type);
        const pubReadHtml = renderRadioCell(m.name, "public_read", m.access_level, true);
        const pubEditHtml = renderRadioCell(m.name, "public_edit", m.access_level, isCrud);
        const pubDelHtml = renderRadioCell(m.name, "public_delete", m.access_level, isCrud);
        const privHtml = renderRadioCell(m.name, "private", m.access_level, true);
        const rulesHtml = renderRulesCellContent(m);

        globalThis.AmmonlyDom.setSanitizedHtml(tr, `
            <td class="text-start ps-3">
                <div class="d-flex align-items-center gap-2">
                    <span class="avatar avatar-xs bg-primary-subtle text-primary rounded">
                        <i class="${safeIcon}" aria-hidden="true"></i>
                    </span>
                    <div>
                        <div class="fw-semibold text-body">${safeLabel}</div>
                        <div class="text-secondary small font-monospace">${safeName}</div>
                    </div>
                </div>
            </td>
            <td class="text-center">${typeBadgeHtml}</td>
            <td class="text-center">${pubReadHtml}</td>
            <td class="text-center">${pubEditHtml}</td>
            <td class="text-center">${pubDelHtml}</td>
            <td class="text-center">${privHtml}</td>
            <td class="text-center pe-3 rules-cell" data-module="${safeName}">${rulesHtml}</td>
        `);
        return tr;
    }

    globalThis.AmmonlyAccessManagerRenderers = {
        escapeHtml,
        sanitizeIconClass,
        resolveTypeBadge,
        renderRadioCell,
        renderRulesCellContent,
        buildModuleRow,
    };
})();
