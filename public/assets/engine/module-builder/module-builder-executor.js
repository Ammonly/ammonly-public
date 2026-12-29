/**
 * Module Builder Execution & Progress Modal Controller
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function notifyToast(type, message) {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
        } else if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        } else if (typeof globalThis.AmmToast?.[type] === "function") {
            globalThis.AmmToast[type](message);
        }
    }

    function state() {
        return root.AmmonlyModuleBuilderState?.STATE;
    }

    function stateModule() {
        return root.AmmonlyModuleBuilderState;
    }

    function sleep(ms) {
        return new Promise((resolve) => setTimeout(resolve, ms));
    }

    function resetCreationSteps() {
        const dom = globalThis.AmmonlyDom;
        for (let i = 1; i <= 5; i++) {
            const stepEl = document.getElementById(`step-status-${i}`);
            if (stepEl) {
                const icon = stepEl.querySelector(".creation-step-icon");
                const badge = stepEl.querySelector(".status-badge");
                if (icon) {
                    icon.className = "creation-step-icon pending";
                    dom.setChildren(icon, [dom.icon(`bi bi-${i}-circle`)]);
                }
                if (badge) {
                    badge.className = "badge bg-secondary-subtle text-secondary small status-badge";
                    badge.textContent = __t("Pending");
                }
            }
        }
    }

    function setStepActive(stepIdx) {
        const dom = globalThis.AmmonlyDom;
        const stepEl = document.getElementById(`step-status-${stepIdx}`);
        if (stepEl) {
            const icon = stepEl.querySelector(".creation-step-icon");
            const badge = stepEl.querySelector(".status-badge");
            if (icon) {
                icon.className = "creation-step-icon in-progress";
                dom.setChildren(icon, [
                    dom.el("span", { className: "spinner-border spinner-border-sm", role: "status" }),
                ]);
            }
            if (badge) {
                badge.className = "badge bg-primary-subtle text-primary small status-badge";
                badge.textContent = __t("In progress");
            }
        }
    }

    function setStepCompleted(stepIdx) {
        const dom = globalThis.AmmonlyDom;
        const stepEl = document.getElementById(`step-status-${stepIdx}`);
        if (stepEl) {
            const icon = stepEl.querySelector(".creation-step-icon");
            const badge = stepEl.querySelector(".status-badge");
            if (icon) {
                icon.className = "creation-step-icon completed";
                dom.setChildren(icon, [dom.icon("bi bi-check-lg text-white")]);
            }
            if (badge) {
                badge.className = "badge bg-success-subtle text-success small status-badge";
                badge.textContent = __t("Completed");
            }
        }
    }

    function initModalProgressDisplay(activeSection, successSection, errorSection, modalEl) {
        activeSection?.classList.remove("d-none");
        successSection?.classList.add("d-none");
        errorSection?.classList.add("d-none");
        resetCreationSteps();

        if (globalThis.bootstrap?.Modal) {
            const modalInstance = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl);
            modalInstance.show();
        }
    }

    function createProgressTracker(progressBar, progressPercent, currentAction) {
        return (pct, actionText, stepIdx) => {
            if (progressBar) {
                progressBar.style.width = `${pct}%`;
                progressBar.setAttribute("aria-valuenow", pct.toString());
            }
            if (progressPercent) {
                progressPercent.textContent = `${pct}%`;
            }
            if (currentAction) {
                currentAction.textContent = actionText;
            }
            if (stepIdx > 0) {
                setStepActive(stepIdx);
            }
        };
    }

    function buildModuleCreationPayload() {
        const s = state();
        const visibleCols = [];
        document.querySelectorAll(".filter-col-chk:checked").forEach((c) => {
            visibleCols.push(c.value);
        });

        const sortFieldSelect = document.getElementById("filter-sort-field-select");
        const sortOrderSelect = document.getElementById("filter-sort-order-select");

        return {
            basic: {
                name: s?.basic.name,
                label: s?.basic.label,
                route_url: s?.basic.routeUrl,
                table_name: s?.basic.tableName,
                table_alias: (s?.basic.name || "mod").slice(0, 3),
                icon_class: s?.basic.iconClass,
                type: s?.basic.type,
                description: s?.basic.description,
                supported_views: s?.basic.supportedViews,
                default_view: s?.basic.defaultView,
                create_presentation_mode: s?.basic.createPresentationMode,
                special_access: 1
            },
            sections: s?.sections || [],
            fields: s?.fields || [],
            filters: [
                {
                    name: __t("All records"),
                    is_default: true,
                    visible_fields: visibleCols.length > 0 ? visibleCols : ["name"],
                    default_sort: sortFieldSelect ? sortFieldSelect.value : "id",
                    default_order: sortOrderSelect ? sortOrderSelect.value : "DESC"
                }
            ],
            relations: s?.relations || []
        };
    }

    function handleModuleCreationSuccess(result, activeSection, successSection, progressBar) {
        if (progressBar) {
            progressBar.classList.remove("bg-primary");
            progressBar.classList.add("bg-success");
        }

        activeSection?.classList.add("d-none");
        successSection?.classList.remove("d-none");

        const s = state();
        const modData = result.data || {};
        const p = root.AmmonlyModuleBuilderPreview;
        p?.setText("created-module-label", modData.label || s?.basic.label);
        p?.setText("created-module-name", modData.name || s?.basic.name);
        p?.setText("created-module-table", modData.table_name || s?.basic.tableName);
        p?.setText("created-module-route", modData.route_url || s?.basic.routeUrl);

        const btnGo = document.getElementById("btn-go-to-new-module");
        if (btnGo) {
            btnGo.href = modData.route_url || s?.basic.routeUrl;
        }
    }

    function handleModuleCreationError(err, activeSection, errorSection, progressBar) {
        if (progressBar) {
            progressBar.classList.remove("bg-primary");
            progressBar.classList.add("bg-danger");
        }
        activeSection?.classList.add("d-none");
        errorSection?.classList.remove("d-none");

        const errMsg = document.getElementById("creation-error-message");
        if (errMsg) {
            let msg = err.message || __t("An unexpected error occurred while creating the module.");
            const extraDetails = err.data?.data?.details || err.data?.details;
            if (extraDetails) {
                msg += " " + extraDetails;
            }
            errMsg.textContent = msg;
        }
    }

    async function executeModuleCreation() {
        const modalEl = document.getElementById("module-creation-modal");
        if (!modalEl) {
            notifyToast("danger", __t("Error: progress modal window missing."));
            return;
        }

        const progressBar = document.getElementById("creation-progress-bar");
        const progressPercent = document.getElementById("creation-progress-percent");
        const currentAction = document.getElementById("creation-current-action");
        const activeSection = document.getElementById("creation-active-section");
        const successSection = document.getElementById("creation-success-section");
        const errorSection = document.getElementById("creation-error-section");

        initModalProgressDisplay(activeSection, successSection, errorSection, modalEl);
        const updateProgress = createProgressTracker(progressBar, progressPercent, currentAction);

        try {
            const s = state();
            updateProgress(15, __t("Step 1/5: Validating module definition and parameters..."), 1);
            await sleep(250);

            const isEdit = s?.mode === "edit" && Boolean(s?.moduleId);
            const step2Text = isEdit
                ? __t("Step 2/5: Synchronizing physical SQL table columns...")
                : __t("Step 2/5: Generating physical database table (SQL DDL)...");
            updateProgress(35, step2Text, 2);
            setStepCompleted(1);
            await sleep(250);

            const step3Text = isEdit
                ? __t("Step 3/5: Updating module, section, and UiType field metadata...")
                : __t("Step 3/5: Registering module, sections, and UiType fields...");
            updateProgress(60, step3Text, 3);
            setStepCompleted(2);

            const payload = buildModuleCreationPayload();
            const sm = stateModule();
            const endpoint = isEdit
                ? `/api/v1/system/module-builder/update/${encodeURIComponent(String(s.moduleId))}`
                : "/api/v1/system/module-builder/create";
            const method = isEdit ? "PUT" : "POST";
            const apiPromise = sm?.apiRequest(endpoint, method, payload);

            const step4Text = isEdit
                ? __t("Step 4/5: Synchronizing module relations and filters...")
                : __t("Step 4/5: Configuring permissions and menu registration...");
            updateProgress(80, step4Text, 4);
            setStepCompleted(3);

            const result = await apiPromise;

            updateProgress(100, __t("Step 5/5: Finalizing and refreshing system engine..."), 5);
            setStepCompleted(4);
            setStepCompleted(5);

            await sleep(400);
            handleModuleCreationSuccess(result, activeSection, successSection, progressBar);
        } catch (err) {
            handleModuleCreationError(err, activeSection, errorSection, progressBar);
        }
    }

    root.AmmonlyModuleBuilderExecutor = {
        initModalProgressDisplay,
        executeModuleCreation
    };
})(globalThis);
