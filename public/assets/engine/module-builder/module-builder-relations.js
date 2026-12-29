/**
 * Module Builder Filters & Relations Controller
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

    function bindFilterEvents() {
        const btnAll = document.getElementById("btn-select-all-columns");
        btnAll?.addEventListener("click", () => {
            document.querySelectorAll(".filter-col-chk").forEach((c) => {
                c.checked = true;
            });
        });
    }

    function populateFilterColumns() {
        const dom = globalThis.AmmonlyDom;
        const s = state();
        const container = document.getElementById("filter-columns-checkboxes");
        const sortSelect = document.getElementById("filter-sort-field-select");

        if (container && s) {
            clearDomNode(container);
            s.fields.forEach((fld, idx) => {
                const chkId = `chk-col-${idx}`;
                const colDiv = dom.el("div", "col-md-6", [
                    dom.el("div", "form-check", [
                        dom.el("input", {
                            type: "checkbox",
                            className: "form-check-input filter-col-chk",
                            id: chkId,
                            value: String(fld.name ?? ""),
                            checked: idx < 4,
                        }),
                        dom.el("label", { className: "form-check-label small", for: chkId }, [
                            `${String(fld.label ?? "")} `,
                            dom.el("span", "text-muted font-monospace", [`(${String(fld.name ?? "")})`]),
                        ]),
                    ]),
                ]);
                container.appendChild(colDiv);
            });
        }

        if (sortSelect && s) {
            const opts = [
                dom.el("option", { value: "id", selected: true }, [__t("ID (Default identifier)")]),
                ...s.fields.map((fld) => dom.el("option", { value: String(fld.name ?? "") }, [
                    `${fld.label} (${fld.name})`,
                ])),
            ];
            dom.setChildren(sortSelect, opts);
        }
    }

    function handleSmartRelChange(chk) {
        const s = state();
        if (!s) {
            return;
        }
        const targetMod = chk.dataset.targetModule;
        const label = chk.dataset.label || targetMod;
        const card = chk.closest(".smart-rel-card");

        if (chk.checked) {
            card?.classList.add("active");
            if (!s.relations.some((r) => r.targetModule === targetMod)) {
                s.relations.push({
                    id: null,
                    targetModule: targetMod,
                    relationType: "1_M",
                    label: label
                });
            }
        } else {
            card?.classList.remove("active");
            const idx = s.relations.findIndex((r) => r.targetModule === targetMod);
            if (idx !== -1) {
                s.relations.splice(idx, 1);
            }
        }
        renderRelationsTable();
    }

    function bindSmartRelationsEvents() {
        document.querySelectorAll(".smart-rel-switch").forEach((chk) => {
            chk.addEventListener("change", () => handleSmartRelChange(chk));
        });
    }

    function renderRelationsTable() {
        const s = state();
        const tbody = document.getElementById("relations-list-body");
        if (!tbody || !s) {
            return;
        }

        const dom = globalThis.AmmonlyDom;
        clearDomNode(tbody);
        if (s.relations.length === 0) {
            dom.emptyState(tbody, {
                colSpan: 4,
                message: __t("No relations. This module will not be linked by 1:M or M:M relations."),
                className: "text-center text-secondary py-3 small",
            });
        } else {
            s.relations.forEach((rel, idx) => {
                const tr = document.createElement("tr");
                const delBtn = dom.el("button", {
                    type: "button",
                    className: "btn btn-sm btn-outline-danger btn-icon btn-del-rel",
                    dataset: { index: String(idx) },
                    "aria-label": __t("Delete relation"),
                    title: __t("Delete relation"),
                    onClick: () => {
                        s.relations.splice(idx, 1);
                        renderRelationsTable();
                    },
                }, [dom.icon("bi bi-trash")]);
                dom.setChildren(tr, [
                    dom.el("td", "py-2 text-center text-secondary", [String(Number(idx + 1))]),
                    dom.el("td", "py-2 fw-semibold text-body", [String(rel.label ?? "")]),
                    dom.el("td", "py-2 font-monospace text-secondary small", [String(rel.targetModule ?? "")]),
                    dom.el("td", "py-2 text-end", [delBtn]),
                ]);
                tbody.appendChild(tr);
            });
        }

        document.querySelectorAll(".smart-rel-switch").forEach((chk) => {
            const isPresent = s.relations.some((r) => r.targetModule === chk.dataset.targetModule);
            chk.checked = isPresent;
            const card = chk.closest(".smart-rel-card");
            if (card) {
                if (isPresent) {
                    card.classList.add("active");
                } else {
                    card.classList.remove("active");
                }
            }
        });
    }

    function handleAddRelationClick() {
        const s = state();
        const modSelect = document.getElementById("rel-target-module-select");
        const typeSelect = document.getElementById("rel-type-select");
        const labelInput = document.getElementById("rel-label-input");

        const targetMod = modSelect ? modSelect.value : "";
        const relType = typeSelect ? typeSelect.value : "1_M";
        const relLabel = labelInput ? labelInput.value.trim() : "";

        if (!targetMod) {
            (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.("warning", __t("Select related module."));
            return;
        }

        if (s) {
            s.relations.push({
                id: null,
                targetModule: targetMod,
                relationType: relType,
                label: relLabel || targetMod
            });
        }

        renderRelationsTable();
        if (labelInput) {
            labelInput.value = "";
        }
    }

    function bindRelationEvents() {
        document.getElementById("btn-add-relation")?.addEventListener("click", handleAddRelationClick);
    }

    root.AmmonlyModuleBuilderRelations = {
        bindFilterEvents,
        populateFilterColumns,
        bindRelationEvents,
        bindSmartRelationsEvents,
        renderRelationsTable
    };
})(globalThis);
