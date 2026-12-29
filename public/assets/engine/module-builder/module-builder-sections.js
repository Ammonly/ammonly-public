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
        const dom = globalThis.AmmonlyDom;
        const s = state();
        const tbody = document.getElementById("sections-list-body");
        if (!tbody || !s) {
            return;
        }

        clearDomNode(tbody);
        s.sections.forEach((sec, idx) => {
            const tr = document.createElement("tr");
            const iconCls = sec.iconClass || "bi bi-folder2";
            const badgeClass = sec.isDefault ? "bg-primary-subtle text-primary" : "bg-secondary-subtle text-secondary";
            const badgeText = sec.isDefault ? __t("Primary default") : __t("Custom");
            const delNode = sec.isDefault
                ? dom.el("span", "text-muted small", ["-"])
                : dom.el("button", {
                    type: "button",
                    className: "btn btn-sm btn-outline-danger btn-icon btn-del-sec",
                    dataset: { index: String(idx) },
                    "aria-label": __t("Delete section"),
                    title: __t("Delete section"),
                    onClick: () => {
                        s.sections.splice(idx, 1);
                        renderSectionsTable();
                        populateFieldSectionDropdown();
                    },
                }, [dom.icon("bi bi-trash")]);

            dom.setChildren(tr, [
                dom.el("td", "py-2 text-center text-secondary", [String(Number(idx + 1))]),
                dom.el("td", "py-2 fw-semibold text-body", [String(sec.label ?? "")]),
                dom.el("td", "py-2 font-monospace text-secondary small", [String(sec.name ?? "")]),
                dom.el("td", "py-2", [dom.icon(`${iconCls} text-primary`)]),
                dom.el("td", "py-2 text-center", [dom.el("span", `badge ${badgeClass} small`, [badgeText])]),
                dom.el("td", "py-2 text-end", [delNode]),
            ]);
            tbody.appendChild(tr);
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
