/**
 * Module Builder Live Previews & SQL DDL Generator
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

    function setText(id, text) {
        const el = document.getElementById(id);
        if (el) {
            el.textContent = text;
        }
    }

    const escapeHtml = (v) => {
        if (root.AmmonlyModuleBuilderState?.escapeHtml) return root.AmmonlyModuleBuilderState.escapeHtml(v);
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(v);
        const box = { innerHTML: "" };
        globalThis.AmmonlyDom.setChildren(box, [String(v ?? "")]);
        return box.innerHTML;
    };

    function renderLiveFormPreview() {
        const s = state();
        const container = document.getElementById("form-live-preview-container");
        if (!container || !s) {
            return;
        }

        clearDomNode(container);
        s.sections.forEach((sec) => {
            const secCard = document.createElement("div");
            secCard.className = "card border-secondary-subtle shadow-sm mb-3";

            const secFields = s.fields.filter(
                (f) => f.sectionName === sec.name || (!f.sectionName && sec.isDefault)
            );

            let fieldsHtml = '<div class="row g-3">';
            secFields.forEach((f) => {
                const colSizeCls = f.uitype === "text_area" ? "col-12" : "col-md-6";
                const safeLabel = escapeHtml(f.label);
                const mandHtml = f.isMandatory ? '<span class="text-danger">*</span>' : "";
                fieldsHtml += `
                    <div class="${colSizeCls}">
                        <label class="form-label small fw-semibold">
                            ${safeLabel} ${mandHtml}
                        </label>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" placeholder="${safeLabel}" disabled>
                        </div>
                    </div>
                `;
            });
            fieldsHtml += "</div>";

            const safeSecLabel = escapeHtml(sec.label);
            const contentHtml = secFields.length > 0
                ? fieldsHtml
                : '<span class="text-muted small">' + __t("No fields in this section.") + '</span>';

            globalThis.AmmonlyDom.setSanitizedHtml(secCard, `
                <div class="card-header py-2 px-3 bg-body-tertiary border-bottom d-flex align-items-center gap-2">
                    <i class="bi bi-folder2 text-primary" aria-hidden="true"></i>
                    <span class="fw-semibold text-body small">${safeSecLabel}</span>
                </div>
                <div class="card-body p-3">
                    ${contentHtml}
                </div>
            `);
            container.appendChild(secCard);
        });
    }

    function renderGridLivePreview() {
        const s = state();
        const container = document.getElementById("grid-live-preview-container");
        if (!container || !s) {
            return;
        }

        const visibleFields = s.fields.slice(0, 5);
        let theadColsHtml = '<th style="width: 40px;"><input type="checkbox" class="form-check-input" disabled></th>';
        theadColsHtml += '<th style="width: 60px;">#</th>';

        visibleFields.forEach((f) => {
            theadColsHtml += `<th>${escapeHtml(f.label)}</th>`;
        });
        theadColsHtml += '<th>' + __t("Owner") + '</th><th>' + __t("Created") + '</th><th class="text-end">' +
            __t("Actions") + '</th>';

        const sampleRows = [
            { id: 1, name: __t("Sample record A"), owner: "Administrator", date: __t("Today 10:45") },
            { id: 2, name: __t("Second test record"), owner: __t("John Smith"), date: __t("Yesterday 15:20") },
            { id: 3, name: __t("Draft record"), owner: __t("Jane Doe"), date: "2026-09-18" }
        ];

        let tbodyRowsHtml = "";
        sampleRows.forEach((row) => {
            tbodyRowsHtml += `
                <tr>
                    <td><input type="checkbox" class="form-check-input" disabled></td>
                    <td class="text-secondary font-monospace">${row.id}</td>
            `;
            visibleFields.forEach((f, idx) => {
                let valHtml;
                if (idx === 0) {
                    valHtml = `<span class="fw-semibold text-primary">${escapeHtml(row.name)}</span>`;
                } else if (f.uitype === "date_picker") {
                    valHtml = "2026-09-25";
                } else if (f.uitype === "currency") {
                    const curCode = escapeHtml(document.body?.dataset?.baseCurrency || "").trim();
                    const curSuffix = curCode ? ` ${curCode}` : "";
                    valHtml = `<span class="badge bg-success-subtle text-success">1,250.00${curSuffix}</span>`;
                } else if (f.uitype === "boolean_toggle") {
                    valHtml = '<span class="badge bg-primary-subtle text-primary">' + __t("Active") + '</span>';
                } else if (f.uitype === "integer") {
                    valHtml = "42";
                } else {
                    valHtml = `${escapeHtml(__t("Value"))} ${escapeHtml(f.label)}`;
                }
                tbodyRowsHtml += `<td class="text-body">${valHtml}</td>`;
            });
            tbodyRowsHtml += `
                    <td class="text-secondary small"><i class="bi bi-person me-1"></i>${escapeHtml(row.owner)}</td>
                    <td class="text-secondary small">${escapeHtml(row.date)}</td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-ghost-secondary btn-icon" disabled
                                aria-label="${__t("Preview")}" title="${__t("Preview")}">
                            <i class="bi bi-eye"></i>
                        </button>
                        <button class="btn btn-sm btn-ghost-primary btn-icon ms-1" disabled
                                aria-label="${__t("Edit")}" title="${__t("Edit")}">
                            <i class="bi bi-pencil"></i>
                        </button>
                    </td>
                </tr>
            `;
        });

        const iconCls = escapeHtml(s.basic.iconClass || "bi bi-box-seam");
        const safeLabelText = escapeHtml(s.basic.label || __t("Module"));
        const safeTblName = escapeHtml(s.basic.tableName || "p_mod_records");

        globalThis.AmmonlyDom.setSanitizedHtml(container, `
            <div class="mock-datagrid-container p-3">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-primary-subtle text-primary fw-bold px-2 py-1">
                            <i class="${iconCls} me-1"></i>${safeLabelText}
                        </span>
                        <span class="text-secondary small">${__t("DataGrid table view")}</span>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <div class="input-group input-group-sm" style="width: 200px;">
                            <span class="input-group-text bg-body-tertiary border-end-0">
                                <i class="bi bi-search text-secondary"></i>
                            </span>
                            <input type="text" class="form-control form-control-sm border-start-0"
                                   placeholder="${__t("Search...")}" disabled>
                        </div>
                        <button type="button" class="btn btn-sm btn-primary disabled">
                            <i class="bi bi-plus-lg me-1"></i>${__t("New record")}
                        </button>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-vcenter table-hover table-striped mb-0">
                        <thead class="table-light">
                            <tr>${theadColsHtml}</tr>
                        </thead>
                        <tbody>${tbodyRowsHtml}</tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-3 pt-2"
                     style="border-top: 1px solid var(--tblr-border-color, #e6e7e9); font-size: 0.75rem;">
                    <span class="text-secondary">${__t("Showing 1 - 3 of 3 records")}</span>
                    <span class="font-monospace text-secondary">${__t("Table:")} ${safeTblName}</span>
                </div>
            </div>
        `);
    }

    function generateSqlDdlPreview() {
        const s = state();
        const pre = document.getElementById("sql-ddl-preview");
        if (!pre || !s) {
            return;
        }

        const tbl = s.basic.tableName || `p_mod_${s.basic.name}_records`;
        let ddl = `CREATE TABLE IF NOT EXISTS \`${tbl}\` (\n`;
        ddl += "    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,\n";

        s.fields.forEach((f) => {
            const col = f.columnName || f.name;
            const isNull = f.isMandatory ? "NOT NULL" : "DEFAULT NULL";
            let type = "VARCHAR(255)";
            if (f.uitype === "text_area") {
                type = "TEXT";
            } else if (f.uitype === "integer") {
                type = "INT";
            } else if (f.uitype === "decimal" || f.uitype === "currency") {
                type = "DECIMAL(15,2)";
            } else if (f.uitype === "date_picker") {
                type = "DATE";
            } else if (f.uitype === "datetime_picker") {
                type = "DATETIME";
            } else if (f.uitype === "boolean_toggle") {
                type = "TINYINT(1) DEFAULT 0";
            }
            ddl += `    \`${col}\` ${type} ${isNull},\n`;
        });

        ddl += "    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,\n";
        ddl += "    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n";
        ddl += "    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n";
        ddl += "    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,\n";
        ddl += "    `owner` INT UNSIGNED NOT NULL DEFAULT 1,\n";
        ddl += "    PRIMARY KEY (`id`)\n";
        ddl += ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

        pre.textContent = ddl;
    }

    function refreshSummaryStep() {
        const s = state();
        if (!s) {
            return;
        }
        root.AmmonlyModuleBuilderBasic?.syncBasicDataFromInputs();

        setText("summary-label", s.basic.label || "-");
        setText("summary-name", s.basic.name || "-");
        setText("summary-route", s.basic.routeUrl || "-");
        setText("summary-table", s.basic.tableName || "-");
        setText("summary-sections-count", s.sections.length.toString());
        setText("summary-fields-count", s.fields.length.toString());
        setText("summary-relations-count", s.relations.length.toString());

        const iconPreview = document.getElementById("summary-icon-preview");
        if (iconPreview) {
            globalThis.AmmonlyDom.setChildren(iconPreview, [
                globalThis.AmmonlyDom.icon(s.basic.iconClass || ""),
            ]);
        }

        renderLiveFormPreview();
        renderGridLivePreview();
        generateSqlDdlPreview();
    }

    root.AmmonlyModuleBuilderPreview = {
        setText,
        renderLiveFormPreview,
        renderGridLivePreview,
        generateSqlDdlPreview,
        refreshSummaryStep
    };
})(globalThis);
