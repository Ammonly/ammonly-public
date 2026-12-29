/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file modules-manager.js
 * @description Controller for the Modules Management and Visual Builder board within the system_modules view.
 * @module Modules/Manager
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let isInitialized = false;

    function state() {
        return root.AmmonlyModuleBuilderState?.STATE;
    }

    function stateModule() {
        return root.AmmonlyModuleBuilderState;
    }

    function notifyToast(type, message) {
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(message, type);
            return;
        }
        if (typeof globalThis.showToastNotification === "function") {
            globalThis.showToastNotification(type, message);
        }
    }

    async function loadModulesCatalog() {
        const select = document.getElementById("modules-manager-select");
        const cloneSelect = document.getElementById("clone-module-select");
        const sm = stateModule();
        const s = state();

        try {
            const res = await sm?.apiRequest("/api/v1/system/module-builder/metadata-options");
            const data = res?.data;
            if (!data) {
                return;
            }

            if (s) {
                s.metadata = data;
            }

            if (select && Array.isArray(data.modules)) {
                const currentVal = select.value;
                globalThis.AmmonlyDom.setChildren(select, [
                    globalThis.AmmonlyDom.el("option", { value: "", textContent: __t("✨ + New module (Wizard)") }),
                ]);
                data.modules.forEach((mod) => {
                    const opt = document.createElement("option");
                    opt.value = String(mod.id);
                    opt.textContent = `${mod.label} (${mod.name})`;
                    opt.dataset.name = mod.name;
                    opt.dataset.label = mod.label;
                    select.appendChild(opt);
                });
                select.value = currentVal || "";
            }

            if (cloneSelect && Array.isArray(data.modules)) {
                globalThis.AmmonlyDom.setChildren(cloneSelect, [
                    globalThis.AmmonlyDom.el("option", { value: "", textContent: __t("-- Select module to clone --") }),
                ]);
                data.modules.forEach((mod) => {
                    const opt = document.createElement("option");
                    opt.value = String(mod.id);
                    opt.textContent = `${mod.label} (${mod.name})`;
                    opt.dataset.name = mod.name;
                    opt.dataset.label = mod.label;
                    cloneSelect.appendChild(opt);
                });
            }
        } catch (err) {
            notifyToast("danger", (__t("Failed to load module list:") + " ") + err.message);
        }
    }

    function updateHeaderRecordLink(moduleId) {
        const btn = document.getElementById("btn-modules-open-record");
        const container = document.getElementById("view-tree-container-system_modules")
            || document.getElementById("view-tree-container-modules");
        if (!btn || !container) {
            return;
        }
        const routeUrl = container.dataset.routeUrl || "/system/modules";
        const idNum = Number.parseInt(String(moduleId || "0"), 10);
        const hasId = !Number.isNaN(idNum) && idNum > 0;
        if (hasId) {
            btn.setAttribute("href", `${routeUrl}/${encodeURIComponent(String(idNum))}`);
        }
        btn.classList.toggle("d-none", !hasId);
        btn.classList.toggle("d-inline-flex", hasId);
    }

    async function loadModuleForEditing(moduleId) {
        if (!moduleId) {
            resetToNewModule();
            return;
        }

        const sm = stateModule();
        const badge = document.getElementById("modules-manager-badge");
        updateHeaderRecordLink(moduleId);

        try {
            if (badge) {
                badge.textContent = __t("Loading module definition...");
                badge.className = "badge bg-secondary-subtle text-secondary border fs-6";
            }

            const res = await sm?.apiRequest(`/api/v1/system/module-builder/schema/${moduleId}`);
            const schema = res?.data;
            if (!schema?.basic) {
                throw new Error(__t("Missing module schema data in API response."));
            }

            root.AmmonlyModuleBuilderClone?.loadModuleSchema(schema, true);

            if (badge) {
                badge.textContent = `${__t("Edit mode:")} ${schema.basic.label} (${schema.basic.name})`;
                badge.className = "badge bg-warning-subtle text-warning border border-warning-subtle fs-6";
            }

            root.AmmonlyModuleBuilderNav?.goToStep(1);
            notifyToast("success", `${__t("Loaded module \"")}${schema.basic.label}${__t("\" for editing.")}`);
        } catch (err) {
            notifyToast("danger", (__t("Error loading module:") + " ") + err.message);
            resetToNewModule();
        }
    }

    function resetToNewModule() {
        const s = state();
        const sm = stateModule();
        if (s) {
            s.mode = "new";
            s.moduleId = null;
            s.wizardMode = "advanced";
            s.basic = {
                label: "",
                name: "",
                routeUrl: "",
                tableName: "",
                tablePrefix: "p_mod_",
                iconClass: "bi bi-box-seam",
                type: "crud",
                description: "",
                supportedViews: ["list", "grid"],
                defaultView: "list",
                defaultCreateMode: "standard",
                createPresentationMode: "drawer",
                specialAccess: 1
            };
            s.sections = [
                {
                    id: null,
                    name: "general_info",
                    label: "General",
                    columnsCount: 2,
                    sortOrder: 10,
                    isCollapsible: false,
                    isCollapsedDefault: false,
                    isDefault: true
                }
            ];
            s.relations = [];
        }

        sm?.seedDefaultFields();
        sm?.setNameManuallyEdited(false);
        sm?.setLabelManuallyEdited(false);

        const nameInput = document.getElementById("module-name-input");
        const labelInput = document.getElementById("module-label-input");
        const routeInput = document.getElementById("module-route-input");
        const tableInput = document.getElementById("module-table-input");
        const descInput = document.getElementById("module-desc-input");
        const select = document.getElementById("modules-manager-select");
        const badge = document.getElementById("modules-manager-badge");
        const saveBtnText = document.getElementById("save-btn-text");

        if (nameInput) {
            nameInput.value = "";
            nameInput.readOnly = false;
            nameInput.classList.remove("bg-body-secondary");
        }
        if (labelInput) { labelInput.value = ""; }
        if (routeInput) { routeInput.value = ""; }
        if (tableInput) { tableInput.value = ""; }
        if (descInput) { descInput.value = ""; }
        if (select) { select.value = ""; }
        updateHeaderRecordLink(null);

        root.AmmonlyModuleBuilderBasic?.setModuleIcon("bi bi-box-seam");

        if (badge) {
            badge.textContent = __t("Mode: New module");
            badge.className = "badge bg-primary-subtle text-primary border border-primary-subtle fs-6";
        }
        if (saveBtnText) {
            saveBtnText.textContent = __t("Confirm and create module");
        }

        root.AmmonlyModuleBuilderSections?.renderSectionsTable();
        root.AmmonlyModuleBuilderSections?.populateFieldSectionDropdown();
        root.AmmonlyModuleBuilderFields?.renderFieldsTable();
        root.AmmonlyModuleBuilderRelations?.renderRelationsTable();
        root.AmmonlyModuleBuilderNav?.goToStep(1);
    }

    function switchToTreeViewAndNew() {
        const treeBtn = document.querySelector('.engine-btn-view-mode[data-view-mode="tree"]');
        if (treeBtn) {
            treeBtn.click();
        } else {
            const treeContainer = document.getElementById("view-tree-container-system_modules")
                || document.getElementById("view-tree-container-modules");
            if (treeContainer) {
                treeContainer.classList.remove("d-none");
            }
        }
        resetToNewModule();
    }

    function bindEvents() {
        const select = document.getElementById("modules-manager-select");
        if (select) {
            select.addEventListener("change", () => {
                const modId = select.value;
                if (modId) {
                    loadModuleForEditing(modId);
                } else {
                    resetToNewModule();
                }
            });
        }

        const btnNew = document.getElementById("btn-modules-manager-new");
        if (btnNew) {
            btnNew.addEventListener("click", () => {
                resetToNewModule();
            });
        }

        const btnRefresh = document.getElementById("btn-modules-refresh");
        if (btnRefresh) {
            btnRefresh.addEventListener("click", async () => {
                btnRefresh.classList.add("disabled");
                await loadModulesCatalog();
                btnRefresh.classList.remove("disabled");
                notifyToast("info", __t("Updated list of available modules."));
            });
        }
    }

    async function init() {
        if (!document.getElementById("view-tree-container-system_modules")
            && !document.getElementById("view-tree-container-modules")) {
            return;
        }

        if (!isInitialized) {
            bindEvents();
            isInitialized = true;
        }

        await loadModulesCatalog();

        const urlParams = new URLSearchParams(globalThis.location?.search || "");
        const editId = urlParams.get("record_id") || urlParams.get("edit") || urlParams.get("module_id");
        if (editId) {
            const select = document.getElementById("modules-manager-select");
            if (select) {
                select.value = editId;
            }
            await loadModuleForEditing(editId);
        }
    }

    root.AmmonlyModulesManager = Object.freeze({
        init,
        loadModulesCatalog,
        loadModuleForEditing,
        resetToNewModule,
        switchToTreeViewAndNew
    });

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            const toolbarBuilderBtn = document.getElementById("btn-module-builder-system_modules")
                || document.getElementById("btn-module-builder-modules");
            if (toolbarBuilderBtn) {
                toolbarBuilderBtn.addEventListener("click", (evt) => {
                    evt.preventDefault();
                    switchToTreeViewAndNew();
                });
            }
        });
    }
})(globalThis);
