/**
 * Module Builder Fields, UiTypes & Smart Paste Controller
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";
(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function state() {
        return root.AmmonlyModuleBuilderState?.STATE;
    }
    function stateModule() {
        return root.AmmonlyModuleBuilderState;
    }
    function hasFieldKey(stateObj, key) {
        return Boolean(stateObj?.fields.some((f) => f.name === key));
    }
    function selectUiType(uitype, autoDetected = false) {
        const tile = document.querySelector(`.uitype-tile[data-uitype="${uitype}"]`);
        if (!tile) {
            return;
        }
        document.querySelectorAll(".uitype-tile").forEach((t) => t.classList.remove("active"));
        tile.classList.add("active");
        stateModule()?.setSelectedUiType(uitype);
        const tabPane = tile.closest(".tab-pane");
        if (tabPane?.id) {
            const tabBtn = document.querySelector(`button[data-bs-target="#${tabPane.id}"]`);
            if (tabBtn && globalThis.bootstrap?.Tab) {
                globalThis.bootstrap.Tab.getOrCreateInstance(tabBtn).show();
            }
        }
        const titleEl = tile.querySelector(".uitype-tile-title");
        const typeName = titleEl ? titleEl.textContent.trim() : uitype;

        const badge = document.getElementById("selected-uitype-badge");
        if (badge) {
            badge.textContent = typeName;
        }

        const autoBadge = document.getElementById("auto-detected-type-badge");
        const autoName = document.getElementById("auto-detected-type-name");
        if (autoBadge && autoName) {
            if (autoDetected) {
                autoName.textContent = typeName;
                autoBadge.classList.remove("d-none");
            } else {
                autoBadge.classList.add("d-none");
            }
        }
    }

    function detectUiTypeFromLabel(label) {
        if (!label) {
            return null;
        }
        const autoMap = stateModule()?.UITYPE_AUTO_MAP || [];
        for (const item of autoMap) {
            if (item.regex.test(label)) {
                return item.uitype;
            }
        }
        return null;
    }

    function removeFieldByName(key) {
        const s = state();
        if (!s) {
            return;
        }
        const idx = s.fields.findIndex((f) => f.name === key && !f.isCoreField);
        if (idx !== -1) {
            s.fields.splice(idx, 1);
            renderFieldsTable();
        }
    }

    function generateUniqueFieldName(baseKey) {
        const s = state();
        let finalKey = baseKey;
        let counter = 2;
        const isNameTaken = (name) => s ? s.fields.some((f) => f.name === name) : false;
        while (isNameTaken(finalKey)) {
            finalKey = `${baseKey}_${counter}`;
            counter++;
        }
        return finalKey;
    }

    function parseSmartPasteField(line, selectedSec, isMandatory) {
        const sm = stateModule();
        const trimmed = line.trim();
        if (!trimmed) {
            return null;
        }

        let label = trimmed;
        let uitype = "string_input";

        const parenMatch = trimmed.match(/^([^(]+)\(([^)]+)\)$/);
        if (parenMatch) {
            label = parenMatch[1].trim();
            uitype = "single_select";
        } else {
            const detected = detectUiTypeFromLabel(label);
            if (detected) {
                uitype = detected;
            }
        }

        const key = sm ? sm.slugify(label) : label;
        if (!key) {
            return null;
        }

        const finalKey = generateUniqueFieldName(key);
        const s = state();

        return {
            id: null,
            name: finalKey,
            label: label,
            uitype: uitype,
            columnName: finalKey,
            sectionName: selectedSec,
            isMandatory: isMandatory,
            isUnique: false,
            isFilterable: true,
            isSortable: true,
            sortOrder: ((s ? s.fields.length : 0) + 1) * 10,
            isCoreField: false
        };
    }

    function renderFieldsTable() {
        const s = state();
        const sm = stateModule();
        const tbody = document.getElementById("fields-list-body");
        const countBadge = document.getElementById("fields-count-badge");
        const mainDisplay = document.getElementById("main-field-label-display");

        if (mainDisplay && s && s.fields.length > 0 && s.fields[0].isCoreField) {
            mainDisplay.textContent = s.fields[0].label;
        }

        if (countBadge && s) {
            countBadge.textContent = s.fields.length.toString();
        }

        if (!tbody || !s) {
            return;
        }

        clearDomNode(tbody);
        const customFields = s.fields.filter((f) => !f.isCoreField);

        if (customFields.length === 0) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="6" class="text-center text-secondary py-3 small">
                        ${__t("No additional fields. Use the quick bar or the form on the left to add fields.")}
                    </td>
                </tr>
            `;
            return;
        }

        const escapeHtml = (v) => (sm?.escapeHtml || globalThis.AmmonlyUtils?.escapeHtml)?.(v)
            ?? String(v ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
                .replaceAll(">", "&gt;").replaceAll('"', "&quot;");
        customFields.forEach((fld, idx) => {
            const tr = document.createElement("tr");
            const mandBadgeHtml = fld.isMandatory
                ? '<span class="badge bg-danger-subtle text-danger">' + __t("Yes") + '</span>'
                : '<span class="text-muted">' + __t("No") + '</span>';

            tr.innerHTML = `
                <td class="py-2 text-center text-secondary">${Number(idx + 1)}</td>
                <td class="py-2 fw-semibold text-body">${escapeHtml(fld.label)}</td>
                <td class="py-2 font-monospace text-secondary small">${escapeHtml(fld.name)}</td>
                <td class="py-2">
                    <span class="badge bg-primary-subtle text-primary">${escapeHtml(fld.uitype)}</span>
                </td>
                <td class="py-2 text-center">${mandBadgeHtml}</td>
                <td class="py-2 text-end">
                    <button type="button" class="btn btn-sm btn-outline-danger btn-icon btn-del-fld"
                            data-name="${escapeHtml(fld.name)}"
                            aria-label="${__t("Delete field")}" title="${__t("Delete field")}">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                    </button>
                </td>
            `;
            tbody.appendChild(tr);
        });

        tbody.querySelectorAll(".btn-del-fld").forEach((btn) => {
            btn.addEventListener("click", () => {
                removeFieldByName(btn.dataset.name);
            });
        });
    }

    function openSmartPasteModal(modalEl, secSelect, textarea, s) {
        if (secSelect && s) {
            clearDomNode(secSelect);
            s.sections.forEach((sec) => {
                const opt = document.createElement("option");
                opt.value = sec.name;
                opt.textContent = sec.label;
                secSelect.appendChild(opt);
            });
        }
        if (globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
        if (textarea) {
            textarea.value = "";
            globalThis.setTimeout(() => textarea.focus(), 300);
        }
    }

    function notifyFieldsWarning(message) {
        (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.("warning", message);
    }

    function executeSmartPaste(modalEl, textarea, secSelect, chkMandatory, s) {
        const text = textarea.value;
        if (!text.trim()) {
            notifyFieldsWarning(__t("Paste or enter at least one line with a field name."));
            return;
        }

        const defaultSec = s?.sections[0]?.name || "general_info";
        const selectedSec = secSelect ? secSelect.value : defaultSec;
        const isMandatory = Boolean(chkMandatory?.checked);

        text.split(/\r?\n/).forEach((line) => {
            const parsed = parseSmartPasteField(line, selectedSec, isMandatory);
            if (parsed && s) {
                s.fields.push(parsed);
            }
        });

        renderFieldsTable();
        if (modalEl && globalThis.bootstrap?.Modal) {
            globalThis.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        }
    }

    function bindSmartPasteEvents() {
        const s = state();
        const btnOpen = document.getElementById("btn-open-smart-paste");
        const btnExecute = document.getElementById("btn-execute-smart-paste");
        const modalEl = document.getElementById("modal-smart-paste");
        const textarea = document.getElementById("smart-paste-input");
        const secSelect = document.getElementById("smart-paste-section-select");
        const chkMandatory = document.getElementById("smart-paste-mandatory-chk");

        if (btnOpen && modalEl) {
            btnOpen.addEventListener("click", () => openSmartPasteModal(modalEl, secSelect, textarea, s));
        }
        if (btnExecute && textarea) {
            btnExecute.addEventListener("click", () => {
                executeSmartPaste(modalEl, textarea, secSelect, chkMandatory, s);
            });
        }
    }

    function buildCustomField(key, label, uitype, secName, isMandatory, s) {
        return {
            id: null, name: key, label, uitype, columnName: key, sectionName: secName,
            isMandatory, isUnique: false, isFilterable: true, isSortable: true,
            sortOrder: (s.fields.length + 1) * 10, isCoreField: false
        };
    }

    function handleFieldLabelInput(labelInput, keyInput, sm) {
        keyInput.value = sm ? sm.slugify(labelInput.value) : labelInput.value;
        const detected = detectUiTypeFromLabel(labelInput.value.trim());
        if (detected) {
            selectUiType(detected, true);
        } else {
            document.getElementById("auto-detected-type-badge")?.classList.add("d-none");
        }
    }

    function handleSubmitFieldClick(labelInput, keyInput, s, sm) {
        const label = labelInput ? labelInput.value.trim() : "";
        const key = keyInput?.value.trim() || (sm ? sm.slugify(label) : label);
        const secSelect = document.getElementById("fld-section-select");
        const secName = secSelect ? secSelect.value : "general_info";

        if (!label) {
            notifyFieldsWarning(__t("Enter field label."));
            labelInput?.focus();
            return;
        }
        if (hasFieldKey(s, key)) {
            notifyFieldsWarning(__t("A field with this key already exists in this module."));
            return;
        }
        if (s) {
            const curUi = sm ? sm.getSelectedUiType() : "string_input";
            s.fields.push(buildCustomField(key, label, curUi, secName, false, s));
        }

        renderFieldsTable();
        if (labelInput) {
            labelInput.value = "";
        }
        if (keyInput) {
            keyInput.value = "";
        }
        document.getElementById("auto-detected-type-badge")?.classList.add("d-none");
    }

    function handleQuickFieldClick(btn, s, sm) {
        const label = btn.dataset.label || "";
        const uitype = btn.dataset.uitype || "string_input";
        const isMandatory = btn.dataset.mandatory === "1";
        const key = sm ? sm.slugify(label) : label;
        const secName = s?.sections[0]?.name || "general_info";

        if (!s || hasFieldKey(s, key)) {
            return;
        }
        s.fields.push(buildCustomField(key, label, uitype, secName, isMandatory, s));
        renderFieldsTable();
    }

    function bindFieldEvents() {
        const s = state();
        const sm = stateModule();

        document.querySelectorAll(".uitype-tile").forEach((tile) => {
            tile.addEventListener("click", () => selectUiType(tile.dataset.uitype || "string_input", false));
        });

        const labelInput = document.getElementById("fld-label-input");
        const keyInput = document.getElementById("fld-key-input");
        const btnSubmit = document.getElementById("btn-submit-field");

        if (labelInput && keyInput) {
            labelInput.addEventListener("input", () => handleFieldLabelInput(labelInput, keyInput, sm));
            const handleEnter = (e) => {
                if (e.key === "Enter") {
                    e.preventDefault();
                    btnSubmit?.click();
                }
            };
            labelInput.addEventListener("keydown", handleEnter);
            keyInput.addEventListener("keydown", handleEnter);
        }

        btnSubmit?.addEventListener("click", () => handleSubmitFieldClick(labelInput, keyInput, s, sm));
        document.querySelectorAll(".quick-fld-btn").forEach((btn) => {
            btn.addEventListener("click", () => handleQuickFieldClick(btn, s, sm));
        });
    }

    root.AmmonlyModuleBuilderFields = {
        selectUiType,
        detectUiTypeFromLabel,
        removeFieldByName,
        renderFieldsTable,
        bindSmartPasteEvents,
        bindFieldEvents
    };
})(globalThis);
