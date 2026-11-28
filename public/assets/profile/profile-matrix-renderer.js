/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";
/** @file profile-matrix-renderer.js — Profile Permission Matrix DOM renderers. */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => globalThis.AmmonlyUtils?.escapeHtml?.(s) ?? String(s ?? "")
        .replaceAll("&", "&amp;").replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#39;");
    const cssEsc = (v) => (globalThis.CSS?.escape ? globalThis.CSS.escape(String(v)) : String(v));
    const SECTION_HEAD_CONFIG = {
        client: {
            title: __t("Client Modules (Operational)"),
            icon: "bi-briefcase-fill text-primary",
            badgeClass: "bg-primary-subtle text-primary",
            disableTitle: __t("Disable Client section"),
            enableTitle: __t("Enable Client section"),
            btnClass: "btn-outline-secondary",
            btnIdAttr: "",
        },
        admin: {
            title: __t("Admin Modules (Configuration & Platform)"),
            icon: "bi-shield-shaded text-danger",
            badgeClass: "bg-danger-subtle text-danger",
            disableTitle: __t("Disable all in Admin"),
            enableTitle: __t("Enable all in Admin"),
            btnClass: "btn-outline-danger",
            btnIdAttr: 'id="btn-admin-disable-all"',
        },
    };
    function renderSectionHeader(tbody, scope, count) {
        const conf = SECTION_HEAD_CONFIG[scope] || SECTION_HEAD_CONFIG.client;
        const tr = document.createElement("tr");
        tr.className = `profiles-matrix__section-header profiles-matrix__section-header--${scope}`;
        tr.dataset.sectionScope = scope;
        const btnIdAttr = conf.btnIdAttr;
        const badgeCls = conf.badgeClass;
        const btnCls = conf.btnClass;
        tr.innerHTML = `
            <td colspan="6" class="py-2.5 px-3">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi ${escapeHtml(conf.icon)} fs-5" aria-hidden="true"></i>
                        <span class="fw-bold text-body fs-6">${escapeHtml(conf.title)}</span>
                        <span class="badge ${badgeCls} rounded-pill font-monospace">
                            ${Number(count)} ${__t("modules")}
                        </span>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button type="button"
                                class="btn btn-sm ${btnCls} profiles-matrix__btn-section-disable shadow-sm"
                                ${btnIdAttr} data-scope="${escapeHtml(scope)}"
                                aria-label="${escapeHtml(conf.disableTitle)}" title="${escapeHtml(conf.disableTitle)}">
                            <i class="bi bi-slash-circle-fill me-1" aria-hidden="true"></i>
                            <span>${escapeHtml(conf.disableTitle)}</span>
                        </button>
                        <button type="button"
                                class="btn btn-sm btn-outline-secondary profiles-matrix__btn-section-enable shadow-sm"
                                data-scope="${escapeHtml(scope)}"
                                aria-label="${escapeHtml(conf.enableTitle)}" title="${escapeHtml(conf.enableTitle)}">
                            <i class="bi bi-check-circle me-1" aria-hidden="true"></i>
                            <span>${__t("Enable section")}</span>
                        </button>
                    </div>
                </div>
            </td>`;
        tbody.appendChild(tr);
    }
    function buildCrudCheckbox(mod, action, label, mfaKey = "") {
        const checkedAttr = mod[action] ? "checked" : "";
        const safeMod = escapeHtml(mod.module_name);
        const cbHtml = `<input type="checkbox" class="form-check-input profiles-matrix__action-checkbox"
                       data-action="${escapeHtml(action)}" data-module="${safeMod}" ${checkedAttr}
                       aria-label="${escapeHtml(label)} ${escapeHtml(mod.label)}">`;
        if (!mfaKey) return cbHtml;
        const mfaOn = Boolean(mod[mfaKey]);
        const btnCls = mfaOn ? "btn-warning" : "btn-ghost-secondary";
        const iconCls = mfaOn ? "bi-shield-lock-fill" : "bi-shield-lock";
        const mfaLabel = escapeHtml(__t("Require MFA confirmation"));
        return `<div class="d-inline-flex align-items-center justify-content-center gap-1">${cbHtml}`
            + `<button type="button" class="btn btn-sm p-0 px-1 profiles-matrix__mfa-btn ${btnCls}"`
            + ` data-mfa-key="${escapeHtml(mfaKey)}" data-module="${safeMod}" data-mfa-active="${mfaOn ? '1' : '0'}"`
            + ` title="${mfaLabel}" aria-label="${mfaLabel}">`
            + `<i class="bi ${iconCls} small" aria-hidden="true"></i></button></div>`;
    }
    function buildCrudActionCells(mod, fieldCount, actionCount, targetId) {
        const safeTargetId = escapeHtml(targetId);
        const safeModName = escapeHtml(mod.module_name);
        const fCnt = Number(fieldCount);
        const aCnt = Number(actionCount);
        const fieldsBtn = `<button type="button" class="profiles-matrix__accordion-btn me-1" data-bs-toggle="collapse"
                     data-bs-target="#${safeTargetId}" data-open-tab="fields" data-module="${safeModName}"
                     aria-expanded="false" aria-controls="${safeTargetId}"
                     title="${__t("Fields (")}${fCnt})" aria-label="${__t("Fields (")}${fCnt})">
                <span class="badge bg-secondary-subtle text-secondary rounded-pill">${__t("Fields")}: ${fCnt}</span>
                <i class="bi bi-chevron-down profiles-matrix__chevron" aria-hidden="true"></i></button>`;
        const actionsBtn = aCnt > 0
            ? `<button type="button" class="profiles-matrix__accordion-btn" data-bs-toggle="collapse"
                     data-bs-target="#${safeTargetId}" data-open-tab="actions" data-module="${safeModName}"
                     aria-expanded="false" aria-controls="${safeTargetId}"
                     title="${__t("Actions (")}${aCnt})" aria-label="${__t("Actions (")}${aCnt})">
                <span class="badge bg-primary-subtle text-primary rounded-pill">${__t("Actions:")} ${aCnt}</span>
                <i class="bi bi-lightning-charge" aria-hidden="true"></i></button>` : "";
        return {
            viewHtml: buildCrudCheckbox(mod, "can_view", "Browsing"),
            createHtml: buildCrudCheckbox(mod, "can_create", "Creation", "mfa_create"),
            editHtml: buildCrudCheckbox(mod, "can_edit", __t("Edit"), "mfa_edit"),
            deleteHtml: buildCrudCheckbox(mod, "can_delete", "Deletion", "mfa_delete"),
            expandHtml: `<div class="d-inline-flex align-items-center gap-1">${fieldsBtn}${actionsBtn}</div>`,
        };
    }
    function buildNonCrudActionCells(mod) {
        const noCrudSpan = '<span class="text-secondary opacity-50 font-monospace">—</span>';
        return {
            viewHtml: `<div class="form-check form-switch d-inline-flex justify-content-center m-0">
                <input type="checkbox" class="form-check-input profiles-matrix__action-checkbox cursor-pointer"
                       role="switch" data-action="can_view" data-module="${escapeHtml(mod.module_name)}"
                       ${mod.can_view ? "checked" : ""}
                       aria-label="${__t("Enable / Disable")} ${escapeHtml(mod.label)}">
            </div>`,
            createHtml: noCrudSpan, editHtml: noCrudSpan, deleteHtml: noCrudSpan,
            expandHtml: '<span class="text-secondary opacity-50 font-monospace me-2">—</span>',
        };
    }
    function renderFieldHtml(moduleName, f) {
        const perm = ["edit", "view", "hide"].includes(f.permission) ? f.permission : "edit";
        const hideActiveCls = perm === "hide" ? "is-active" : "";
        const safeLabel = escapeHtml(f.label || "");
        const safeKey = escapeHtml(f.field_key || "");
        return `
            <div class="profiles-field-row profiles-field-card w-100"
                 data-field-key="${safeKey}" data-field-label="${escapeHtml(String(f.label || "").toLowerCase())}">
                <div class="profiles-matrix__field-item border">
                    <div class="d-flex align-items-center gap-2 min-w-0 flex-grow-1 flex-wrap flex-md-nowrap">
                        <div class="profiles-matrix__field-name fw-medium text-body text-truncate" title="${safeLabel}">
                            ${safeLabel}
                        </div>
                        <div class="profiles-matrix__field-meta d-flex align-items-center gap-1.5 flex-shrink-0">
                            <span class="text-secondary font-monospace small">${safeKey}</span>
                            <span class="badge bg-secondary-subtle text-secondary font-monospace">
                                ${escapeHtml(f.uitype_name)}
                            </span>
                        </div>
                    </div>
                    <div class="profiles-switch flex-shrink-0 ms-auto" role="group"
                         data-module="${escapeHtml(moduleName)}" data-field="${safeKey}"
                         aria-label="Permission ${safeLabel}">
                        <div class="profiles-switch__glider profiles-switch__glider--${escapeHtml(perm)}"
                             aria-hidden="true"></div>
                        <button type="button" class="profiles-switch__btn ${perm === 'edit' ? 'is-active' : ''}"
                                data-value="edit" title="${__t("Edit")}" aria-label="${__t("Edit")}">
                            <i class="bi bi-pencil-fill" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="profiles-switch__btn ${perm === 'view' ? 'is-active' : ''}"
                                data-value="view" title="${__t("Read only")}" aria-label="${__t("Read only")}">
                            <i class="bi bi-eye-fill" aria-hidden="true"></i>
                        </button>
                        <button type="button"
                                class="profiles-switch__btn profiles-switch__btn--danger ${hideActiveCls}"
                                data-value="hide" title="${__t("Hidden")}" aria-label="${__t("Hidden")}">
                            <i class="bi bi-eye-slash-fill" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            </div>`;
    }
    function renderBulkBtn(mod, perm, icon, title, isDanger = false) {
        const cls = isDanger ? "profiles-switch__btn--danger" : "";
        const safeTitle = escapeHtml(title);
        return `<button type="button" class="profiles-switch__btn ${cls} btn-bulk-field"
                        data-module="${escapeHtml(mod)}" data-perm="${escapeHtml(perm)}"
                        title="${safeTitle}" aria-label="${safeTitle}">
                    <i class="bi ${escapeHtml(icon)}" aria-hidden="true"></i>
                </button>`;
    }
    function renderActionCard(act, icon, iconColor, moduleName, sectionKey = "") {
        const checkedAttr = (act.is_granted ?? act.is_permitted) ? "checked" : "";
        const sectionAttr = sectionKey ? `data-section="${escapeHtml(sectionKey)}"` : "";
        const safeLabel = escapeHtml(act.label);
        const safeActName = escapeHtml(act.action_name);
        const mfaOn = Boolean(act.require_mfa);
        const mfaCls = mfaOn ? "btn-warning" : "btn-ghost-secondary";
        const mfaIcon = mfaOn ? "bi-shield-lock-fill" : "bi-shield-lock";
        const mfaTitle = escapeHtml(__t("Require MFA confirmation"));
        return `<div class="col"><div class="p-2 border rounded bg-body d-flex align-items-center
                        justify-content-between gap-2 shadow-xs">
                <div class="d-flex align-items-center gap-2 min-w-0">
                    <i class="${escapeHtml(act.icon_class || icon)} ${escapeHtml(iconColor)} fs-5"
                       aria-hidden="true"></i>
                    <div class="min-w-0">
                        <div class="fw-medium text-body text-truncate small" title="${safeLabel}">${safeLabel}</div>
                        <div class="text-secondary font-monospace" style="font-size:0.72rem;">${safeActName}</div>
                    </div>
                </div>
                <div class="d-inline-flex align-items-center gap-1 flex-shrink-0">
                    <div class="form-check form-switch m-0">
                        <input type="checkbox" class="form-check-input profiles-matrix__action-toggle"
                               role="switch" data-module="${escapeHtml(moduleName || '')}" ${sectionAttr}
                               data-action-name="${safeActName}" ${checkedAttr} aria-label="${safeLabel}">
                    </div>
                    <button type="button" class="btn btn-sm p-0 px-1 profiles-matrix__action-mfa-btn ${mfaCls}"
                            data-module="${escapeHtml(moduleName || '')}" ${sectionAttr}
                            data-action-name="${safeActName}" data-mfa-active="${mfaOn ? '1' : '0'}"
                            title="${mfaTitle}" aria-label="${mfaTitle}">
                        <i class="bi ${mfaIcon} small" aria-hidden="true"></i></button>
                </div></div></div>`;
    }
    function renderModuleActionsList(mod) {
        const actions = mod.actions || [];
        if (actions.length === 0) {
            return '<div class="text-secondary small py-2 px-1">' + __t("No additional actions for this module.") +
                '</div>';
        }
        const cardsHtml = actions.map((act) =>
            renderActionCard(act, "bi bi-lightning-charge", "text-primary", mod.module_name, "module")
        ).join("");
        return `<div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-2 py-1">${cardsHtml}</div>`;
    }
    function renderCrudFieldsAccordion(tbody, mod, modScope, targetId, tr, onCollapseToggle) {
        const trFields = document.createElement("tr");
        trFields.className = "profiles-matrix__fields-row";
        trFields.dataset.scope = modScope;
        const fieldCount = Number(mod.fields ? mod.fields.length : 0);
        const actionCount = Number(mod.actions ? mod.actions.length : 0);
        const safeModName = escapeHtml(mod.module_name);
        const safeModLabel = escapeHtml(mod.label);
        const bulkBtnsHtml = [
            renderBulkBtn(mod.module_name, "edit", "bi-pencil-fill", __t("Set: Edit")),
            renderBulkBtn(mod.module_name, "view", "bi-eye-fill", __t("Set: Read")),
            renderBulkBtn(mod.module_name, "hide", "bi-eye-slash-fill", __t("Set: Hidden"), true),
        ].join("");
        const actionsTabHtml = actionCount > 0 ? `
            <li class="nav-item" role="presentation">
                <button class="nav-link py-1 px-2.5 small fw-semibold" id="tab-actions-${safeModName}"
                        data-bs-toggle="tab" data-bs-target="#pane-actions-${safeModName}" type="button" role="tab">
                    <i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>
                    ${__t("Module actions (")}${Number(actionCount)})
                </button>
            </li>` : "";
        const fieldItemsHtml = (mod.fields || []).map((f) => renderFieldHtml(mod.module_name, f)).join("");
        const actionsPaneHtml = actionCount > 0
            ? `<div class="tab-pane fade" id="pane-actions-${safeModName}" role="tabpanel">${
                renderModuleActionsList(mod)
            }</div>` : "";
        trFields.innerHTML = `
            <td colspan="6" class="profiles-matrix__fields-cell">
                <div id="${escapeHtml(targetId)}" class="collapse">
                    <div class="profiles-matrix__fields-wrapper">
                        <ul class="nav nav-tabs nav-tabs-sm border-bottom mb-2.5" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active py-1 px-2.5 small fw-semibold"
                                        id="tab-fields-${safeModName}" data-bs-toggle="tab"
                                        data-bs-target="#pane-fields-${safeModName}" type="button" role="tab">
                                    <i class="bi bi-input-cursor me-1" aria-hidden="true"></i>
                                    ${__t("Fields (")}${Number(fieldCount)})
                                </button>
                            </li>
                            ${actionsTabHtml}
                        </ul>
                        <div class="tab-content">
                            <div class="tab-pane fade show active" id="pane-fields-${safeModName}" role="tabpanel">
                                <div class="profiles-matrix__bulk-bar">
                                    <div class="small fw-semibold text-secondary">
                                        <i class="bi bi-shield-check me-1" aria-hidden="true"></i>
                                        ${__t("Module fields:")} ${safeModLabel}
                                    </div>
                                    <div class="profiles-switch profiles-switch--bulk" role="group"
                                         data-module="${safeModName}"
                                         aria-label="${__t("All fields in module")} ${safeModLabel}">
                                        <div class="profiles-switch__glider" aria-hidden="true"></div>
                                        ${bulkBtnsHtml}
                                    </div>
                                </div>
                                <div class="profiles-matrix__fields-list d-flex flex-column gap-1.5">
                                    ${fieldItemsHtml}
                                </div>
                            </div>
                            ${actionsPaneHtml}
                        </div>
                    </div>
                </div>
            </td>`;
        const collapseDiv = trFields.querySelector(`#${cssEsc(targetId)}`);
        if (collapseDiv) {
            collapseDiv.addEventListener("show.bs.collapse", () => {
                trFields.classList.add("is-open");
                tr.classList.add("is-expanded");
                if (typeof onCollapseToggle === "function") onCollapseToggle();
            });
            collapseDiv.addEventListener("hidden.bs.collapse", () => {
                trFields.classList.remove("is-open");
                tr.classList.remove("is-expanded");
                if (typeof onCollapseToggle === "function") onCollapseToggle();
            });
        }
        tbody.appendChild(trFields);
    }

    function renderModuleRow(tbody, mod, onCollapseToggle) {
        const modScope = mod.scope || (mod.is_client ? "client" : "admin");
        const isCrud = Boolean(mod.is_crud ?? (mod.type === "crud"));
        const tr = document.createElement("tr");
        tr.className = "profiles-matrix__module-row";
        tr.dataset.module = mod.module_name;
        tr.dataset.scope = modScope;

        const fieldCount = mod.fields ? mod.fields.length : 0;
        const actionCount = mod.actions ? mod.actions.length : 0;
        const targetId = `profiles-fields-${mod.module_name}`;
        const { viewHtml, createHtml, editHtml, deleteHtml, expandHtml } = isCrud
            ? buildCrudActionCells(mod, fieldCount, actionCount, targetId)
            : buildNonCrudActionCells(mod);
        const nonCrudBadgeHtml = !isCrud
            ? '<span class="badge bg-secondary-subtle text-secondary small px-1.5 py-0.5">Non-CRUD</span>'
            : "";

        tr.innerHTML = `
            <td class="ps-3 py-1 text-nowrap profiles-matrix__col-name">
                <div class="d-flex align-items-center gap-2">
                    <i class="${escapeHtml(mod.icon_class || 'bi bi-folder')} text-primary fs-5" aria-hidden="true"></i>
                    <span class="fw-semibold text-body text-truncate"
                          title="${escapeHtml(mod.label)} (${escapeHtml(mod.module_name)})">
                        ${escapeHtml(mod.label)}
                    </span>
                    ${nonCrudBadgeHtml}
                </div>
            </td>
            <td class="text-center py-1 profiles-matrix__col-checkbox">${viewHtml}</td>
            <td class="text-center py-1 profiles-matrix__col-checkbox">${createHtml}</td>
            <td class="text-center py-1 profiles-matrix__col-checkbox">${editHtml}</td>
            <td class="text-center py-1 profiles-matrix__col-checkbox">${deleteHtml}</td>
            <td class="pe-3 py-1 text-end profiles-matrix__col-expand">${expandHtml}</td>`;

        tbody.appendChild(tr);
        if (isCrud) {
            renderCrudFieldsAccordion(tbody, mod, modScope, targetId, tr, onCollapseToggle);
        }
    }
    function renderActionCardGroupSection(tbody, config) {
        const { sectionKey, title, icon, badgeClass, iconColor, actions, moduleName } = config;
        if (!actions || actions.length === 0) return;
        const trHeader = document.createElement("tr");
        trHeader.className = `profiles-matrix__section-header profiles-matrix__section-header--${sectionKey}`;
        trHeader.dataset.sectionScope = sectionKey;
        trHeader.innerHTML = `
            <td colspan="6" class="py-2.5 px-3 bg-body-tertiary border-top">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <i class="${escapeHtml(icon)} ${escapeHtml(iconColor)} fs-5" aria-hidden="true"></i>
                        <span class="fw-bold text-body fs-6">${escapeHtml(title)}</span>
                        <span class="badge ${badgeClass} rounded-pill font-monospace">
                            ${Number(actions.length)} ${__t("actions")}
                        </span>
                    </div>
                </div>
            </td>`;
        tbody.appendChild(trHeader);
        const trBody = document.createElement("tr");
        trBody.className = `profiles-matrix__${sectionKey}-row`;
        trBody.dataset.scope = sectionKey;
        const cardsHtml = actions.map((act) =>
            renderActionCard(act, icon, iconColor, moduleName, sectionKey)
        ).join("");
        trBody.innerHTML = `
            <td colspan="6" class="p-3 bg-body-tertiary border-bottom">
                <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-2">${cardsHtml}</div>
            </td>`;
        tbody.appendChild(trBody);
    }

    function renderWebmailActionsSection(tbody, webmailActions) {
        renderActionCardGroupSection(tbody, {
            sectionKey: "webmail", title: __t("Mail client (Webmail)"), icon: "bi bi-envelope-at",
            badgeClass: "bg-primary-subtle text-primary-emphasis", iconColor: "text-primary",
            actions: webmailActions, moduleName: "webmail",
        });
    }
    function renderOtherActionsSection(tbody, otherActions) {
        renderActionCardGroupSection(tbody, {
            sectionKey: "other", title: __t("Other (General and system actions)"), icon: "bi bi-gear-wide-connected",
            badgeClass: "bg-warning-subtle text-warning-emphasis", iconColor: "text-warning",
            actions: otherActions, moduleName: "",
        });
    }
    globalThis.AmmonlyProfileMatrixRenderer = {
        renderSectionHeader, renderModuleRow, renderWebmailActionsSection, renderOtherActionsSection, renderFieldHtml
    };
})();
