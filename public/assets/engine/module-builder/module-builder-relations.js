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

    const escapeHtml = (v) => (root.AmmonlyModuleBuilderState?.escapeHtml || globalThis.AmmonlyUtils?.escapeHtml)?.(v)
        ?? String(v ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;").replaceAll('"', "&quot;");

    function populateFilterColumns() {
        const s = state();
        const container = document.getElementById("filter-columns-checkboxes");
        const sortSelect = document.getElementById("filter-sort-field-select");

        if (container && s) {
            clearDomNode(container);
            s.fields.forEach((fld, idx) => {
                const colDiv = document.createElement("div");
                colDiv.className = "col-md-6";
                const safeName = escapeHtml(fld.name);
                const safeLabel = escapeHtml(fld.label);
                colDiv.innerHTML = `
                    <div class="form-check">
                        <input class="form-check-input filter-col-chk" type="checkbox"
                               id="chk-col-${idx}" value="${safeName}"
                               ${idx < 4 ? "checked" : ""}>
                        <label class="form-check-label small" for="chk-col-${idx}">
                            ${safeLabel}
                            <span class="text-muted font-monospace">(${safeName})</span>
                        </label>
                    </div>
                `;
                container.appendChild(colDiv);
            });
        }

        if (sortSelect && s) {
            sortSelect.innerHTML = '<option value="id" selected>' + __t("ID (Default identifier)") + '</option>';
            s.fields.forEach((fld) => {
                const opt = document.createElement("option");
                opt.value = fld.name;
                opt.textContent = `${fld.label} (${fld.name})`;
                sortSelect.appendChild(opt);
            });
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

        clearDomNode(tbody);
        if (s.relations.length === 0) {
            tbody.innerHTML = `
                <tr>
                    <td colspan="4" class="text-center text-secondary py-3 small">
                        ${__t("No relations. This module will not be linked by 1:M or M:M relations.")}
                    </td>
                </tr>
            `;
        } else {
            s.relations.forEach((rel, idx) => {
                const tr = document.createElement("tr");
                const safeLabel = escapeHtml(rel.label);
                const safeTarget = escapeHtml(rel.targetModule);
                tr.innerHTML = `
                    <td class="py-2 text-center text-secondary">${Number(idx + 1)}</td>
                    <td class="py-2 fw-semibold text-body">${safeLabel}</td>
                    <td class="py-2 font-monospace text-secondary small">${safeTarget}</td>
                    <td class="py-2 text-end">
                        <button type="button" class="btn btn-sm btn-outline-danger btn-icon btn-del-rel"
                                data-index="${Number(idx)}"
                                aria-label="${__t("Delete relation")}" title="${__t("Delete relation")}">
                            <i class="bi bi-trash" aria-hidden="true"></i>
                        </button>
                    </td>
                `;
                tbody.appendChild(tr);
            });

            tbody.querySelectorAll(".btn-del-rel").forEach((btn) => {
                btn.addEventListener("click", () => {
                    const idx = Number.parseInt(btn.dataset.index, 10);
                    if (!Number.isNaN(idx)) {
                        s.relations.splice(idx, 1);
                        renderRelationsTable();
                    }
                });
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
