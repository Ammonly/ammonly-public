/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file cost-invoice-order-allocation.js
 * @description Interactive multi-order per-line cost allocation modal for Cost Invoices (#72),
 *              supporting Sales Orders (#69) and Purchase Orders (#158), live cross-customer search,
 *              durable `line_uuid` tracking, proportional/equal distribution, and zero-allocation clearing.
 * @module EngineCostInvoiceOrderAllocation
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const prefixPath = (p) => (globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(p) : p);
    const resolveCsrfHeader = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.() || "";
    const toast = (type, msg) => (globalThis.AmmonlyUtils?.showToast || globalThis.showToast)?.(type, msg);

    function parseSignedCents(raw) {
        const num = Number.parseFloat(String(raw ?? "0").replace(",", "."));
        return Number.isFinite(num) ? Math.round(num * 100) : 0;
    }
    const formatSignedCents = (cents) => (cents / 100).toFixed(2);

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function collectOrderAllocations(rootEl) {
        const byOrder = new Map();
        for (const inp of rootEl.querySelectorAll(".js-cost-line-net-input")) {
            const cents = parseSignedCents(inp.value);
            const mod = inp.dataset.targetModule || "";
            const targetId = Number.parseInt(inp.dataset.targetId || "0", 10);
            if (cents === 0 || !mod || targetId <= 0) {
                continue;
            }
            const key = `${mod}:${targetId}`;
            if (!byOrder.has(key)) {
                byOrder.set(key, { target_module: mod, target_id: targetId, lines: [] });
            }
            const lineId = Number.parseInt(inp.dataset.lineId || "0", 10);
            const lineUuid = inp.dataset.lineUuid || "";
            byOrder.get(key).lines.push({
                line_id: lineId > 0 ? lineId : undefined,
                line_uuid: lineUuid || undefined,
                amount_net: formatSignedCents(cents),
            });
        }
        return Array.from(byOrder.values());
    }

    function distributeCardLines(cardEl, freeCents, mode) {
        const inputs = Array.from(cardEl.querySelectorAll(".js-cost-line-net-input"));
        if (inputs.length === 0) {
            return;
        }
        let budget = freeCents;
        for (const inp of inputs) {
            budget += parseSignedCents(inp.value);
            inp.value = "0.00";
        }
        if (budget === 0) {
            return;
        }
        const weights = inputs.map((inp) => (
            mode === "equal" ? 100 : Math.max(1, Math.abs(parseSignedCents(inp.dataset.lineNet || "1.00")))
        ));
        const totalWeight = weights.reduce((acc, w) => acc + w, 0);
        let assigned = 0;
        inputs.forEach((inp, idx) => {
            const share = idx === inputs.length - 1
                ? (budget - assigned)
                : Math.round((budget * weights[idx]) / totalWeight);
            inp.value = formatSignedCents(share);
            assigned += share;
        });
    }

    function buildLineRow(doc, line, invCurrency, isNegative, refreshSummary) {
        const tr = document.createElement("tr");
        const nameCell = el("td", "font-sans");
        nameCell.appendChild(el("div", "fw-medium", line.item_name || doc.subject || doc.document_number));
        if (line.group_name || line.sku) {
            const meta = [line.group_name, line.sku].filter(Boolean).join(" • ");
            nameCell.appendChild(el("div", "extra-small text-body-secondary font-monospace", meta));
        }

        const otherVal = `${line.other_allocated_net || "0.00"} ${doc.currency}`;
        const tdQty = el("td", "text-end text-body-secondary", `${line.quantity} ${line.unit}`);
        const tdNet = el("td", "text-end", `${line.line_net} ${doc.currency}`);
        const tdOther = el("td", "text-end text-body-secondary", otherVal);
        const tdInput = el("td", "w-25");

        const wrap = el("div", "input-group input-group-sm");
        const inp = el("input", "form-control text-end font-monospace js-cost-line-net-input");
        inp.type = "number";
        inp.step = "0.01";
        inp[isNegative ? "max" : "min"] = "0";
        const curCents = parseSignedCents(line.current_allocated_net);
        inp.value = curCents !== 0 ? formatSignedCents(curCents) : "0.00";
        Object.assign(inp.dataset, {
            targetModule: doc.target_module,
            targetId: String(doc.target_id),
            lineId: String(line.line_id || 0),
            lineUuid: String(line.line_uuid || ""),
            lineNet: String(line.line_net || "0.00"),
        });
        inp.addEventListener("input", refreshSummary);
        wrap.append(inp, el("span", "input-group-text", invCurrency));
        tdInput.appendChild(wrap);

        tr.append(nameCell, tdQty, tdNet, tdOther, tdInput);
        return tr;
    }

    function buildOrderCard(doc, invCurrency, invoiceNetCents, refreshSummary) {
        const card = el("div", "card mb-2 border-secondary-subtle js-cost-order-card");
        const header = el("div", "card-header py-2 d-flex align-items-center justify-content-between flex-wrap gap-2");

        const left = el("div", "d-flex align-items-center gap-2 flex-wrap");
        const isPo = doc.target_module === "purchase_orders";
        const badgeTone = isPo ? "bg-teal-lt text-teal" : "bg-primary-lt text-primary";
        left.append(
            el("span", `badge ${badgeTone} font-monospace`, doc.module_badge || "ORD"),
            el("strong", "font-monospace", doc.document_number),
            el("span", "text-body fw-medium small", doc.subject || "")
        );
        if (doc.counterparty_name) {
            left.appendChild(el("span", "badge bg-secondary-subtle text-secondary-emphasis", doc.counterparty_name));
        }

        const actions = el("div", "d-flex align-items-center gap-1");
        const makeDistBtn = (lbl, cls, mode) => {
            const btn = el("button", `btn btn-xs ${cls}`, lbl);
            btn.type = "button";
            btn.addEventListener("click", () => {
                distributeCardLines(card, invoiceNetCents - refreshSummary(), mode);
                refreshSummary();
            });
            return btn;
        };
        const clrBtn = el("button", "btn btn-xs btn-ghost-danger", __t("Clear"));
        clrBtn.type = "button";
        clrBtn.addEventListener("click", () => {
            for (const inp of card.querySelectorAll(".js-cost-line-net-input")) {
                inp.value = "0.00";
            }
            refreshSummary();
        });
        actions.append(
            el("span", "small font-monospace text-body-secondary me-2", `${doc.subtotal_net} ${doc.currency}`),
            makeDistBtn(__t("Proportional"), "btn-outline-primary", "proportional"),
            makeDistBtn(__t("Equal"), "btn-outline-secondary", "equal"),
            clrBtn
        );
        header.append(left, actions);

        const tblWrap = el("div", "table-responsive");
        const tbl = el("table", "table table-sm table-vcenter mb-0 small font-monospace");
        const thead = document.createElement("thead");
        const htr = document.createElement("tr");
        htr.append(
            el("th", "font-sans", __t("Order Line Item")),
            el("th", "text-end", __t("Qty")),
            el("th", "text-end", __t("Line Net")),
            el("th", "text-end", __t("Other Costs")),
            el("th", "text-end", __t("Allocated Cost Net"))
        );
        thead.appendChild(htr);

        const tbody = document.createElement("tbody");
        const fallbackLine = {
            line_id: 0, line_uuid: "header-level", item_name: doc.subject,
            quantity: "1", unit: "-", line_net: doc.subtotal_net,
        };
        const lines = Array.isArray(doc.lines) && doc.lines.length > 0 ? doc.lines : [fallbackLine];
        for (const line of lines) {
            tbody.appendChild(buildLineRow(doc, line, invCurrency, invoiceNetCents < 0, refreshSummary));
        }
        tbl.append(thead, tbody);
        tblWrap.appendChild(tbl);
        card.append(header, tblWrap);
        return card;
    }

    async function fetchOrdersSnapshot(costInvoiceId, query, modFilter) {
        const url = prefixPath(
            `/api/v1/cost-invoices/${encodeURIComponent(costInvoiceId)}/allocatable-orders?q=${
                encodeURIComponent(query || "")
            }&module=${encodeURIComponent(modFilter || "all")}`
        );
        const resp = await globalThis.AmmonlyApiClient.raw(url, {
            method: "GET",
            headers: { Accept: "application/json" },
        });
        const json = await resp.json().catch(() => null);
        if (!resp.ok || !json?.success || !json.data) {
            throw new Error(globalThis.AmmonlyApiClient.extractError(json, __t("Could not load orders.")));
        }
        return json.data;
    }

    async function saveCostAllocations(costInvoiceId, modalEl, submitBtn) {
        const allocations = collectOrderAllocations(modalEl);
        submitBtn.disabled = true;
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/api/v1/cost-invoices/${encodeURIComponent(costInvoiceId)}/allocate-orders`),
                {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        "Content-Type": "application/json",
                        "X-CSRF-Token": resolveCsrfHeader(),
                    },
                    body: JSON.stringify({ allocations }),
                }
            );
            const json = await resp.json().catch(() => null);
            if (!resp.ok || !json?.success) {
                const codeMsg = Array.isArray(json?.codes) ? json.codes.join(" ") : "";
                toast("danger", codeMsg || globalThis.AmmonlyApiClient.extractError(json, __t("Allocation failed.")));
                return;
            }
            toast("success", __t("Order cost allocations saved."));
            globalThis.setTimeout(() => globalThis.location?.reload(), 250);
        } catch {
            toast("danger", __t("Network error while saving cost allocations."));
        } finally {
            submitBtn.disabled = false;
        }
    }

    function renderAllocationModal(costInvoiceId, initialData) {
        document.getElementById("ammonly-cost-order-alloc-modal")?.remove();
        const inv = initialData.cost_invoice || {};
        const invCurrency = inv.currency || "";
        const invoiceNetCents = parseSignedCents(inv.subtotal_net);

        const modal = el("div", "modal modal-blur fade show d-block");
        modal.id = "ammonly-cost-order-alloc-modal";
        modal.setAttribute("role", "dialog");
        modal.setAttribute("aria-modal", "true");

        const dialog = el("div", "modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable");
        const content = el("div", "modal-content shadow-lg");

        const header = el("div", "modal-header");
        header.appendChild(
            el("h5", "modal-title", `${__t("Allocate Cost Invoice to Orders")} — ${inv.invoice_number || ""}`)
        );
        const closeBtn = el("button", "btn-close");
        closeBtn.type = "button";
        closeBtn.setAttribute("aria-label", __t("Close"));
        closeBtn.addEventListener("click", () => modal.remove());
        header.appendChild(closeBtn);

        const summaryBar = el(
            "div",
            "px-3 py-2 bg-body-tertiary border-bottom d-flex align-items-center justify-content-between flex-wrap gap-2"
        );
        const searchGroup = el("div", "d-flex align-items-center gap-2");
        const modSel = el("select", "form-select form-select-sm w-auto");
        for (const [val, lbl] of [
            ["all", __t("All Orders")], ["orders", __t("Sales Orders")], ["purchase_orders", __t("Purchase Orders")],
        ]) {
            const opt = el("option", "", lbl);
            opt.value = val;
            modSel.appendChild(opt);
        }
        const searchInp = el("input", "form-control form-control-sm");
        searchInp.type = "search";
        searchInp.placeholder = __t("Search order number, subject, customer...");
        const searchBtn = el("button", "btn btn-sm btn-outline-primary", __t("Search"));
        searchBtn.type = "button";
        searchGroup.append(modSel, searchInp, searchBtn);

        const liveBadge = el("strong", "font-monospace small text-primary");
        summaryBar.append(searchGroup, liveBadge);

        const listContainer = el("div", "modal-body");
        const refreshSummary = () => {
            let sumCents = 0;
            for (const inp of listContainer.querySelectorAll(".js-cost-line-net-input")) {
                sumCents += parseSignedCents(inp.value);
            }
            const remCents = invoiceNetCents - sumCents;
            const over = invoiceNetCents < 0 ? remCents > 0 : remCents < 0;
            liveBadge.textContent = `${__t("Invoice Net")}: ${inv.subtotal_net} | ${__t("Allocated")}: ${
                formatSignedCents(sumCents)
            } | ${__t("Unallocated")}: ${formatSignedCents(remCents)} ${invCurrency}`;
            const toneCls = over ? "text-danger fw-bold" : "text-primary fw-bold";
            liveBadge.className = `font-monospace small ${toneCls}`;
            return sumCents;
        };

        const renderOrdersList = (orders) => {
            listContainer.replaceChildren();
            if (!Array.isArray(orders) || orders.length === 0) {
                listContainer.appendChild(el("p", "text-body-secondary mb-0", __t("No matching orders found.")));
            } else {
                for (const doc of orders) {
                    listContainer.appendChild(buildOrderCard(doc, invCurrency, invoiceNetCents, refreshSummary));
                }
            }
            refreshSummary();
        };
        renderOrdersList(initialData.orders);

        const runSearch = async () => {
            try {
                const refreshed = await fetchOrdersSnapshot(costInvoiceId, searchInp.value.trim(), modSel.value);
                renderOrdersList(refreshed.orders);
            } catch (err) {
                toast("danger", err instanceof Error ? err.message : __t("Search failed."));
            }
        };
        searchBtn.addEventListener("click", runSearch);
        modSel.addEventListener("change", runSearch);
        searchInp.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                runSearch();
            }
        });

        const footer = el("div", "modal-footer justify-content-between");
        const clearAllBtn = el("button", "btn btn-outline-danger btn-sm", __t("Clear All Allocations"));
        clearAllBtn.type = "button";
        clearAllBtn.addEventListener("click", () => {
            for (const inp of listContainer.querySelectorAll(".js-cost-line-net-input")) {
                inp.value = "0.00";
            }
            refreshSummary();
        });
        const rightBtns = el("div", "d-flex gap-2");
        const cancelBtn = el("button", "btn btn-outline-secondary", __t("Cancel"));
        cancelBtn.type = "button";
        cancelBtn.addEventListener("click", () => modal.remove());
        const saveBtn = el("button", "btn btn-primary", __t("Save Cost Allocations"));
        saveBtn.type = "button";
        saveBtn.addEventListener("click", () => saveCostAllocations(costInvoiceId, modal, saveBtn));
        rightBtns.append(cancelBtn, saveBtn);
        footer.append(clearAllBtn, rightBtns);

        content.append(header, summaryBar, listContainer, footer);
        dialog.appendChild(content);
        modal.appendChild(dialog);
        document.body.appendChild(modal);
    }

    async function openAllocationModal(costInvoiceId) {
        if (!costInvoiceId || costInvoiceId <= 0) {
            return;
        }
        try {
            renderAllocationModal(costInvoiceId, await fetchOrdersSnapshot(costInvoiceId, "", "all"));
        } catch (err) {
            toast("danger", err instanceof Error ? err.message : __t("Could not load allocatable orders."));
        }
    }

    function init() {
        if (typeof document === "undefined") {
            return;
        }
        document.addEventListener("ammonly:record-action", (ev) => {
            const detail = ev?.detail || {};
            if (detail.handlerKey === "cost-invoice-allocate-orders" && Number(detail.recordId) > 0) {
                ev.preventDefault();
                openAllocationModal(Number(detail.recordId));
            }
        });
    }

    globalThis.AmmonlyCostInvoiceOrderAllocation = {
        init, openAllocationModal, renderAllocationModal, collectOrderAllocations, parseSignedCents, formatSignedCents,
    };
    init();
})();
