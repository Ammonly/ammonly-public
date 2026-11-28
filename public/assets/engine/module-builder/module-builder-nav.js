/**
 * Module Builder Stepper & Navigation Controller
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function state() {
        return root.AmmonlyModuleBuilderState?.STATE;
    }

    function getNextStep(current) {
        const s = state();
        if (s?.wizardMode === "express") {
            if (current === 1) {
                return 3;
            }
            if (current === 3) {
                return 6;
            }
            return 6;
        }
        return Math.min(current + 1, s ? s.totalSteps : 6);
    }

    function getPrevStep(current) {
        const s = state();
        if (s?.wizardMode === "express") {
            if (current === 6) {
                return 3;
            }
            if (current === 3) {
                return 1;
            }
            return 1;
        }
        return Math.max(current - 1, 1);
    }

    function showError(message) {
        const alertEl = document.getElementById("builder-error-alert");
        const textEl = document.getElementById("builder-error-text");
        if (alertEl && textEl) {
            textEl.textContent = message;
            alertEl.classList.remove("d-none");
            alertEl.scrollIntoView({ behavior: "smooth", block: "center" });
        }
    }

    function hideError() {
        const alertEl = document.getElementById("builder-error-alert");
        if (alertEl) {
            alertEl.classList.add("d-none");
        }
    }

    function validateStep1() {
        const labelInput = document.getElementById("module-label-input");
        const nameInput = document.getElementById("module-name-input");
        const label = labelInput ? labelInput.value.trim() : "";
        const name = nameInput ? nameInput.value.trim() : "";

        if (!label) {
            showError(__t("Provide a readable module label (e.g. Vehicles)."));
            labelInput?.focus();
            return false;
        }

        if (!name || !/^[a-z0-9_]+$/.test(name)) {
            showError(__t("Technical name (slug) must consist of lowercase letters, digits, and underscores."));
            nameInput?.focus();
            return false;
        }

        root.AmmonlyModuleBuilderBasic?.syncBasicDataFromInputs();
        return true;
    }

    function validateStep2() {
        const s = state();
        if (!s || s.sections.length === 0) {
            showError(__t("You must define at least one form section."));
            return false;
        }
        return true;
    }

    function validateStep3() {
        const s = state();
        if (!s || s.fields.length === 0) {
            showError(__t("Module must have at least a primary field (Name)."));
            return false;
        }
        return true;
    }

    function validateCurrentStep() {
        const s = state();
        switch (s?.currentStep) {
            case 1:
                return validateStep1();
            case 2:
                return validateStep2();
            case 3:
                return validateStep3();
            default:
                return true;
        }
    }

    function updateStepperIndicators(step) {
        const s = state();
        document.querySelectorAll(".stepper-item").forEach((item) => {
            const stepTarget = Number.parseInt(item.dataset.stepTarget, 10);
            item.classList.remove("active", "completed");
            if (stepTarget === step) {
                item.classList.add("active");
            } else if (stepTarget < step) {
                item.classList.add("completed");
            }
        });

        const stepIndicator = document.getElementById("stepper-step-indicator");
        if (stepIndicator && s) {
            if (s.wizardMode === "express") {
                const map = {
                    1: __t("Step 1 of 3 (Express: Basic)"),
                    3: __t("Step 2 of 3 (Express: Fields & Columns)"),
                    6: __t("Step 3 of 3 (Express: Summary)")
                };
                stepIndicator.textContent = map[step] || `${__t("Step")} ${step} ${__t("of")} ${s.totalSteps}`;
            } else {
                stepIndicator.textContent = `${__t("Step")} ${step} ${__t("of")} ${s.totalSteps}`;
            }
        }
    }

    function updateStepNavigationButtons(step) {
        const s = state();
        const btnPrev = document.getElementById("btn-prev-step");
        if (btnPrev) {
            btnPrev.disabled = step === 1;
        }

        const btnNext = document.getElementById("btn-next-step");
        const btnSave = document.getElementById("btn-save-module");
        const isLastStep = s ? step === s.totalSteps : step === 6;

        btnNext?.classList.toggle("d-none", isLastStep);
        btnSave?.classList.toggle("d-none", !isLastStep);

        if (isLastStep) {
            root.AmmonlyModuleBuilderPreview?.refreshSummaryStep();
        }
    }

    function goToStep(step) {
        const s = state();
        if (!s || step < 1 || step > s.totalSteps) {
            return;
        }
        s.currentStep = step;

        document.querySelectorAll(".builder-step").forEach((section) => {
            section.classList.remove("active");
        });

        document.getElementById(`step-${step}`)?.classList.add("active");

        updateStepperIndicators(step);
        updateStepNavigationButtons(step);

        if (step === 3) {
            root.AmmonlyModuleBuilderSections?.populateFieldSectionDropdown();
            root.AmmonlyModuleBuilderFields?.renderFieldsTable();
        } else if (step === 4) {
            root.AmmonlyModuleBuilderRelations?.populateFilterColumns();
        }

        globalThis.scrollTo({ top: 0, behavior: "smooth" });
    }

    function handlePrevStepClick() {
        hideError();
        const s = state();
        const prev = getPrevStep(s ? s.currentStep : 1);
        if (s && prev !== s.currentStep) {
            goToStep(prev);
        }
    }

    function handleNextStepClick() {
        hideError();
        if (!validateCurrentStep()) {
            return;
        }
        const s = state();
        const next = getNextStep(s ? s.currentStep : 1);
        if (s && next !== s.currentStep) {
            goToStep(next);
        }
    }

    function handleSaveModuleClick() {
        hideError();
        if (validateCurrentStep()) {
            root.AmmonlyModuleBuilderExecutor?.executeModuleCreation();
        }
    }

    function handleStepperBtnClick(btn) {
        const targetStep = Number.parseInt(btn.dataset.step, 10);
        const s = state();
        if (!s || (s.wizardMode === "express" && [2, 4, 5].includes(targetStep))) {
            return;
        }
        if (targetStep < s.currentStep || (targetStep > s.currentStep && validateCurrentStep())) {
            hideError();
            goToStep(targetStep);
        }
    }

    function dismissCreationModal() {
        const modalEl = document.getElementById("module-creation-modal");
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
        }
    }

    function bindNavigationEvents() {
        document.getElementById("btn-prev-step")?.addEventListener("click", handlePrevStepClick);
        document.getElementById("btn-next-step")?.addEventListener("click", handleNextStepClick);
        document.getElementById("btn-save-module")?.addEventListener("click", handleSaveModuleClick);

        document.querySelectorAll(".stepper-btn").forEach((btn) => {
            btn.addEventListener("click", () => handleStepperBtnClick(btn));
        });

        document.getElementById("btn-dismiss-creation-modal")?.addEventListener("click", dismissCreationModal);
    }

    root.AmmonlyModuleBuilderNav = {
        getNextStep,
        getPrevStep,
        showError,
        hideError,
        validateStep1,
        validateStep2,
        validateStep3,
        validateCurrentStep,
        updateStepperIndicators,
        updateStepNavigationButtons,
        goToStep,
        bindNavigationEvents
    };
})(globalThis);
