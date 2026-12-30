/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-delete-modal.js
 * @description Enriched Record Delete Confirmation Modal presenter and DELETE executor for DataGrid & Cards.
 * @module EngineGrid/DeleteModal
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const MAX_SUMMARY_FIELDS = 5;
    const MAX_VALUE_LENGTH = 160;
    const SKIP_FIELD_KEYS = new Set([
        "id", "special_access", "record_status", "is_system", "is_favorite",
        "is_pinned", "avatar", "avatar_url", "logo", "logo_url",
    ]);
    const SECRET_KEY_PATTERN = /(?:password|secret|token|hash|api_key|private_key)/i;
    const FALLBACK_FIELD_LABELS = [
        ["code", "Code"], ["number", "Number"], ["email", "Email"], ["phone", "Phone"],
        ["company_name", "Company"], ["status", "Status"], ["owner", "Owner"],
        ["created_at", "Created at"], ["updated_at", "Updated at"],
    ];

    let pendingDeleteContext = null;

    function isUsableSummaryValue(text, recordTitle) {
        if (!text || text === "-" || text === "—" || text.length > MAX_VALUE_LENGTH) {
            return false;
        }
        if (text === recordTitle || text.startsWith("<") || text.startsWith("{") || text.startsWith("[")) {
            return false;
        }
        return true;
    }

    function isSafeFieldKey(key) {
        return Boolean(key) && !SKIP_FIELD_KEYS.has(key) && !SECRET_KEY_PATTERN.test(key);
    }

    function findGridRecord(recordId) {
        const records = globalThis.AmmonlyGridCore?.getCurrentState?.()?.lastRecords;
        if (!Array.isArray(records)) {
            return null;
        }
        const target = String(recordId ?? "").trim();
        return records.find((r) => String(r?.id ?? "").trim() === target) || null;
    }

    function readRecordFieldText(record, key) {
        if (!record || !isSafeFieldKey(key)) {
            return "";
        }
        const raw = record[`${key}_display`] ?? record[`${key}_label`] ?? record[key];
        if (raw === null || raw === undefined || raw === false || typeof raw === "object") {
            return "";
        }
        if (raw === true) {
            return __t("Yes");
        }
        return String(raw).replaceAll(/\s+/g, " ").trim();
    }

    function extractSummaryItemFromCell(td, recordTitle, seenLabels) {
        const key = String(td.dataset?.fieldKey || "").trim();
        if (key && !isSafeFieldKey(key)) {
            return null;
        }
        const label = String(td.dataset?.label || "").trim();
        if (!label || seenLabels.has(label)) {
            return null;
        }
        const valNode = typeof td.querySelector === "function"
            ? (td.querySelector(".engine-cell-value-container") || td)
            : td;
        const valText = String(valNode?.textContent || "").replaceAll(/\s+/g, " ").trim();
        return isUsableSummaryValue(valText, recordTitle) ? { key, label, value: valText } : null;
    }

    function collectRowDomFields(btn, recordTitle, seenKeys, seenLabels, items) {
        const tr = btn?.closest?.("tr");
        if (!tr || typeof tr.querySelectorAll !== "function") {
            return;
        }
        for (const td of tr.querySelectorAll("td[data-label]")) {
            if (items.length >= MAX_SUMMARY_FIELDS) {
                break;
            }
            const parsed = extractSummaryItemFromCell(td, recordTitle, seenLabels);
            if (parsed) {
                if (parsed.key) {
                    seenKeys.add(parsed.key);
                }
                seenLabels.add(parsed.label);
                items.push({ label: parsed.label, value: parsed.value });
            }
        }
    }

    function buildKnownFieldLabelsMap(moduleName) {
        const map = new Map();
        const tableMeta = globalThis.AmmonlyGridTableRender?.getTableColumns?.(moduleName);
        for (const [k, lbl] of Object.entries(tableMeta?.labels || {})) {
            if (lbl) {
                map.set(k, String(lbl).trim());
            }
        }
        const cardMeta = globalThis.AmmonlyGridCardsRender?.getFieldsMetaMap?.(moduleName) || {};
        for (const [k, meta] of Object.entries(cardMeta)) {
            if (!map.has(k) && meta?.label) {
                map.set(k, String(meta.label).trim());
            }
        }
        for (const [k, fallbackLbl] of FALLBACK_FIELD_LABELS) {
            if (!map.has(k)) {
                map.set(k, __t(fallbackLbl));
            }
        }
        return map;
    }

    function collectRecordPayloadFields(record, moduleName, recordTitle, seenKeys, seenLabels, items) {
        if (!record || items.length >= MAX_SUMMARY_FIELDS) {
            return;
        }
        const labelMap = buildKnownFieldLabelsMap(moduleName);
        for (const [key, label] of labelMap.entries()) {
            if (items.length >= MAX_SUMMARY_FIELDS) {
                break;
            }
            if (seenKeys.has(key) || seenLabels.has(label) || !isSafeFieldKey(key)) {
                continue;
            }
            const valText = readRecordFieldText(record, key);
            if (!isUsableSummaryValue(valText, recordTitle)) {
                continue;
            }
            seenKeys.add(key);
            seenLabels.add(label);
            items.push({ label, value: valText });
        }
    }

    function collectRecordSummaryFields(btn, record, moduleName, recordTitle) {
        const items = [];
        const seenKeys = new Set();
        const seenLabels = new Set();
        collectRowDomFields(btn, recordTitle, seenKeys, seenLabels, items);
        collectRecordPayloadFields(record, moduleName, recordTitle, seenKeys, seenLabels, items);
        return items;
    }

    function createBadgeElement(cls, text, iconClass = "") {
        const badge = Object.assign(document.createElement("span"), { className: cls });
        if (iconClass) {
            const safeIcon = /^[a-z0-9\s_-]+$/i.test(iconClass) ? iconClass : "bi bi-box-seam";
            const icon = Object.assign(document.createElement("i"), { className: safeIcon });
            icon.setAttribute("aria-hidden", "true");
            badge.appendChild(icon);
        }
        badge.appendChild(Object.assign(document.createElement("span"), { textContent: text }));
        return badge;
    }

    function renderSummaryDom(summaryEl, ctx) {
        const { recordId, recordTitle, targetModule, isPermanent, fields } = ctx;
        summaryEl.classList.remove("d-none");

        const modLabel = String(summaryEl.dataset?.moduleLabel || "").trim() || targetModule;
        const modIcon = String(summaryEl.dataset?.moduleIcon || "").trim() || "bi bi-box-seam";

        const topRow = Object.assign(document.createElement("div"), {
            className: "hstack justify-content-between align-items-center flex-wrap gap-2",
        });
        if (modLabel) {
            topRow.appendChild(createBadgeElement(
                "badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle hstack gap-1",
                modLabel,
                modIcon
            ));
        }

        const rightBadges = Object.assign(document.createElement("div"), { className: "hstack gap-1 ms-auto" });
        if (isPermanent) {
            rightBadges.appendChild(createBadgeElement(
                "badge bg-warning-subtle text-warning-emphasis border border-warning-subtle",
                __t("record_in_trash") !== "record_in_trash" ? __t("record_in_trash") : __t("In trash")
            ));
        }
        rightBadges.appendChild(createBadgeElement(
            "badge bg-danger-subtle text-danger-emphasis border border-danger-subtle font-monospace",
            `ID: #${recordId}`
        ));
        topRow.appendChild(rightBadges);

        const titleNode = Object.assign(document.createElement("div"), {
            className: "fw-semibold text-body mt-2 text-break",
            textContent: recordTitle,
        });

        const nodes = [topRow, titleNode];
        if (fields.length > 0) {
            const listWrap = Object.assign(document.createElement("div"), {
                className: "vstack gap-1 mt-2 pt-2 border-top border-secondary-subtle",
            });
            for (const item of fields) {
                const row = Object.assign(document.createElement("div"), {
                    className: "d-flex justify-content-between align-items-baseline gap-3 small",
                });
                row.append(
                    Object.assign(document.createElement("span"), {
                        className: "text-body-secondary flex-shrink-0",
                        textContent: `${item.label}:`,
                    }),
                    Object.assign(document.createElement("span"), {
                        className: "text-body fw-medium text-end text-break",
                        textContent: item.value,
                    })
                );
                listWrap.appendChild(row);
            }
            nodes.push(listWrap);
        }
        summaryEl.replaceChildren(...nodes);
    }

    function setSubmitButtonState(btn, isLoading, isPermanent) {
        if (!btn) {
            return;
        }
        btn.disabled = isLoading;
        if (isLoading) {
            const spin = Object.assign(document.createElement("span"), {
                className: "spinner-border spinner-border-sm me-1",
            });
            spin.setAttribute("aria-hidden", "true");
            const lbl = __t("deleting_record") !== "deleting_record" ? __t("deleting_record") : __t("Deleting...");
            btn.replaceChildren(spin, Object.assign(document.createElement("span"), { textContent: lbl }));
            return;
        }
        const icon = Object.assign(document.createElement("i"), {
            className: isPermanent ? "bi bi-trash-fill" : "bi bi-trash",
        });
        icon.setAttribute("aria-hidden", "true");
        const key = isPermanent ? "delete_permanently" : "move_to_trash";
        const fallback = isPermanent ? __t("Delete permanently") : __t("Move to trash");
        const label = __t(key) !== key ? __t(key) : fallback;
        btn.replaceChildren(icon, Object.assign(document.createElement("span"), { textContent: label }));
    }

    function syncModalCopy(modalEl, isPermanent) {
        const titleEl = modalEl.querySelector("#confirm-delete-record-modal-title-text")
            || modalEl.querySelector("#confirm-delete-record-modal-title");
        if (titleEl) {
            const tKey = isPermanent ? "confirm_delete_permanent_title" : "confirm_delete_title";
            const tFallback = isPermanent ? "Confirm permanent record deletion" : "Confirm record deletion";
            titleEl.textContent = __t(tKey) !== tKey ? __t(tKey) : __t(tFallback);
        }
        const promptText = modalEl.querySelector("#confirm-delete-record-modal-text");
        if (promptText) {
            promptText.textContent = isPermanent
                ? __t("Are you sure you want to permanently delete this record? This operation cannot be undone.")
                : __t("Are you sure you want to move this record to the trash?");
        }
        setSubmitButtonState(modalEl.querySelector("#btn-confirm-delete-record-submit"), false, isPermanent);
    }

    function openFromTrigger(btn, fallbackModule) {
        const recordId = String(btn?.dataset?.recordId || "").trim();
        const targetModule = String(btn?.dataset?.module || fallbackModule || "").trim();
        if (!recordId || !targetModule) {
            return;
        }
        const record = findGridRecord(recordId);
        const rawStatus = record?.special_access ?? record?.record_status;
        const isPermanent = btn.dataset.isPermanent === "1" || Number.parseInt(rawStatus, 10) === 3;
        const recordTitle = String(btn.dataset.recordTitle || "").trim() || `#${recordId}`;

        pendingDeleteContext = { recordId, module: targetModule, isPermanent };

        const modalEl = document.getElementById("confirm-delete-record-modal");
        if (!modalEl) {
            return;
        }
        syncModalCopy(modalEl, isPermanent);
        const summaryEl = modalEl.querySelector("#confirm-delete-record-summary");
        if (summaryEl) {
            const fields = collectRecordSummaryFields(btn, record, targetModule, recordTitle);
            renderSummaryDom(summaryEl, { recordId, recordTitle, targetModule, isPermanent, fields });
        }
        globalThis.bootstrap?.Modal?.getOrCreateInstance?.(modalEl)?.show?.();
    }

    async function submitPendingDelete(btn, fetchDate, resolveActiveTier, notifyToast) {
        if (!btn || !pendingDeleteContext) {
            return;
        }
        const { recordId, module: targetModule, isPermanent } = pendingDeleteContext;
        const modalEl = document.getElementById("confirm-delete-record-modal");
        setSubmitButtonState(btn, true, isPermanent);

        try {
            const tierParam = typeof resolveActiveTier === "function" ? resolveActiveTier(null) : "";
            const token = (globalThis.AmmonlyApiClient?.getCsrfToken?.() || "") || "";
            const rawUrl = `/htmx/engine/${encodeURIComponent(targetModule)}/${encodeURIComponent(recordId)}`;
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                method: "DELETE",
                headers: {
                    "Accept": "application/json",
                    "X-CSRF-Token": token,
                    ...(tierParam ? { "X-Admin-Tier": tierParam } : {}),
                },
            });

            globalThis.bootstrap?.Modal?.getInstance?.(modalEl)?.hide?.();

            if (res.ok) {
                pendingDeleteContext = null;
                fetchDate?.();
            } else {
                const json = await res.json();
                notifyToast?.("danger", globalThis.AmmonlyApiClient.extractError(json, __t("Failed to delete record")));
            }
        } catch {
            notifyToast?.("danger", __t("Network error while deleting"));
        } finally {
            setSubmitButtonState(btn, false, isPermanent);
        }
    }

    globalThis.AmmonlyRecordDeleteModal = {
        openFromTrigger,
        submitPendingDelete,
        collectRecordSummaryFields,
        getPendingContext: () => pendingDeleteContext,
    };
})();
