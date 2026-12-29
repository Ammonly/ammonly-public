/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file keyboard-modal-ui.js
 * @description View coordinator for the keyboard shortcuts modal dialog and interactive recorder.
 * @module Shared/KeyboardModalUI
 */

(function (root, factory) {
    if (typeof module === "object" && module.exports) {
        if (!globalThis.AmmonlyUtils) require("./AmmonlyUtils.js");
        if (!globalThis.AmmonlyHtmlSanitizer) require("./safe-html-sanitizer.js");
        if (!globalThis.AmmonlyDom) require("./AmmonlyDom.js");
        module.exports = factory(require("./keyboard-validator.js"), require("./keyboard-manager.js"));
    } else {
        root.AmmonlyKeyboardModalUI = factory(root.AmmonlyKeyboardValidator, root.AmmonlyKeyboardManager);
    }
})(typeof globalThis !== "undefined" ? globalThis : this, function (Validator, Manager) {
    "use strict";
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (s) => globalThis.AmmonlyUtils.escapeHtml(s);

    function handleModalRecordingKey(ui, event) {
        event.preventDefault();
        event.stopPropagation();

        if (event.key === "Escape") {
            ui.cancelRecording();
            return;
        }

        const chord = Validator.eventToChord(event);
        if (!chord) return;

        const existing = Manager.getAllActiveChordsMap();
        const validation = Validator.validate(ui.recordingActionId, chord, existing);
        ui.renderFeedback(validation);

        const btnSave = document.getElementById("btn-shortcut-save-recorded");
        if (!btnSave) return;
        if (validation.valid) {
            btnSave.dataset.pendingChord = validation.chord;
            btnSave.classList.remove("disabled");
        } else {
            delete btnSave.dataset.pendingChord;
            btnSave.classList.add("disabled");
        }
    }

    function renderModalFeedback(validation) {
        const preview = document.getElementById("shortcut-recorder-preview");
        const feedback = document.getElementById("shortcut-recorder-feedback");
        if (!preview || !feedback) return;

        const kbdHtml = validation.chord
            ? validation.chord.split("+").map((k) => `<kbd class="shortcut-kbd">${escapeHtml(k)}</kbd>`).join(" + ")
            : escapeHtml(__t("None"));

        globalThis.AmmonlyDom.setSanitizedHtml(
            preview,
            `<span class="me-2 text-secondary small">${escapeHtml(__t("Detected:"))}</span>${kbdHtml}`
        );

        let feedbackHtml;
        if (!validation.valid) {
            feedbackHtml = `
                <div class="alert alert-danger py-1 px-2 small mb-0 d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle-fill fs-5" aria-hidden="true"></i>
                    <span>${escapeHtml(validation.error)}</span>
                </div>`;
        } else if (validation.warning) {
            feedbackHtml = `
                <div class="alert alert-warning py-1 px-2 small mb-0 d-flex align-items-center gap-2">
                    <i class="bi bi-info-circle-fill fs-5" aria-hidden="true"></i>
                    <span>${escapeHtml(validation.warning)}</span>
                </div>`;
        } else {
            feedbackHtml = `
                <div class="alert alert-success py-1 px-2 small mb-0 d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill fs-5" aria-hidden="true"></i>
                    <span>${escapeHtml(__t('Combination is valid and unique. Click "Save shortcut".'))}</span>
                </div>`;
        }
        globalThis.AmmonlyDom.setSanitizedHtml(feedback, feedbackHtml);
    }

    function actionMatchesFilter(action, q) {
        if (!q) return true;
        return __t(action.name).toLowerCase().includes(q)
            || __t(action.description).toLowerCase().includes(q)
            || action.name.toLowerCase().includes(q);
    }

    function renderShortcutsTable(ui, filterQuery) {
        const tbody = document.getElementById("shortcuts-table-tbody");
        if (!tbody) return;

        const q = (filterQuery || "").toLowerCase().trim();
        const rows = [];

        for (const action of Manager.actions.values()) {
            if (!actionMatchesFilter(action, q)) {
                continue;
            }
            const activeChord = Manager.getActiveChord(action.id);
            const isCustom = Boolean(action.customChord && action.customChord !== action.defaultChord);
            const isRecording = ui.recordingActionId === action.id;
            rows.push(ui.buildRowHtml(action, activeChord, isCustom, isRecording));
        }

        globalThis.AmmonlyDom.setSanitizedHtml(tbody, rows.join(""));
        ui.bindRowEvents();
    }

    function buildActionRowHtml(action, activeChord, isCustom, isRecording) {
        const safeName = escapeHtml(__t(action.name));
        const safeDesc = escapeHtml(__t(action.description));
        const safeActId = escapeHtml(action.id);
        const kbdHtml = String(activeChord || "")
            .split("+")
            .map((k) => `<kbd class="shortcut-kbd">${escapeHtml(k)}</kbd>`)
            .join(" + ");

        const customBadgeHtml = isCustom
            ? `<span class="badge bg-azure-lt ms-2 small">${escapeHtml(__t("Customized"))}</span>`
            : "";

        if (isRecording) {
            return `
            <tr class="table-primary" data-action-id="${safeActId}">
                <td colspan="2" class="p-3">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <div>
                            <strong>${safeName}</strong>
                            <span class="badge bg-warning text-dark ms-2">${escapeHtml(__t("Recording..."))}</span>
                        </div>
                        <div>
                            <button type="button" class="btn btn-sm btn-ghost-secondary"
                                    id="btn-shortcut-cancel-rec">${escapeHtml(__t("Cancel (Esc)"))}</button>
                            <button type="button" class="btn btn-sm btn-primary disabled"
                                    id="btn-shortcut-save-recorded">${escapeHtml(__t("Save shortcut"))}</button>
                        </div>
                    </div>
                    <div class="p-2 border rounded bg-body text-center mb-2" id="shortcut-recorder-preview">
                        <span class="text-secondary small">
                            ${escapeHtml(__t("Press a new key combination on your keyboard..."))}
                        </span>
                    </div>
                    <div id="shortcut-recorder-feedback"></div>
                </td>
            </tr>`;
        }

        const resetBtnHtml = isCustom ? `
            <button type="button"
                    class="btn btn-sm btn-icon btn-ghost-secondary btn-reset-shortcut shortcut-reset-btn"
                    data-action-id="${safeActId}"
                    title="${escapeHtml(__t("Restore default"))}"
                    aria-label="${escapeHtml(__t("Restore default:"))} ${safeName}">
                <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
            </button>` : "";

        return `
        <tr data-action-id="${safeActId}">
            <td class="align-middle">
                <div class="fw-bold text-body">${safeName} ${customBadgeHtml}</div>
                <div class="text-secondary small">${safeDesc}</div>
            </td>
            <td class="align-middle text-end text-nowrap">
                <div class="shortcut-interactive-wrapper d-inline-flex align-items-center gap-1">
                    <span class="shortcut-keys">${kbdHtml}</span>
                    <button type="button"
                            class="btn btn-sm btn-icon btn-ghost-secondary btn-edit-shortcut shortcut-edit-btn"
                            data-action-id="${safeActId}"
                            title="${escapeHtml(__t("Edit shortcut"))}"
                            aria-label="${escapeHtml(__t("Edit shortcut:"))} ${safeName}">
                        <i class="bi bi-pencil" aria-hidden="true"></i>
                    </button>
                    ${resetBtnHtml}
                </div>
            </td>
        </tr>`;
    }

    function bindModalRowEvents(ui) {
        document.querySelectorAll(".btn-edit-shortcut").forEach((btn) => {
            btn.addEventListener("click", () => ui.startRecording(btn.dataset.actionId));
        });

        document.querySelectorAll(".btn-reset-shortcut").forEach((btn) => {
            btn.addEventListener("click", () => {
                Manager.resetShortcut(btn.dataset.actionId);
                ui.renderTable();
            });
        });

        document.getElementById("btn-shortcut-cancel-rec")?.addEventListener("click", () => {
            ui.cancelRecording();
        });

        document.getElementById("btn-shortcut-save-recorded")?.addEventListener("click", (e) => {
            const chord = e.currentTarget.dataset.pendingChord;
            if (chord && ui.recordingActionId) {
                Manager.setShortcut(ui.recordingActionId, chord);
                ui.recordingActionId = null;
                Manager.setRecordingHandler(null);
                ui.renderTable();
            }
        });
    }

    class KeyboardModalUI {
        constructor() {
            this.modalEl = null;
            this.recordingActionId = null;
        }

        init() {
            this.modalEl = document.getElementById("modal-keyboard-shortcuts");
            if (!this.modalEl) return;

            this.modalEl.addEventListener("show.bs.modal", () => this.renderTable());
            this.modalEl.addEventListener("hidden.bs.modal", () => this.cancelRecording());

            document.getElementById("btn-shortcuts-reset-all")?.addEventListener("click", () => {
                Manager.resetAll();
                this.renderTable();
            });

            const singleToggle = document.getElementById("shortcuts-toggle-single-key");
            if (singleToggle) {
                singleToggle.checked = Manager.isSingleKeyEnabled;
                singleToggle.addEventListener("change", (e) => Manager.setSingleKeyEnabled(e.target.checked));
            }

            document.getElementById("shortcuts-search-filter")
                ?.addEventListener("input", (e) => this.renderTable(e.target.value));
        }

        startRecording(actionId) {
            this.recordingActionId = actionId;
            Manager.setRecordingHandler((e) => this.handleRecordingKey(e));
            this.renderTable();
        }

        cancelRecording() {
            this.recordingActionId = null;
            Manager.setRecordingHandler(null);
            this.renderTable();
        }

        handleRecordingKey(event) {
            handleModalRecordingKey(this, event);
        }

        renderFeedback(validation) {
            renderModalFeedback(validation);
        }

        renderTable(filterQuery = "") {
            renderShortcutsTable(this, filterQuery);
        }

        buildRowHtml(action, activeChord, isCustom, isRecording) {
            return buildActionRowHtml(action, activeChord, isCustom, isRecording);
        }

        bindRowEvents() {
            bindModalRowEvents(this);
        }
    }

    const instance = new KeyboardModalUI();
    if (typeof document !== "undefined") {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", () => instance.init());
        } else {
            instance.init();
        }
    }

    return instance;
});
