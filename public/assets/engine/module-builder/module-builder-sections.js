/**
 * Module Builder Form Sections Controller
 *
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

    function hasSectionKey(stateObj, key) {
        return Boolean(stateObj?.sections.some((sec) => sec.name === key));
    }

    function populateFieldSectionDropdown() {
        const s = state();
        const select = document.getElementById("fld-section-select");
        if (!select || !s) {
            return;
        }
        clearDomNode(select);
        s.sections.forEach((sec) => {
            const opt = document.createElement("option");
            opt.value = sec.name;
            opt.textContent = sec.label;
            select.appendChild(opt);
        });
    }

    function renderSectionsTable() {
        const s = state();
        const sm = stateModule();
        const tbody = document.getElementById("sections-list-body");
        if (!tbody || !s) {
            return;
        }

        const escapeHtml = (v) => (sm?.escapeHtml || globalThis.AmmonlyUtils?.escapeHtml)?.(v)
            ?? String(v ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
                .replaceAll(">", "&gt;").replaceAll('"', "&quot;");

        clearDomNode(tbody);
        s.sections.forEach((sec, idx) => {
            const tr = document.createElement("tr");
            const iconCls = sec.iconClass || "bi bi-folder2";
            const safeLabel = escapeHtml(sec.label);
            const safeName = escapeHtml(sec.name);
            const safeIcon = escapeHtml(iconCls);
            const badgeClass = sec.isDefault ? "bg-primary-subtle text-primary" : "bg-secondary-subtle text-secondary";
            const badgeText = sec.isDefault ? __t("Primary default") : __t("Custom");
            const delBtnHtml = sec.isDefault
                ? '<span class="text-muted small">-</span>'
                : `<button type="button" class="btn btn-sm btn-outline-danger btn-icon btn-del-sec"
                           data-index="${idx}" aria-label="${__t("Delete section")}" title="${__t("Delete section")}">
                       <i class="bi bi-trash" aria-hidden="true"></i>
                   </button>`;

            tr.innerHTML = `
                <td class="py-2 text-center text-secondary">${Number(idx + 1)}</td>
                <td class="py-2 fw-semibold text-body">${safeLabel}</td>
                <td class="py-2 font-monospace text-secondary small">${safeName}</td>
                <td class="py-2"><i class="${safeIcon} text-primary" aria-hidden="true"></i></td>
                <td class="py-2 text-center">
                    <span class="badge ${badgeClass} small">
                        ${escapeHtml(badgeText)}
                    </span>
                </td>
                <td class="py-2 text-end">
                    ${delBtnHtml}
                </td>
            `;
            tbody.appendChild(tr);
        });

        tbody.querySelectorAll(".btn-del-sec").forEach((btn) => {
            btn.addEventListener("click", () => {
                const idx = Number.parseInt(btn.dataset.index, 10);
                if (!Number.isNaN(idx)) {
                    s.sections.splice(idx, 1);
                    renderSectionsTable();
                    populateFieldSectionDropdown();
                }
            });
        });
    }

    function buildCustomSection(key, label, icon, s) {
        return {
            id: null,
            name: key,
            label: label,
            columnsCount: 2,
            sortOrder: (s.sections.length + 1) * 10,
            isCollapsible: false,
            isCollapsedDefault: false,
            isDefault: false,
            iconClass: icon
        };
    }

    function resetSectionForm(formCard, secLabelInput, secKeyInput) {
        formCard?.classList.add("d-none");
        if (secLabelInput) {
            secLabelInput.value = "";
        }
        if (secKeyInput) {
            secKeyInput.value = "";
        }
    }

    function handleSaveSectionClick(secLabelInput, secKeyInput, secIconSelect, formCard, s) {
        const label = secLabelInput ? secLabelInput.value.trim() : "";
        const key = secKeyInput ? secKeyInput.value.trim() : "";
        const icon = secIconSelect ? secIconSelect.value : "bi bi-folder2";

        if (!label || !key) {
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                "warning",
                __t("Enter section label and technical key.")
            );
            return;
        }
        if (hasSectionKey(s, key)) {
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(
                "warning",
                __t("A section with this technical key already exists.")
            );
            return;
        }
        if (s) {
            s.sections.push(buildCustomSection(key, label, icon, s));
        }

        renderSectionsTable();
        populateFieldSectionDropdown();
        resetSectionForm(formCard, secLabelInput, secKeyInput);
    }

    function handleQuickSectionClick(btn, s) {
        const key = btn.dataset.name || "";
        const label = btn.dataset.label || "";
        const icon = btn.dataset.icon || "bi bi-folder2";

        if (!s || hasSectionKey(s, key)) {
            return;
        }

        s.sections.push(buildCustomSection(key, label, icon, s));
        renderSectionsTable();
        populateFieldSectionDropdown();
    }

    function bindSectionEvents() {
        const s = state();
        const sm = stateModule();
        const btnAdd = document.getElementById("btn-add-section");
        const formCard = document.getElementById("section-form-card");
        const btnSave = document.getElementById("btn-save-section");
        const btnCancel = document.getElementById("btn-cancel-section");
        const secLabelInput = document.getElementById("new-sec-label");
        const secKeyInput = document.getElementById("new-sec-key");
        const secIconSelect = document.getElementById("new-sec-icon");

        if (btnAdd && formCard) {
            btnAdd.addEventListener("click", () => {
                formCard.classList.remove("d-none");
                secLabelInput?.focus();
            });
        }

        if (btnCancel && formCard) {
            btnCancel.addEventListener("click", () => resetSectionForm(formCard, secLabelInput, secKeyInput));
        }

        if (secLabelInput && secKeyInput) {
            secLabelInput.addEventListener("input", () => {
                secKeyInput.value = sm ? sm.slugify(secLabelInput.value) : secLabelInput.value;
            });
        }

        btnSave?.addEventListener("click", () => {
            handleSaveSectionClick(secLabelInput, secKeyInput, secIconSelect, formCard, s);
        });

        document.querySelectorAll(".quick-sec-btn").forEach((btn) => {
            btn.addEventListener("click", () => handleQuickSectionClick(btn, s));
        });
    }

    root.AmmonlyModuleBuilderSections = {
        populateFieldSectionDropdown,
        renderSectionsTable,
        bindSectionEvents
    };
})(globalThis);
