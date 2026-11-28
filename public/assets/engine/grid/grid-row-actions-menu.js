/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-row-actions-menu.js
 * @description Builds accessible DataGrid row action buttons and dropdown items (Configuration, Export, CRUD).
 * @module EngineGrid/RowActionsMenu
 */

(function () {
    const t = (key, fallback) => String((globalThis.AmmonlyUtils?.t || globalThis.t)?.(key) ?? fallback);

    function escapeHtml(str) {
        if (globalThis.AmmonlyGridCellRenderers?.escapeHtml) {
            return globalThis.AmmonlyGridCellRenderers.escapeHtml(str);
        }
        if (str === null || str === undefined) {
            return "";
        }
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#39;");
    }

    function buildConfigurationUrl(routeBase, recordId, state) {
        const cleanId = encodeURIComponent(String(recordId ?? "").replace(/\s+/g, ""));
        const params = new URLSearchParams();
        params.set("view_mode", "tree");
        params.set("record_id", cleanId);
        const cfgParam = state?.configurationParam || "workflow_id";
        if (cfgParam !== "record_id") {
            params.set(cfgParam, cleanId);
        }

        const urlParams = new URLSearchParams(globalThis.location?.search || "");
        const tier = state?.level || urlParams.get("tier") || urlParams.get("level") || "";
        if (tier !== "") {
            params.set("tier", String(tier));
        }

        return `${routeBase}?${params.toString()}`;
    }

    function buildWizardMenuItemHtml(state, recordId, defaultWizardLbl) {
        const rawClass = String(state?.wizardEditClass || "").trim();
        if (!rawClass) {
            return "";
        }
        const safeClass = escapeHtml(rawClass);
        const customLbl = String(state?.wizardEditLabel || "").trim();
        const wizardLbl = customLbl ? escapeHtml(t(customLbl, customLbl)) : defaultWizardLbl;
        return '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 ' +
            `rounded text-primary ${safeClass}" data-record-id="${recordId}">` +
            '<i class="bi bi-magic text-primary" aria-hidden="true"></i>' +
            `<span>${wizardLbl}</span></button></li>`;
    }

    function buildStandardWritableMenuHtml(ctx) {
        const { currentStatus, moduleName, recordId, safeTitle, routeBase, state, editWizardLbl, buildRecordUrl } = ctx;
        const restoreLbl = escapeHtml(t("Restore", "Restore"));
        const deletePermLbl = escapeHtml(t("Delete permanently", "Delete permanently"));
        if (currentStatus === 3) {
            return '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded ' +
                `text-success btn-status-record" data-record-id="${recordId}" data-target-status="1" ` +
                `data-module="${moduleName}"><i class="bi bi-arrow-counterclockwise text-success"></i>` +
                `<span>${restoreLbl}</span></button></li><li><hr class="dropdown-divider my-1"></li>` +
                '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 ' +
                `rounded text-danger btn-delete-record" data-record-id="${recordId}" data-module="${moduleName}" ` +
                `data-record-title="${safeTitle}" data-is-permanent="1">` +
                `<i class="bi bi-trash-fill text-danger"></i><span>${deletePermLbl}</span></button></li>`;
        }
        if (currentStatus === 2) {
            const restoreAvailLbl = escapeHtml(t("Restore to Available", "Restore to Available"));
            const moveTrashLbl = escapeHtml(t("Move to Trash", "Move to Trash"));
            return '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded ' +
                `text-success btn-status-record" data-record-id="${recordId}" data-target-status="1" ` +
                `data-module="${moduleName}"><i class="bi bi-arrow-counterclockwise text-success"></i>` +
                `<span>${restoreAvailLbl}</span></button></li>` +
                '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 ' +
                `rounded text-danger btn-delete-record" data-record-id="${recordId}" data-module="${moduleName}" ` +
                `data-record-title="${safeTitle}"><i class="bi bi-trash text-danger"></i>` +
                `<span>${moveTrashLbl}</span></button></li>`;
        }

        const builderOption = buildWizardMenuItemHtml(state, recordId, editWizardLbl);
        const editHref = escapeHtml(buildRecordUrl(routeBase, recordId, state, "/edit"));
        const editLbl = escapeHtml(t("Edit", "Edit"));
        const duplicateLbl = escapeHtml(t("Duplicate", "Duplicate"));
        const archiveLbl = escapeHtml(t("Archive", "Archive"));
        const deleteLbl = escapeHtml(t("Delete", "Delete"));
        return `${builderOption}` +
            '<li><a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded btn-edit-record" ' +
            `href="${editHref}" data-record-id="${recordId}" data-module="${moduleName}">` +
            `<i class="bi bi-pencil text-warning"></i><span>${editLbl}</span></a></li>` +
            '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 ' +
            `rounded btn-duplicate-record" data-record-id="${recordId}" data-module="${moduleName}" ` +
            `data-route="${escapeHtml(routeBase)}"><i class="bi bi-files text-primary"></i>` +
            `<span>${duplicateLbl}</span></button></li>` +
            '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 ' +
            `rounded text-warning btn-status-record" data-record-id="${recordId}" data-target-status="2" ` +
            `data-module="${moduleName}"><i class="bi bi-archive text-warning"></i>` +
            `<span>${archiveLbl}</span></button></li>` +
            '<li><hr class="dropdown-divider my-1"></li>' +
            '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 ' +
            `rounded text-danger btn-delete-record" data-record-id="${recordId}" data-module="${moduleName}" ` +
            `data-record-title="${safeTitle}"><i class="bi bi-trash text-danger"></i>` +
            `<span>${deleteLbl}</span></button></li>`;
    }

    const EXCLUSIVE_DEFAULT_MODULES = new Set(["view_templates", "system_view_templates", "system_languages"]);

    function isTruthyFlag(val) {
        return val === 1 || val === "1" || val === true || val === "Yes" || val === "on";
    }

    function buildDefaultAndPreviewControls(record, moduleName, safeMod, safeId, isWritable, currentStatus) {
        const cleanMod = String(moduleName || "").trim();
        let quickBtns = "";
        let menuItem = "";
        const rawViewType = String(record.view_type_badge?.raw ?? record.view_type ?? "").trim();
        const rawDefault = record.is_default_badge?.raw ?? record.is_default;

        if ((cleanMod === "view_templates" || cleanMod === "system_view_templates")
            && rawViewType === "storefront_theme"
            && typeof record.code === "string" && /^[a-z0-9_.-]{2,80}$/i.test(record.code.trim())
        ) {
            const previewHref = `/shop?shop_theme=${encodeURIComponent(record.code.trim())}`;
            const previewLbl = escapeHtml(t("Preview storefront", "Preview storefront"));
            quickBtns += `<a class="btn btn-icon btn-ghost-azure btn-sm p-1 rounded" href="${escapeHtml(previewHref)}"`
                + ` target="_blank" rel="noopener noreferrer" title="${previewLbl}"`
                + ` aria-label="${previewLbl} #${safeId}"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>`
                + "</a>";
        }

        if (isWritable && currentStatus === 1 && EXCLUSIVE_DEFAULT_MODULES.has(cleanMod)
            && rawDefault !== undefined && rawDefault !== null
            && !isTruthyFlag(rawDefault)
        ) {
            const setDefLbl = escapeHtml(t("Set as default", "Set as default"));
            quickBtns += '<button type="button" class="btn btn-icon btn-ghost-warning btn-sm p-1 rounded '
                + `btn-set-default-record" data-record-id="${safeId}" data-module="${safeMod}" `
                + `title="${setDefLbl}" aria-label="${setDefLbl} #${safeId}">`
                + '<i class="bi bi-star" aria-hidden="true"></i></button>';
            menuItem = '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 '
                + `rounded text-warning btn-set-default-record" data-record-id="${safeId}" data-module="${safeMod}">`
                + '<i class="bi bi-star-fill text-warning" aria-hidden="true"></i>'
                + `<span>${setDefLbl}</span></button></li>`;
        }

        return { quickBtns, menuItem };
    }

    function buildActionsContainerHtml(ctx) {
        const {
            record, recordId, safeTitle, routeBase, isWritable, moduleName, state, buildRecordUrl,
        } = ctx;
        const rawStatus = record.special_access ?? record.record_status;
        const currentStatus = rawStatus !== undefined && rawStatus !== null
            ? Number.parseInt(rawStatus, 10)
            : 1;
        const isSystemRecord = currentStatus === 0 || Boolean(record.is_system);
        const editWizardLbl = escapeHtml(t("Edit in Wizard", "Edit in Wizard"));
        const safeMod = escapeHtml(moduleName);
        const safeId = escapeHtml(recordId);

        let writableMenuItems = "";
        if (isWritable && !isSystemRecord) {
            writableMenuItems = buildStandardWritableMenuHtml({
                currentStatus, moduleName: safeMod, recordId: safeId, safeTitle,
                routeBase, state, editWizardLbl, buildRecordUrl,
            });
        } else if (isWritable && currentStatus === 1) {
            const wizItem = buildWizardMenuItemHtml(state, safeId, editWizardLbl);
            if (wizItem) {
                const editHref = escapeHtml(buildRecordUrl(routeBase, recordId, state, "/edit"));
                const editLbl = escapeHtml(t("Edit", "Edit"));
                writableMenuItems = `${wizItem}` +
                    '<li><a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded btn-edit-record" ' +
                    `href="${editHref}" data-record-id="${safeId}" data-module="${safeMod}">` +
                    `<i class="bi bi-pencil text-warning"></i><span>${editLbl}</span></a></li>`;
            }
        }

        const hasTree = Boolean(state?.hasTree);
        const configLbl = escapeHtml(t("Configuration", "Configuration"));
        const configHref = hasTree ? escapeHtml(buildConfigurationUrl(routeBase, recordId, state)) : "";
        const quickConfigBtn = hasTree
            ? `<a class="btn btn-icon btn-ghost-primary btn-sm p-1 rounded js-row-open-config" href="${configHref}" ` +
              `title="${configLbl}" aria-label="${configLbl} #${safeId}">` +
              '<i class="bi bi-sliders" aria-hidden="true"></i></a>'
            : "";
        const configMenuItem = hasTree
            ? '<li><a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded text-primary" ' +
              `href="${configHref}"><i class="bi bi-sliders text-primary" aria-hidden="true"></i>` +
              `<span>${configLbl}</span></a></li>`
            : "";

        const exportLbl = escapeHtml(t("Export", "Export"));
        const exportMenuItem = state?.canExport
            ? '<li><button type="button" class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded ' +
              `btn-trigger-grid-export" data-module="${safeMod}" data-record-id="${safeId}">` +
              '<i class="bi bi-download text-azure" aria-hidden="true"></i>' +
              `<span>${exportLbl}</span></button></li>`
            : "";

        const defaultControls = buildDefaultAndPreviewControls(
            record, moduleName, safeMod, safeId, isWritable, currentStatus
        );
        const actionsLbl = escapeHtml(t("Actions", "Actions"));
        const detailLbl = escapeHtml(t("Detail", "Detail"));
        const detailHref = escapeHtml(buildRecordUrl(routeBase, recordId, state));
        return `${defaultControls.quickBtns}${quickConfigBtn}` +
            '<button type="button" class="btn btn-icon btn-ghost-secondary btn-sm p-1 rounded" ' +
            `data-bs-toggle="dropdown" aria-expanded="false" title="${actionsLbl}" ` +
            `aria-label="${actionsLbl} #${safeId}"><i class="bi bi-three-dots-vertical fs-5"></i></button>` +
            `<ul class="dropdown-menu dropdown-menu-start shadow-sm border-secondary-subtle p-1">${configMenuItem}` +
            `${defaultControls.menuItem}` +
            '<li><a class="dropdown-item d-flex align-items-center gap-2 py-1 px-2 rounded" ' +
            `href="${detailHref}"><i class="bi bi-eye text-primary"></i><span>${detailLbl}</span></a></li>` +
            `${exportMenuItem}${writableMenuItems}</ul>`;
    }

    globalThis.AmmonlyGridRowActionsMenu = {
        buildConfigurationUrl,
        buildActionsContainerHtml,
    };
})();
