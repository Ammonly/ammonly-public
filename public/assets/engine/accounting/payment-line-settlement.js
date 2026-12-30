/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file payment-line-settlement.js
 * @description Interactive Payment (#74) -> Documents -> Line Items settlement modal controller.
 * @module EnginePaymentLineSettlement
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function resolveCsrfHeader() {
        return globalThis.AmmonlyApiClient?.getCsrfToken?.()
            || globalThis.AmmonlyUtils?.getCsrfToken?.()
            || "";
    }

    function prefixPath(path) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(path) : path;
    }

    function toast(type, msg) {
        const fn = globalThis.AmmonlyUtils?.showToast || globalThis.showToast;
        if (typeof fn === "function") {
            fn(type, msg);
        }
    }

    function parseCents(raw) {
        const num = Number.parseFloat(String(raw ?? "0").replace(",", "."));
        return Number.isFinite(num) && num > 0 ? Math.round(num * 100) : 0;
    }

    function formatCents(cents) {
        return (Math.max(0, cents) / 100).toFixed(2);
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function recordInputAllocation(byDoc, inp) {
        const cents = parseCents(inp.value);
        const mod = inp.dataset.targetModule || "";
        const docId = Number.parseInt(inp.dataset.targetId || "0", 10);
        if (cents <= 0 || !mod || docId <= 0) return;
        const key = `${mod}:${docId}`;
        if (!byDoc.has(key)) {
            byDoc.set(key, { target_module: mod, target_id: docId, lines: [], docAmountCents: 0 });
        }
        const entry = byDoc.get(key);
        const lineId = Number.parseInt(inp.dataset.lineId || "0", 10);
        if (lineId > 0) {
            entry.lines.push({ line_id: lineId, amount: formatCents(cents) });
        } else {
            entry.docAmountCents += cents;
        }
    }

    function collectAllocationPayload(modalEl) {
        const byDoc = new Map();
        for (const inp of modalEl.querySelectorAll(".js-pay-line-amount-input")) {
            recordInputAllocation(byDoc, inp);
        }
        const allocations = [];
        for (const entry of byDoc.values()) {
            if (entry.lines.length > 0) {
                allocations.push({
                    target_module: entry.target_module,
                    target_id: entry.target_id,
                    lines: entry.lines,
                });
            } else if (entry.docAmountCents > 0) {
                allocations.push({
                    target_module: entry.target_module,
                    target_id: entry.target_id,
                    amount: formatCents(entry.docAmountCents),
                });
            }
        }
        return allocations;
    }

    function autoDistributeDocument(docBlock, totalBudgetCents, currentTotalCents) {
        const lineInputs = Array.from(docBlock.querySelectorAll(".js-pay-line-amount-input"));
        let freeCents = Math.max(0, totalBudgetCents - currentTotalCents);
        for (const inp of lineInputs) {
            const existing = parseCents(inp.value);
            freeCents += existing;
            inp.value = "0.00";
        }
        for (const inp of lineInputs) {
            if (freeCents <= 0) break;
            const maxLineCents = parseCents(inp.dataset.maxOpen || "0");
            const assign = Math.min(freeCents, maxLineCents);
            if (assign > 0) {
                inp.value = formatCents(assign);
                freeCents -= assign;
            }
        }
    }

    function buildDocumentCard(doc, paymentTotalCents, refreshSummary) {
        const card = el("div", "card mb-2 border-secondary-subtle js-pay-doc-card");
        const header = el("div", "card-header py-2 d-flex align-items-center justify-content-between flex-wrap gap-2");
        const left = el("div", "d-flex align-items-center gap-2");
        const docCheck = document.createElement("input");
        docCheck.type = "checkbox";
        docCheck.className = "form-check-input m-0 js-pay-doc-toggle";
        docCheck.setAttribute("aria-label", `${doc.document_number}`);

        const badge = el("span", "badge bg-secondary-subtle text-secondary-emphasis font-monospace", doc.document_kind);
        const title = el("strong", "font-monospace", doc.document_number);
        const subj = el("span", "text-body-secondary small", doc.subject || "");
        left.append(docCheck, badge, title, subj);

        const right = el(
            "div",
            "small font-monospace text-body-secondary",
            `${__t("Open")}: ${doc.open_balance} / ${doc.target_gross} ${doc.currency}`
        );
        header.append(left, right);

        const body = el("div", "table-responsive");
        const tbl = el("table", "table table-sm table-vcenter mb-0 small font-monospace");
        const tbody = document.createElement("tbody");

        const lines = Array.isArray(doc.lines) && doc.lines.length > 0
            ? doc.lines
            : [{
                line_id: 0,
                item_name: doc.subject || doc.document_number,
                quantity: "1",
                unit: "-",
                target_gross: doc.target_gross,
                open_balance: doc.open_balance,
                current_allocated: "0.00",
            }];

        let anyAllocated = false;
        for (const line of lines) {
            const tr = document.createElement("tr");
            const maxAvailableCents = parseCents(line.open_balance) + parseCents(line.current_allocated);
            if (parseCents(line.current_allocated) > 0) anyAllocated = true;

            const tdName = el("td", "font-sans", line.item_name);
            const tdQty = el("td", "text-end text-body-secondary", `${line.quantity} ${line.unit}`);
            const tdTarget = el("td", "text-end", `${line.target_gross} ${doc.currency}`);
            const tdOpen = el("td", "text-end text-primary", `${formatCents(maxAvailableCents)} ${doc.currency}`);
            const tdInput = el("td", "w-25");

            const inp = document.createElement("input");
            inp.type = "number";
            inp.step = "0.01";
            inp.min = "0";
            inp.max = formatCents(maxAvailableCents);
            inp.value = parseCents(line.current_allocated) > 0 ? line.current_allocated : "0.00";
            inp.className = "form-control form-control-sm text-end font-monospace js-pay-line-amount-input";
            inp.dataset.targetModule = doc.target_module;
            inp.dataset.targetId = String(doc.target_id);
            inp.dataset.lineId = String(line.line_id || 0);
            inp.dataset.maxOpen = formatCents(maxAvailableCents);
            inp.addEventListener("input", refreshSummary);

            tdInput.appendChild(inp);
            tr.append(tdName, tdQty, tdTarget, tdOpen, tdInput);
            tbody.appendChild(tr);
        }
        docCheck.checked = anyAllocated;
        docCheck.addEventListener("change", () => {
            if (docCheck.checked) {
                const usedCents = refreshSummary();
                autoDistributeDocument(card, paymentTotalCents, usedCents);
            } else {
                for (const inp of card.querySelectorAll(".js-pay-line-amount-input")) {
                    inp.value = "0.00";
                }
            }
            refreshSummary();
        });

        tbl.appendChild(tbody);
        body.appendChild(tbl);
        card.append(header, body);
        return card;
    }

    async function submitAllocations(paymentId, modalEl, submitBtn) {
        const allocations = collectAllocationPayload(modalEl);
        if (allocations.length === 0) {
            toast("warning", __t("Select at least one document line with a positive amount."));
            return;
        }
        submitBtn.disabled = true;
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/api/v1/invoice-payments/${encodeURIComponent(paymentId)}/allocate`),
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
            if (resp.ok && json?.success) {
                toast("success", __t("Payment line allocations saved successfully."));
                globalThis.setTimeout(() => globalThis.location?.reload(), 300);
            } else {
                const codeMsg = Array.isArray(json?.codes) ? json.codes.join(" ") : "";
                toast(
                    "danger",
                    codeMsg || globalThis.AmmonlyApiClient.extractError(json, __t("Failed to allocate payment."))
                );
            }
        } catch {
            toast("danger", __t("An error occurred while saving payment allocations."));
        } finally {
            submitBtn.disabled = false;
        }
    }

    function renderSettlementModal(paymentId, data) {
        const existing = document.getElementById("ammonly-payment-line-modal");
        if (existing) existing.remove();

        const payment = data.payment || {};
        const paymentTotalCents = parseCents(payment.amount);
        const modal = el("div", "modal modal-blur fade show d-block");
        modal.id = "ammonly-payment-line-modal";
        modal.setAttribute("role", "dialog");
        modal.setAttribute("aria-modal", "true");

        const dialog = el("div", "modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable");
        const content = el("div", "modal-content shadow-lg");

        const header = el("div", "modal-header");
        const hTitle = el(
            "h5",
            "modal-title",
            `${__t("Settle Documents & Line Items")} — ${payment.payment_number || ""}`
        );
        const closeBtn = el("button", "btn-close");
        closeBtn.type = "button";
        closeBtn.setAttribute("aria-label", __t("Close"));
        closeBtn.addEventListener("click", () => modal.remove());
        header.append(hTitle, closeBtn);

        const summaryBar = el(
            "div",
            "px-3 py-2 bg-body-tertiary border-bottom d-flex justify-content-between font-monospace small"
        );
        const totalBadge = el("span", "", `${__t("Payment")}: ${payment.amount} ${payment.currency || ""}`);
        const liveBadge = el("strong", "text-primary");
        summaryBar.append(totalBadge, liveBadge);

        const body = el("div", "modal-body");
        const refreshSummary = () => {
            let sumCents = 0;
            for (const inp of body.querySelectorAll(".js-pay-line-amount-input")) {
                sumCents += parseCents(inp.value);
            }
            const left = paymentTotalCents - sumCents;
            liveBadge.textContent = `${__t("Allocated")}: ${formatCents(sumCents)} | ${__t("Remaining")}: ${
                (left / 100).toFixed(2)
            } ${payment.currency || ""}`;
            liveBadge.className = left < 0 ? "text-danger fw-bold" : "text-primary fw-bold";
            return sumCents;
        };

        const docs = Array.isArray(data.documents) ? data.documents : [];
        if (docs.length === 0) {
            body.appendChild(
                el("p", "text-body-secondary mb-0", __t("No matching open documents in this payment currency."))
            );
        } else {
            for (const doc of docs) {
                body.appendChild(buildDocumentCard(doc, paymentTotalCents, refreshSummary));
            }
        }
        refreshSummary();

        const footer = el("div", "modal-footer");
        const cancelBtn = el("button", "btn btn-outline-secondary", __t("Cancel"));
        cancelBtn.type = "button";
        cancelBtn.addEventListener("click", () => modal.remove());
        const saveBtn = el("button", "btn btn-primary", __t("Save Line Settlements"));
        saveBtn.type = "button";
        saveBtn.addEventListener("click", () => submitAllocations(paymentId, modal, saveBtn));
        footer.append(cancelBtn, saveBtn);

        content.append(header, summaryBar, body, footer);
        dialog.appendChild(content);
        modal.appendChild(dialog);
        document.body.appendChild(modal);
    }

    async function openSettlementModal(paymentId) {
        if (!paymentId || paymentId <= 0) return;
        try {
            const resp = await globalThis.AmmonlyApiClient.raw(
                prefixPath(`/api/v1/invoice-payments/${encodeURIComponent(paymentId)}/settleable-documents`),
                {
                    method: "GET",
                    headers: { Accept: "application/json" },
                }
            );
            const json = await resp.json().catch(() => null);
            if (resp.ok && json?.success && json.data) {
                renderSettlementModal(paymentId, json.data);
            } else {
                toast(
                    "danger",
                    globalThis.AmmonlyApiClient.extractError(json, __t("Could not load settleable documents."))
                );
            }
        } catch {
            toast("danger", __t("An error occurred while loading settleable documents."));
        }
    }

    function init() {
        if (typeof document === "undefined") return;
        document.addEventListener("ammonly:record-action", (ev) => {
            const detail = ev?.detail || {};
            if (detail.handlerKey === "payment-allocate-documents" && Number(detail.recordId) > 0) {
                ev.preventDefault();
                openSettlementModal(Number(detail.recordId));
            }
        });
    }

    globalThis.AmmonlyPaymentLineSettlement = {
        init,
        openSettlementModal,
        renderSettlementModal,
        collectAllocationPayload,
        parseCents,
        formatCents,
    };

    init();
})();
