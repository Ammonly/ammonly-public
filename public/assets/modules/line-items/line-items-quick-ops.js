/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/line-items/line-items-quick-ops.js
 * @description Instantaneous (<5ms, zero-XHR) client-side row add, group add, row removal,
 *              live quantitative summation, and description toggle for line-items tables.
 */

(() => {
    const SLUG_STRIP = /["'#[\]]/g;
    const SLUG_DASH = /[\s/\\.]+/g;

    function slugifyGroup(name) {
        return String(name || "").trim().toLowerCase().replace(SLUG_STRIP, "").replace(SLUG_DASH, "-");
    }

    function isQuantitativeWrapper(el) {
        return el?.closest?.("[id^='line-items-editor-wrapper-']")?.dataset?.quantitative === "1";
    }

    function resolveIconClass(type) {
        if (type === "service") return "bi bi-person-gear text-primary item-type-icon";
        if (type === "digital") return "bi bi-cloud-check text-purple item-type-icon";
        return "bi bi-box-seam text-secondary item-type-icon";
    }

    function resolveNextRowIndex(tbody) {
        let maxIdx = -1;
        tbody.querySelectorAll(".line-items-item-row").forEach((row) => {
            const parsed = Number.parseInt(row.dataset.index || "0", 10);
            if (!Number.isNaN(parsed) && parsed > maxIdx) maxIdx = parsed;
        });
        return maxIdx + 1;
    }

    function setRowIcon(row, type) {
        const iconWrapper = row.querySelector(".item-type-icon-wrapper");
        if (!iconWrapper) return;
        const cls = resolveIconClass(type);
        if (globalThis.AmmonlyDom?.setChildren && globalThis.AmmonlyDom?.icon) {
            globalThis.AmmonlyDom.setChildren(iconWrapper, [globalThis.AmmonlyDom.icon(cls)]);
            return;
        }
        const icon = document.createElement("i");
        icon.className = cls;
        iconWrapper.replaceChildren?.(icon);
    }

    function resetClonedRowFields(row, newIndex, type, groupName, commentsExpanded) {
        row.dataset.index = String(newIndex);
        Array.from(row.classList).forEach((cls) => {
            if (cls.startsWith("group-member-")) row.classList.remove(cls);
        });

        const slug = slugifyGroup(groupName);
        if (groupName && slug) {
            row.dataset.group = groupName;
            row.classList.add(`group-member-${slug}`);
        } else {
            delete row.dataset.group;
        }

        row.querySelectorAll("[name^='items[']").forEach((el) => {
            el.name = el.name.replace(/^items\[\d+\]/, `items[${newIndex}]`);
        });
        row.querySelectorAll("[data-index]").forEach((el) => { el.dataset.index = String(newIndex); });
        row.querySelectorAll("[data-remove-index]").forEach((el) => { el.dataset.removeIndex = String(newIndex); });

        const commentWrap = row.querySelector(".comment-field-wrapper");
        if (commentWrap) {
            commentWrap.id = `comment-wrapper-${newIndex}`;
            commentWrap.classList.toggle("d-none", !commentsExpanded);
        }

        const unit = type === "service" ? "h" : "pcs";
        const fmt = type === "service" ? "decimal_2" : "integer";
        const setVal = (sel, val) => {
            const input = row.querySelector(sel);
            if (input) input.value = val;
            return input;
        };

        setVal("input[name*='[item_id]']", "");
        setVal("input[name*='[item_type]']", type);
        setVal("input[name*='[group_name]']", groupName);
        setVal("input[name*='[item_name]']", "");
        setVal("input[name*='[comment]']", "");
        setVal("input[name*='[unit]']", unit);
        setVal("input[name*='[quantity_format]']", fmt);

        const unitBadge = row.querySelector(".item-unit-display");
        if (unitBadge) unitBadge.textContent = unit;

        const qtyInput = setVal("input[name*='[quantity]']", fmt === "integer" ? "1" : "1.00");
        if (qtyInput) {
            qtyInput.dataset.format = fmt;
            qtyInput.step = fmt === "integer" ? "1" : "0.01";
            qtyInput.min = qtyInput.step;
        }
        setRowIcon(row, type);
    }

    function recalculateQuantitativeTotals(wrapper) {
        if (!wrapper || wrapper.dataset.quantitative !== "1") return;
        const tbody = wrapper.querySelector(".line-items-tbody");
        if (!tbody) return;

        let grandQty = 0;
        const groupStats = new Map();

        tbody.querySelectorAll(".line-items-item-row").forEach((row) => {
            const qtyEl = row.querySelector(".input-item-quantity");
            const qty = Number.parseFloat(String(qtyEl?.value || "0").replace(",", "."));
            const safeQty = Number.isNaN(qty) ? 0 : qty;
            grandQty += safeQty;

            const grp = (row.dataset.group || row.querySelector("input[name*='[group_name]']")?.value || "").trim();
            if (grp !== "") {
                const prev = groupStats.get(grp) || { count: 0, qty: 0 };
                prev.count += 1;
                prev.qty += safeQty;
                groupStats.set(grp, prev);
            }
        });

        tbody.querySelectorAll(".line-items-group-header-row").forEach((hdr) => {
            const grpName = (hdr.dataset.groupName || hdr.querySelector(".js-group-title")?.textContent || "").trim();
            const stats = groupStats.get(grpName) || { count: 0, qty: 0 };
            const badge = hdr.querySelector(".js-group-count-badge");
            if (badge) badge.textContent = String(stats.count);
            const qtyNode = hdr.querySelector(".js-group-total-qty");
            if (qtyNode) qtyNode.textContent = stats.qty.toFixed(2);
        });

        const totalCell = wrapper.querySelector(".js-quantitative-total-qty");
        if (totalCell) totalCell.textContent = grandQty.toFixed(2);
    }

    function resolveFallbackGroup(tbody) {
        let lastGroup = "";
        tbody.querySelectorAll(".line-items-item-row").forEach((row) => {
            const grp = (row.dataset.group || row.querySelector("input[name*='[group_name]']")?.value || "").trim();
            if (grp !== "") lastGroup = grp;
        });
        return lastGroup;
    }

    function addQuickItemRow(button, type) {
        const wrapper = button.closest("[id^='line-items-editor-wrapper-']");
        const tbody = wrapper?.querySelector(".line-items-tbody");
        const templateRow = tbody?.querySelector(".line-items-item-row");
        if (!wrapper || !tbody || !templateRow) return false;

        const explicitGroup = (button.dataset.targetGroup || "").trim();
        const targetGroup = explicitGroup !== "" ? explicitGroup : resolveFallbackGroup(tbody);
        const newRow = templateRow.cloneNode(true);
        const nextIdx = resolveNextRowIndex(tbody);

        resetClonedRowFields(newRow, nextIdx, type, targetGroup, wrapper.dataset.commentsExpanded === "1");

        if (targetGroup !== "") {
            const slug = slugifyGroup(targetGroup);
            const groupMembers = tbody.querySelectorAll(`.group-member-${slug}`);
            const anchor = groupMembers.length > 0
                ? groupMembers[groupMembers.length - 1]
                : tbody.querySelector(`.line-items-group-header-row[data-group-target="${slug}"]`);
            if (anchor?.nextElementSibling) anchor.nextElementSibling.before(newRow);
            else tbody.appendChild(newRow);
        } else {
            tbody.appendChild(newRow);
        }

        globalThis.AmmonlyLineItemsSortable?.updateSortOrders(tbody);
        recalculateQuantitativeTotals(wrapper);
        newRow.querySelector(".input-item-name")?.focus();
        return true;
    }

    function buildQuickAddButton(type, label, groupName) {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "btn-line-items-group-add";
        btn.dataset.quickAddType = type;
        btn.dataset.targetGroup = groupName;
        btn.title = label;
        btn.setAttribute("aria-label", label);

        const plus = document.createElement("span");
        plus.className = "plus-sign";
        plus.setAttribute("aria-hidden", "true");
        plus.textContent = "+";
        const txt = document.createElement("span");
        txt.textContent = label;
        btn.appendChild(plus);
        btn.appendChild(txt);
        return btn;
    }

    function createGroupHeaderRow(wrapper, groupName, slug) {
        const tr = document.createElement("tr");
        tr.className = "line-items-group-header-row";
        tr.dataset.groupName = groupName;
        tr.dataset.groupTarget = slug;

        const td = document.createElement("td");
        td.colSpan = Number.parseInt(wrapper.dataset.tableCols || "5", 10) || 5;
        td.className = "border-top border-bottom";

        const bar = document.createElement("div");
        bar.className = "d-flex align-items-center justify-content-between flex-wrap gap-2";
        const left = document.createElement("div");
        left.className = "d-flex align-items-center gap-1";

        const collapseLabel = wrapper.dataset.collapseLabel || "Collapse / expand";
        const collapseBtn = document.createElement("button");
        collapseBtn.type = "button";
        collapseBtn.className = "btn btn-sm btn-icon btn-ghost-secondary p-0 btn-toggle-group-collapse";
        collapseBtn.dataset.groupTarget = slug;
        collapseBtn.title = collapseLabel;
        collapseBtn.setAttribute("aria-label", collapseLabel);
        const chev = document.createElement("i");
        chev.className = "bi bi-chevron-down line-items-group-chevron";
        chev.setAttribute("aria-hidden", "true");
        collapseBtn.appendChild(chev);

        const accent = document.createElement("span");
        accent.className = "line-items-group-accent me-1";
        const folder = document.createElement("i");
        folder.className = "bi bi-folder2 text-primary fs-5";
        folder.setAttribute("aria-hidden", "true");
        const title = document.createElement("span");
        title.className = "fw-bold fs-6 text-body ms-1 js-group-title";
        title.textContent = groupName;
        const badge = document.createElement("span");
        badge.className = [
            "badge bg-secondary-subtle text-secondary-emphasis",
            "rounded-pill small me-2 js-group-count-badge",
        ].join(" ");
        badge.textContent = "1";

        const btnList = document.createElement("div");
        btnList.className = "btn-list d-inline-flex align-items-center gap-1";
        if (wrapper.dataset.hasProducts !== "0") {
            btnList.appendChild(buildQuickAddButton("product", wrapper.dataset.productLabel || "Product", groupName));
        }
        if (wrapper.dataset.hasServices !== "0") {
            btnList.appendChild(buildQuickAddButton("service", wrapper.dataset.serviceLabel || "Service", groupName));
        }
        if (wrapper.dataset.hasDigitals !== "0") {
            btnList.appendChild(buildQuickAddButton("digital", wrapper.dataset.digitalLabel || "Digital", groupName));
        }
        [collapseBtn, accent, folder, title, badge, btnList].forEach((n) => left.appendChild(n));

        const right = document.createElement("div");
        right.className = "d-flex align-items-center gap-3";
        const totalWrap = document.createElement("div");
        totalWrap.className = "text-secondary small font-monospace d-none d-md-inline-block";
        const totalLbl = document.createElement("span");
        totalLbl.textContent = `${wrapper.dataset.totalLabel || "Total"}:`;
        const totalQty = document.createElement("strong");
        totalQty.className = "text-body ms-1 js-group-total-qty";
        totalQty.textContent = "1.00";
        totalWrap.appendChild(totalLbl);
        totalWrap.appendChild(totalQty);
        right.appendChild(totalWrap);

        bar.appendChild(left);
        bar.appendChild(right);
        td.appendChild(bar);
        tr.appendChild(td);
        return tr;
    }

    function resolveNextGroupName(wrapper, tbody) {
        const prefix = (wrapper.dataset.groupLabel || "Group").trim();
        const escaped = prefix.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
        const rx = new RegExp(`^(?:Group|Grupa|${escaped})\\s+(\\d+)$`, "i");
        let nextNum = 1;
        tbody.querySelectorAll(".line-items-group-header-row, .line-items-item-row").forEach((el) => {
            const match = rx.exec((el.dataset.groupName || el.dataset.group || "").trim());
            if (match) nextNum = Math.max(nextNum, Number.parseInt(match[1], 10) + 1);
        });
        return `${prefix} ${nextNum}`;
    }

    function addQuickGroup(button) {
        const wrapper = button.closest("[id^='line-items-editor-wrapper-']");
        const tbody = wrapper?.querySelector(".line-items-tbody");
        const templateRow = tbody?.querySelector(".line-items-item-row");
        if (!wrapper || !tbody || !templateRow) return false;

        const groupName = resolveNextGroupName(wrapper, tbody);
        const headerRow = createGroupHeaderRow(wrapper, groupName, slugifyGroup(groupName));
        const newRow = templateRow.cloneNode(true);
        resetClonedRowFields(
            newRow, resolveNextRowIndex(tbody), "product", groupName, wrapper.dataset.commentsExpanded === "1"
        );
        tbody.appendChild(headerRow);
        tbody.appendChild(newRow);

        globalThis.AmmonlyLineItemsSortable?.updateSortOrders(tbody);
        recalculateQuantitativeTotals(wrapper);
        newRow.querySelector(".input-item-name")?.focus();
        return true;
    }

    function removeQuickRow(button) {
        const wrapper = button.closest("[id^='line-items-editor-wrapper-']");
        const row = button.closest(".line-items-item-row");
        const tbody = wrapper?.querySelector(".line-items-tbody");
        if (!wrapper || !row || !tbody) return false;

        const allRows = tbody.querySelectorAll(".line-items-item-row");
        const oldGroup = (row.dataset.group || row.querySelector("input[name*='[group_name]']")?.value || "").trim();

        if (allRows.length <= 1) {
            tbody.querySelectorAll(".line-items-group-header-row").forEach((hdr) => hdr.remove());
            resetClonedRowFields(row, 0, "product", "", wrapper.dataset.commentsExpanded === "1");
            globalThis.AmmonlyLineItemsSortable?.updateSortOrders(tbody);
            recalculateQuantitativeTotals(wrapper);
            return true;
        }

        row.remove();
        if (oldGroup !== "") {
            const slug = slugifyGroup(oldGroup);
            if (tbody.querySelectorAll(`.group-member-${slug}`).length === 0) {
                tbody.querySelector(`.line-items-group-header-row[data-group-target="${slug}"]`)?.remove();
            }
        }
        globalThis.AmmonlyLineItemsSortable?.updateSortOrders(tbody);
        recalculateQuantitativeTotals(wrapper);
        return true;
    }

    function toggleAllComments(button) {
        const wrapper = button.closest("[id^='line-items-editor-wrapper-']")
            || document.getElementById(`line-items-editor-wrapper-${button.dataset.recordId || "0"}`);
        const commentWrappers = wrapper ? wrapper.querySelectorAll(".comment-field-wrapper") : [];
        if (commentWrappers.length === 0) return;

        const hasHidden = Array.from(commentWrappers).some((el) => el.classList.contains("d-none"));
        if (hasHidden) {
            wrapper.dataset.commentsExpanded = "1";
            commentWrappers.forEach((el) => el.classList.remove("d-none"));
            return;
        }
        delete wrapper.dataset.commentsExpanded;
        commentWrappers.forEach((el) => {
            const input = el.querySelector("input[name*='[comment]']");
            if (!input || input.value.trim() === "") el.classList.add("d-none");
        });
    }

    globalThis.AmmonlyLineItemsQuickOps = {
        isQuantitativeWrapper,
        addQuickItemRow,
        addQuickGroup,
        removeQuickRow,
        recalculateQuantitativeTotals,
        toggleAllComments,
    };
})();
