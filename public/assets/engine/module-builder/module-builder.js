/**
 * Module Builder Wizard Client Script (Coordinator)
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    function init() {
        const app = document.getElementById("module-builder-app");
        if (!app) {
            return;
        }

        const stateMod = root.AmmonlyModuleBuilderState;
        const navMod = root.AmmonlyModuleBuilderNav;
        const basicMod = root.AmmonlyModuleBuilderBasic;
        const cloneMod = root.AmmonlyModuleBuilderClone;
        const secMod = root.AmmonlyModuleBuilderSections;
        const fieldMod = root.AmmonlyModuleBuilderFields;
        const relMod = root.AmmonlyModuleBuilderRelations;

        const configEl = document.getElementById("module-builder-config");
        if (configEl && stateMod?.STATE) {
            stateMod.STATE.mode = configEl.dataset.mode || "new";
            if (configEl.dataset.moduleId) {
                stateMod.STATE.moduleId = Number.parseInt(configEl.dataset.moduleId, 10);
            }
            if (configEl.dataset.metadata) {
                try {
                    stateMod.STATE.metadata = JSON.parse(configEl.dataset.metadata);
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            }
        }

        stateMod?.seedDefaultFields();
        navMod?.bindNavigationEvents();
        basicMod?.bindPresetsEvents();
        cloneMod?.bindCloneModuleEvents();
        basicMod?.bindModeSwitchEvents();
        basicMod?.bindBasicInfoEvents();
        basicMod?.bindIconPickerEvents();
        secMod?.bindSectionEvents();
        fieldMod?.bindFieldEvents();
        fieldMod?.bindSmartPasteEvents();
        relMod?.bindFilterEvents();
        relMod?.bindRelationEvents();
        relMod?.bindSmartRelationsEvents();

        navMod?.goToStep(1);
        secMod?.renderSectionsTable();
        fieldMod?.renderFieldsTable();
        relMod?.renderRelationsTable();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})(globalThis);
