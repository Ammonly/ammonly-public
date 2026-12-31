/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file catalog-reorder-modal.js
 * @description Interactive modal creating draft Purchase Orders (#158) from selected Catalog items
 *              (products, services, digitals) with per-supplier line grouping (`group_by_supplier`)
 *              or separate orders per supplier (`split_by_supplier`).
 * @module EngineCatalogReorderModal
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function prefixPath(path) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(path) : path;
    }

    function resolveCsrfHeader() {
        return globalThis.AmmonlyApiClient?.getCsrfToken?.()
            || globalThis.AmmonlyUtils?.getCsrfToken?.()
            || "";
    }

    function toast(type, msg) {
        const fn = globalThis.AmmonlyUtils?.showToast || globalThis.showToast;
        if (typeof fn === "function") {
            fn(type, msg);
        }
    }

    function safeRedirect(rawUrl) {
        const target = prefixPath(rawUrl || "/logistics/purchase-orders");
        if (globalThis.AmmonlySafeRedirector?.redirect) {
            globalThis.AmmonlySafeRedirector.redirect(target);
            return;
        }
        const safe = globalThis.AmmonlySafeRedirector?.sanitizeUrl?.(target, "/") ?? "/";
        globalThis.location?.assign?.(safe);
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        return node;
    }

    function buildSelectOptions(selectEl, list, emptyLabel) {
        if (emptyLabel !== null) {
            const opt = el("option", "", emptyLabel);
            opt.value = "";
            selectEl.appendChild(opt);
        }
        for (const item of list) {
            const label = item.code ? `[${item.code}] ${item.name}` : item.name;
            const opt = el("option", "", label);
            opt.value = String(item.id);
            selectEl.appendChild(opt);
        }
    }

    function buildControlsGrid(data) {
        const grid = el("div", "row g-3 mb-3");

        const whCol = el("div", "col-12 col-md-4");
        whCol.appendChild(el("label", "form-label fw-medium small", `${__t("Target Warehouse")} *`));
        const whSelect = el("select", "form-select form-select-sm js-po-warehouse");
        buildSelectOptions(whSelect, Array.isArray(data.warehouses) ? data.warehouses : [], null);
        whCol.appendChild(whSelect);

        const modeCol = el("div", "col-12 col-md-5");
        modeCol.appendChild(el("label", "form-label fw-medium small", __t("Supplier Grouping Mode")));
        const modeSelect = el("select", "form-select form-select-sm js-po-grouping-mode");
        const optGroup = el("option", "", __t("Single Purchase Order — create item groups per Supplier"));
        optGroup.value = "group_by_supplier";
        const optSplit = el("option", "", __t("Separate Purchase Order per Supplier"));
        optSplit.value = "split_by_supplier";
        modeSelect.append(optGroup, optSplit);
        modeCol.appendChild(modeSelect);

        const dateCol = el("div", "col-12 col-md-3");
        dateCol.appendChild(el("label", "form-label fw-medium small", __t("Expected Delivery Date")));
        const dateInp = el("input", "form-control form-control-sm js-po-delivery-date");
        dateInp.type = "date";
        dateCol.appendChild(dateInp);

        const supCol = el("div", "col-12 col-md-6");
        supCol.appendChild(el("label", "form-label fw-medium small", __t("Header Supplier (optional override)")));
        const supSelect = el("select", "form-select form-select-sm js-po-header-supplier");
        buildSelectOptions(
            supSelect,
            Array.isArray(data.suppliers) ? data.suppliers : [],
            `— ${__t("Auto / Per supplier group")} —`
        );
        supCol.appendChild(supSelect);

        const subjCol = el("div", "col-12 col-md-6");
        subjCol.appendChild(el("label", "form-label fw-medium small", __t("Order Subject (optional)")));
        const subjInp = el("input", "form-control form-control-sm js-po-subject");
        subjInp.type = "text";
        subjInp.maxLength = 255;
        subjInp.placeholder = __t("Auto-generated from warehouse & date");
        subjCol.appendChild(subjInp);

        grid.append(whCol, modeCol, dateCol, supCol, subjCol);
        return grid;
    }

    function createItemRow(item, currency) {
        const tr = el("tr", "js-po-item-row");
        tr.dataset.itemId = String(item.id);
        if (item.supplier_id) {
            tr.dataset.supplierId = String(item.supplier_id);
        }

        const tdName = el("td");
        tdName.appendChild(el("div", "fw-medium text-body", item.item_name));
        if (item.sku || item.item_no) {
            tdName.appendChild(el("div", "extra-small text-body-secondary font-monospace", item.sku || item.item_no));
        }

        const groupText = item.supplier_name || __t("Unassigned Supplier");
        const tdSup = el("td");
        const grpInp = el("input", "form-control form-control-sm js-po-item-group");
        grpInp.type = "text";
        grpInp.maxLength = 128;
        grpInp.value = groupText;
        tdSup.appendChild(grpInp);

        const diffNum = Number(item.stock_min_diff || 0);
        const diffTone = diffNum < 0 ? "text-danger-emphasis fw-semibold" : "text-body-secondary";
        const tdStock = el(
            "td",
            `text-end font-monospace small ${diffTone}`,
            `${item.stock_quantity} / ${item.min_stock_level} (${diffNum > 0 ? "+" : ""}${item.stock_min_diff})`
        );

        const tdQty = el("td");
        const qtyWrap = el("div", "input-group input-group-sm");
        const qtyInp = el("input", "form-control text-end font-monospace js-po-item-qty");
        qtyInp.type = "number";
        qtyInp.min = item.quantity_format === "integer" ? "1" : "0.01";
        qtyInp.step = item.quantity_format === "integer" ? "1" : "0.01";
        qtyInp.value = String(item.suggested_quantity ?? 1);
        qtyWrap.append(qtyInp, el("span", "input-group-text", item.unit || "pcs"));
        tdQty.appendChild(qtyWrap);

        const tdPrice = el("td");
        const prWrap = el("div", "input-group input-group-sm");
        const prInp = el("input", "form-control text-end font-monospace js-po-item-price");
        prInp.type = "number";
        prInp.min = "0";
        prInp.step = "0.01";
        prInp.value = Number(item.unit_price || 0).toFixed(2);
        prWrap.append(prInp, el("span", "input-group-text", currency || ""));
        tdPrice.appendChild(prWrap);

        tr.append(tdName, tdSup, tdStock, tdQty, tdPrice);
        return tr;
    }

    function buildItemsTable(items, currency) {
        const wrap = el("div", "table-responsive border rounded");
        const tbl = el("table", "table table-sm table-vcenter mb-0");
        const thead = document.createElement("thead");
        const htr = document.createElement("tr");
        htr.append(
            el("th", "", __t("Catalog Item")),
            el("th", "", __t("Supplier / Line Group")),
            el("th", "text-end", __t("Stock / Min (Diff)")),
            el("th", "text-end w-20", __t("Order Qty")),
            el("th", "text-end w-20", __t("Purchase Price Net"))
        );
        thead.appendChild(htr);
        const tbody = document.createElement("tbody");
        for (const item of items) {
            tbody.appendChild(createItemRow(item, currency));
        }
        tbl.append(thead, tbody);
        wrap.appendChild(tbl);
        return wrap;
    }

    function readFieldValue(root, selector) {
        return root.querySelector(selector)?.value || "";
    }

    function parseItemRowPayload(tr) {
        const id = Number.parseInt(tr.dataset.itemId || "0", 10);
        const qty = Number.parseFloat(readFieldValue(tr, ".js-po-item-qty") || "0");
        if (id <= 0 || !Number.isFinite(qty) || qty <= 0) {
            return null;
        }
        const price = Number.parseFloat(readFieldValue(tr, ".js-po-item-price") || "0");
        const groupName = readFieldValue(tr, ".js-po-item-group").trim();
        const supRaw = tr.dataset.supplierId || "";

        return {
            id,
            quantity: qty,
            unit_price: Number.isFinite(price) && price >= 0 ? price : 0,
            supplier_id: supRaw ? Number.parseInt(supRaw, 10) : null,
            group_name: groupName || null,
        };
    }

    function collectCreatePayload(moduleName, modalEl) {
        const warehouseId = Number.parseInt(readFieldValue(modalEl, ".js-po-warehouse") || "0", 10);
        const groupingMode = readFieldValue(modalEl, ".js-po-grouping-mode") || "group_by_supplier";
        const supplierRaw = readFieldValue(modalEl, ".js-po-header-supplier");
        const deliveryDate = readFieldValue(modalEl, ".js-po-delivery-date");
        const subject = readFieldValue(modalEl, ".js-po-subject").trim();

        const items = [];
        for (const tr of modalEl.querySelectorAll(".js-po-item-row")) {
            const parsed = parseItemRowPayload(tr);
            if (parsed) {
                items.push(parsed);
            }
        }

        return {
            catalog_module: moduleName,
            warehouse_id: warehouseId,
            grouping_mode: groupingMode,
            supplier_id: supplierRaw ? Number.parseInt(supplierRaw, 10) : null,
            expected_delivery_date: deliveryDate || null,
            subject: subject || null,
            items,
        };
    }

    async function submitCreatePurchaseOrder(moduleName, modalEl, submitBtn) {
        const payload = collectCreatePayload(moduleName, modalEl);
        if (!payload.warehouse_id || payload.warehouse_id <= 0) {
            toast("warning", __t("Create or select an active target delivery warehouse first."));
            return;
        }
        if (payload.items.length === 0) {
            toast("warning", __t("Enter a positive quantity for at least one item."));
            return;
        }
        submitBtn.disabled = true;
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                prefixPath("/api/v1/logistics/purchase-orders/from-catalog"),
                {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        "Content-Type": "application/json",
                        "X-CSRF-Token": resolveCsrfHeader(),
                    },
                    body: JSON.stringify(payload),
                }
            );
            const json = await resp.json().catch(() => null);
            if (!resp.ok || !json?.success) {
                toast(
                    "danger",
                    globalThis.AmmonlyApiClient.extractError(json, __t("Failed to create Purchase Order."))
                );
                return;
            }
            globalThis.AmmonlyGridSelection?.clearSelection?.(moduleName);
            toast("success", __t("Draft Purchase Order created."));
            modalEl.remove();
            safeRedirect(json.data?.redirect_url || "/logistics/purchase-orders");
        } catch {
            toast("danger", __t("Network error while creating Purchase Order."));
        } finally {
            submitBtn.disabled = false;
        }
    }

    function renderReorderModal(moduleName, data) {
        document.getElementById("ammonly-catalog-reorder-modal")?.remove();
        const modal = el("div", "modal modal-blur fade show d-block");
        modal.id = "ammonly-catalog-reorder-modal";
        modal.setAttribute("role", "dialog");
        modal.setAttribute("aria-modal", "true");

        const dialog = el("div", "modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable");
        const content = el("div", "modal-content shadow-lg");

        const header = el("div", "modal-header");
        header.appendChild(el("h5", "modal-title", __t("Create Purchase Order from Selected Items")));
        const closeBtn = el("button", "btn-close");
        closeBtn.type = "button";
        closeBtn.setAttribute("aria-label", __t("Close"));
        closeBtn.addEventListener("click", () => modal.remove());
        header.appendChild(closeBtn);

        const body = el("div", "modal-body");
        body.append(
            buildControlsGrid(data),
            buildItemsTable(Array.isArray(data.items) ? data.items : [], data.currency || "")
        );

        const footer = el("div", "modal-footer");
        const cancelBtn = el("button", "btn btn-outline-secondary", __t("Cancel"));
        cancelBtn.type = "button";
        cancelBtn.addEventListener("click", () => modal.remove());
        const submitBtn = el("button", "btn btn-success", __t("Create Purchase Order"));
        submitBtn.type = "button";
        submitBtn.addEventListener("click", () => submitCreatePurchaseOrder(moduleName, modal, submitBtn));
        footer.append(cancelBtn, submitBtn);

        content.append(header, body, footer);
        dialog.appendChild(content);
        modal.appendChild(dialog);
        document.body.appendChild(modal);
    }

    async function openFromGrid(moduleName) {
        const selectedIds = (await globalThis.AmmonlyGridSelection?.getSelectedIds?.(moduleName)) || [];
        if (selectedIds.length === 0) {
            toast("warning", __t("Please select records for this action."));
            return;
        }
        const idsParam = selectedIds.slice(0, 200).join(",");
        const url = prefixPath(
            `/api/v1/logistics/purchase-orders/reorder-preview?catalog_module=${
                encodeURIComponent(moduleName)
            }&ids=${encodeURIComponent(idsParam)}`
        );
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(url, {
                method: "GET",
                headers: { Accept: "application/json" },
            });
            const json = await resp.json().catch(() => null);
            if (resp.ok && json?.success && json.data) {
                renderReorderModal(moduleName, json.data);
            } else {
                toast("danger", globalThis.AmmonlyApiClient.extractError(json, __t("Failed to load reorder preview.")));
            }
        } catch {
            toast("danger", __t("Network error while loading reorder preview."));
        }
    }

    globalThis.AmmonlyCatalogReorderModal = {
        openFromGrid,
        renderReorderModal,
        collectCreatePayload,
    };
})();
