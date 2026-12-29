/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Related Work Time Tab Handler.
 *
 * Handles fetching, rendering, and dialog integration for related work time records
 * in record detail views across business modules.
 *
 * @package public/assets/engine/worktime
 */

(function () {
    const activeCardLoaders = new Set();
    let messageListenerBound = false;

    function prefixInternalPath(rawPath) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawPath) : rawPath;
    }

    function ensureMessageListenerBound() {
        if (messageListenerBound) {
            return;
        }
        messageListenerBound = true;
        globalThis.addEventListener("message", function (e) {
            if (e.origin !== globalThis.location.origin) {
                return;
            }
            if (e.data?.type === "ammonly:record_saved" && e.data?.module === "work_time") {
                for (const entry of Array.from(activeCardLoaders)) {
                    if (entry.card.isConnected === false) {
                        activeCardLoaders.delete(entry);
                        continue;
                    }
                    entry.reload();
                }
            }
        });
    }

    function setVisibility(el, visible) {
        if (el) {
            el.classList.toggle("d-none", !visible);
        }
    }

    function resolveSafePopupUrl(rawPopupUrl) {
        if (globalThis.AmmonlySafeRedirector?.sanitizeUrl) {
            return globalThis.AmmonlySafeRedirector.sanitizeUrl(rawPopupUrl, "");
        }
        if (rawPopupUrl.startsWith("/") && !rawPopupUrl.startsWith("//")) {
            return rawPopupUrl;
        }
        return "";
    }

    function buildWorkTimeRowNode(wt) {
        const dom = globalThis.AmmonlyDom;
        const safeId = encodeURIComponent(String(wt.id ?? ""));
        const detailHref = prefixInternalPath(`/work-time/${safeId}`);
        const dateStr = wt.start_date ? String(wt.start_date).substring(0, 10) : "";
        const hours = Number.parseFloat(wt.duration_hours || 0).toFixed(2);
        const isBillable = Number.parseInt(wt.is_billable, 10) === 1;
        const owner = String(wt.owner_name || "-");
        const subject = String(wt.subject || "#" + String(wt.id ?? ""));
        const descChildren = [
            dom.el("a", { href: detailHref, className: "fw-semibold text-decoration-none text-primary" }, [subject]),
        ];
        if (wt.description) {
            descChildren.push(
                dom.el("div", "small text-secondary text-truncate engine-max-w-280", [String(wt.description)])
            );
        }
        return dom.el("tr", "", [
            dom.el("td", "py-2 px-3", descChildren),
            dom.el("td", "py-2 px-3 fw-bold text-primary text-nowrap", [`${hours}h`]),
            dom.el("td", "py-2 px-3 text-nowrap text-secondary", [dateStr]),
            dom.el("td", "py-2 px-3 text-nowrap", [owner]),
            dom.el("td", "py-2 px-3", [
                dom.el(
                    "span",
                    isBillable
                        ? "badge bg-success-subtle text-success"
                        : "badge bg-secondary-subtle text-secondary",
                    [isBillable ? "Yes" : "No"]
                ),
            ]),
            dom.el("td", "py-2 px-3 text-end", [
                dom.el("a", {
                    href: detailHref,
                    className: "btn btn-sm btn-icon btn-ghost-secondary",
                    title: "Details",
                    attrs: { "aria-label": "Details" },
                }, [dom.icon("bi bi-chevron-right")]),
            ]),
        ]);
    }

    function openAddWorkTimeDialog(addBtn, moduleName, recordId, onCreated) {
        const prefill = addBtn.dataset.prefill || "";
        const queryTail = `&source_module=${encodeURIComponent(moduleName)}`
            + `&source_id=${encodeURIComponent(recordId)}`;
        const modalUrl = prefixInternalPath(`/work_time/create?modal=1&${prefill}${queryTail}`);

        if (globalThis.AmmonlyGridModals?.openCreateModal) {
            globalThis.AmmonlyGridModals.openCreateModal(modalUrl, "work_time", onCreated);
            return;
        }

        const rawPopupUrl = prefixInternalPath(`/work_time/create?popup=1&${prefill}${queryTail}`);
        const popupUrl = resolveSafePopupUrl(rawPopupUrl);
        if (!popupUrl) {
            return;
        }
        const w = 750;
        const h = 700;
        const left = (globalThis.screen.width - w) / 2;
        const top = (globalThis.screen.height - h) / 2;
        globalThis.open(
            popupUrl,
            "AddWorkTime",
            `width=${w},height=${h},top=${top},left=${left},resizable=yes,scrollbars=yes`
        );
    }

    function initRelatedWorkTime(card) {
        if (!card || card.dataset.wtInitialized === "1") {
            return;
        }
        card.dataset.wtInitialized = "1";

        const recordId = card.dataset.recordId || "";
        const moduleName = card.dataset.module || "";
        if (!recordId || !moduleName) {
            return;
        }

        const loader = card.querySelector("#related-wt-loader-" + recordId);
        const tableWrap = card.querySelector("#related-wt-table-wrap-" + recordId);
        const tbody = card.querySelector("#related-wt-tbody-" + recordId);
        const emptyEl = card.querySelector("#related-wt-empty-" + recordId);
        const totalHoursEl = card.querySelector("#related-wt-total-hours-" + recordId);
        const billableHoursEl = card.querySelector("#related-wt-billable-hours-" + recordId);
        const countEl = card.querySelector("#related-wt-count-" + recordId);
        const refreshBtn = card.querySelector("#btn-refresh-wt-" + recordId);
        const addBtn = card.querySelector("#btn-add-wt-record-" + recordId);

        function setDisplayState(isLoading, isEmpty) {
            setVisibility(loader, isLoading);
            setVisibility(emptyEl, !isLoading && isEmpty);
            setVisibility(tableWrap, !isLoading && !isEmpty);
        }

        function updateSummaryDisplay(summary) {
            if (totalHoursEl) {
                totalHoursEl.textContent = (summary.total_hours || 0).toFixed(2) + "h";
            }
            if (billableHoursEl) {
                billableHoursEl.textContent = "Paid: " + (summary.billable_hours || 0).toFixed(2) + "h";
            }
            if (countEl) {
                countEl.textContent = (summary.count || 0) + " entries";
            }
        }

        async function loadWorkTime() {
            setDisplayState(true, false);

            try {
                const modEnc = encodeURIComponent(moduleName);
                const recEnc = encodeURIComponent(recordId);
                const apiUrl = prefixInternalPath(`/api/v1/engine/${modEnc}/${recEnc}/work-time-records`);
                const res = await globalThis.AmmonlyApiClient.raw(apiUrl, {
                    headers: {
                        "Accept": "application/json"
                    }
                });
                const json = await res.json();
                const data = json?.data ?? { summary: {}, items: [] };
                const items = data.items || [];
                const isEmpty = items.length === 0;

                updateSummaryDisplay(data.summary || {});
                setDisplayState(false, isEmpty);
                if (!isEmpty && tbody) {
                    globalThis.AmmonlyDom.setChildren(tbody, items.map(buildWorkTimeRowNode));
                }
            } catch (e) {
                console.error("Failed to load related work time", e);
                setDisplayState(false, true);
            }
        }

        if (refreshBtn) {
            refreshBtn.addEventListener("click", loadWorkTime);
        }

        if (addBtn) {
            addBtn.addEventListener("click", () => openAddWorkTimeDialog(addBtn, moduleName, recordId, loadWorkTime));
        }

        card._loadRelatedWorkTime = loadWorkTime;
        ensureMessageListenerBound();
        activeCardLoaders.add({ card, reload: loadWorkTime });

        const tabPane = card.closest(".tab-pane");
        const isTabActive = !tabPane || tabPane.classList.contains("active");
        if (isTabActive) {
            card.dataset.wtLoaded = "1";
            loadWorkTime();
        }
    }

    function scanAndInit() {
        document.querySelectorAll(".related-work-time-tab-card").forEach(initRelatedWorkTime);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", scanAndInit);
    } else {
        scanAndInit();
    }

    document.addEventListener("htmx:afterOnLoad", scanAndInit);
    document.addEventListener("shown.bs.tab", function (e) {
        const target = e.target?.dataset.bsTarget;
        if (target) {
            const pane = document.querySelector(target);
            pane?.querySelectorAll(".related-work-time-tab-card").forEach(function (card) {
                if (card.dataset.wtInitialized !== "1") {
                    initRelatedWorkTime(card);
                }
                if (card.dataset.wtLoaded !== "1") {
                    card.dataset.wtLoaded = "1";
                    card._loadRelatedWorkTime?.();
                }
            });
        }
    });

    globalThis.AmmonlyRelatedWorkTimeTab = {
        initRelatedWorkTime,
        scanAndInit,
    };
})();
