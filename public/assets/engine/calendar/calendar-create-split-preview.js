/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Auto-fit Day / Week Schedule Preview for Calendar Record Creation (`calendar-create-split-preview.js`).
 *
 * Syncs bidirectionally with `start_date`, `end_date`, `is_all_day`, and `subject` form inputs,
 * fetches BOLA-authorized events from `/api/v1/engine/{module}/calendar-events?user_scope=me`,
 * highlights time-slot conflicts, and supports 1-click & pointer-drag 30-minute range selection.
 */
(function (root) {
    const boundPanes = new WeakSet();
    const START_HOUR = 7;
    const END_HOUR = 20;

    function pad2(n) { return String(n).padStart(2, "0"); }

    function formatDateYmd(d) {
        return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
    }

    function formatMinsHm(totalMins) {
        return `${pad2(Math.floor(totalMins / 60))}:${pad2(totalMins % 60)}`;
    }

    function writeDateTimeToControl(input, dt) {
        if (!input) return;
        const type = String(input.type || input.getAttribute?.("type") || "").toLowerCase();
        const ymd = formatDateYmd(dt);
        const hm = `${pad2(dt.getHours())}:${pad2(dt.getMinutes())}`;
        if (type === "date") input.value = ymd;
        else if (type === "datetime-local" || String(input.value || "").includes("T")) input.value = `${ymd}T${hm}`;
        else input.value = `${ymd} ${hm}`;
        if (typeof input._flatpickr?.setDate === "function") input._flatpickr.setDate(dt, false);
        input.dispatchEvent(new Event("input", { bubbles: true }));
        input.dispatchEvent(new Event("change", { bubbles: true }));
    }

    function parseLocalDateTime(raw) {
        const s = String(raw || "").trim();
        const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2}))?/.exec(s);
        if (!m) return null;
        return new Date(
            Number(m[1]), Number(m[2]) - 1, Number(m[3]),
            m[4] ? Number(m[4]) : 9, m[5] ? Number(m[5]) : 0, 0, 0
        );
    }

    function startOfWeekMonday(d) {
        const copy = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0, 0);
        const day = copy.getDay();
        const diff = day === 0 ? -6 : 1 - day;
        copy.setDate(copy.getDate() + diff);
        return copy;
    }

    function prefixPath(rawPath, pane) {
        if (globalThis.AmmonlyUtils?.prefixPath) return globalThis.AmmonlyUtils.prefixPath(rawPath);
        const base = pane?.dataset?.basePath || document.body?.dataset?.basePath || "";
        return base && !rawPath.startsWith(`${base}/`) ? `${base}${rawPath}` : rawPath;
    }

    function mkEl(tag, cls, text = null) {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text !== null) el.textContent = text;
        return el;
    }

    function extractEventsList(json) {
        if (Array.isArray(json)) return json;
        if (Array.isArray(json?.data)) return json.data;
        if (Array.isArray(json?.data?.events)) return json.data.events;
        if (Array.isArray(json?.events)) return json.events;
        return [];
    }

    function normalizeEvent(ev) {
        const s = parseLocalDateTime(ev.start || ev.start_date || "");
        if (!s) return null;
        const e = parseLocalDateTime(ev.end || ev.end_date || "") || new Date(s.getTime() + 30 * 60000);
        return {
            id: String(ev.id || ""),
            title: String(ev.title || ev.subject || "#"),
            start: s,
            end: e > s ? e : new Date(s.getTime() + 30 * 60000),
        };
    }

    function resolveFormInputs(pane) {
        const scope = pane.closest?.(".modal, .engine-record-main-row, .engine-popup-form-body, form") || document;
        return {
            scope,
            startInput: scope.querySelector?.('[name="start_date"], #field-start_date'),
            endInput: scope.querySelector?.('[name="end_date"], #field-end_date'),
            allDayInput: scope.querySelector?.('[name="is_all_day"], #field-is_all_day'),
            subjInput: scope.querySelector?.('[name="subject"], [name="title"], #field-subject'),
        };
    }

    function mountPreview(pane) {
        if (!pane || boundPanes.has(pane) || pane.dataset?.calSplitBound === "1") return;
        boundPanes.add(pane);
        if (pane.dataset) pane.dataset.calSplitBound = "1";

        const gridEl = pane.querySelector?.(".js-cal-split-grid");
        const rangeLabel = pane.querySelector?.(".js-cal-split-range-label");
        const statusBadge = pane.querySelector?.(".js-cal-split-status");
        const mod = encodeURIComponent(pane.dataset?.module || "calendar");
        const initInputs = resolveFormInputs(pane);
        const initDt = parseLocalDateTime(initInputs.startInput?.value || pane.dataset?.initialStart) || new Date();
        const state = {
            viewMode: "day",
            anchorDate: new Date(initDt.getFullYear(), initDt.getMonth(), initDt.getDate(), 0, 0, 0, 0),
            events: [],
            rangeKey: "",
            drag: null,
        };

        function getVisibleDays() {
            if (state.viewMode === "day") return [new Date(state.anchorDate.getTime())];
            const mon = startOfWeekMonday(state.anchorDate);
            return Array.from({ length: 7 }, (_, i) => {
                const d = new Date(mon.getTime());
                d.setDate(mon.getDate() + i);
                return d;
            });
        }

        function getDraftInterval() {
            const { startInput, endInput, subjInput } = resolveFormInputs(pane);
            const s = parseLocalDateTime(startInput?.value);
            if (!s) return null;
            const e = parseLocalDateTime(endInput?.value) || new Date(s.getTime() + 60 * 60000);
            return {
                start: s,
                end: e > s ? e : new Date(s.getTime() + 30 * 60000),
                title: (subjInput?.value || "").trim() || (statusBadge?.dataset?.draftLabel || "New entry"),
            };
        }

        function updateConflictStatus(draft) {
            if (!statusBadge) return;
            const { scope } = resolveFormInputs(pane);
            const currentRecId = String(scope.querySelector?.("[data-record-id]")?.dataset?.recordId || "");
            const hasConflict = Boolean(draft) && state.events.some((ev) => (
                (!currentRecId || ev.id !== currentRecId) && draft.start < ev.end && draft.end > ev.start
            ));
            statusBadge.classList.toggle("bg-warning-subtle", hasConflict);
            statusBadge.classList.toggle("text-warning-emphasis", hasConflict);
            statusBadge.classList.toggle("bg-success-subtle", !hasConflict);
            statusBadge.classList.toggle("text-success-emphasis", !hasConflict);
            statusBadge.textContent = hasConflict
                ? (statusBadge.dataset?.conflictText || "Conflict")
                : (statusBadge.dataset?.freeText || "Free");
        }

        function applyMinuteRangeSelection(dayDate, startMins, endMinsOrNull) {
            const { startInput, endInput, allDayInput } = resolveFormInputs(pane);
            if (!startInput) return;
            const curDraft = getDraftInterval();
            const fallbackDur = curDraft
                ? Math.max(30, Math.round((curDraft.end.getTime() - curDraft.start.getTime()) / 60000))
                : 60;
            const effEnd = endMinsOrNull !== null && endMinsOrNull > startMins
                ? endMinsOrNull : Math.min(24 * 60, startMins + fallbackDur);
            const mkDt = (m) => new Date(
                dayDate.getFullYear(), dayDate.getMonth(), dayDate.getDate(), Math.floor(m / 60), m % 60, 0, 0
            );
            if (allDayInput && allDayInput.checked) {
                allDayInput.checked = false;
                allDayInput.dispatchEvent(new Event("change", { bubbles: true }));
            }
            writeDateTimeToControl(startInput, mkDt(startMins));
            writeDateTimeToControl(endInput, mkDt(effEnd));
            renderGrid();
        }

        function highlightDragPreview() {
            if (!gridEl || !state.drag) return;
            const minM = Math.min(state.drag.anchorMins, state.drag.curMins);
            const maxM = Math.max(state.drag.anchorMins, state.drag.curMins) + 30;
            (gridEl.querySelectorAll?.(".engine-cal-split-half") || []).forEach((half) => {
                const m = Number.parseInt(half.dataset?.slotMins || "-1", 10);
                const match = half.dataset?.slotDate === state.drag.ymd && m >= minM && m < maxM;
                half.classList.toggle("engine-cal-split-half--selecting", match);
            });
            if (rangeLabel) {
                rangeLabel.textContent = `${state.drag.ymd} · ${formatMinsHm(minM)} – ${formatMinsHm(maxM)}`;
            }
        }

        function finishDragSelection() {
            if (!state.drag) return;
            const { dayDate, anchorMins, curMins, dragged } = state.drag;
            state.drag = null;
            if (dragged) {
                applyMinuteRangeSelection(
                    dayDate, Math.min(anchorMins, curMins), Math.max(anchorMins, curMins) + 30
                );
            } else {
                applyMinuteRangeSelection(dayDate, anchorMins, null);
            }
        }

        function buildHalfSlot(d, hr, halfIdx, draft) {
            const mins = hr * 60 + halfIdx * 30;
            const slotStart = new Date(d.getFullYear(), d.getMonth(), d.getDate(), hr, halfIdx * 30, 0, 0);
            const slotEnd = new Date(slotStart.getTime() + 30 * 60000);
            const ymd = formatDateYmd(d);
            const cls = `engine-cal-split-half ${halfIdx === 0 ? "engine-cal-split-half--top" : ""}`;
            const half = mkEl("div", cls.trim());
            half.dataset.slotDate = ymd;
            half.dataset.slotMins = String(mins);

            half.addEventListener("mousedown", (e) => {
                if (e.button && e.button !== 0) return;
                e.preventDefault?.();
                state.drag = { ymd, dayDate: d, anchorMins: mins, curMins: mins, dragged: false };
                document.addEventListener?.("mouseup", finishDragSelection, { once: true });
                highlightDragPreview();
            });
            half.addEventListener("mouseenter", () => {
                if (!state.drag || state.drag.ymd !== ymd) return;
                if (state.drag.curMins !== mins) state.drag.dragged = true;
                state.drag.curMins = mins;
                highlightDragPreview();
            });
            half.addEventListener("click", () => {
                if (!state.drag) applyMinuteRangeSelection(d, mins, null);
            });

            state.events.forEach((ev) => {
                if (ev.start < slotEnd && ev.end > slotStart && ev.start >= slotStart) {
                    const txt = `${pad2(ev.start.getHours())}:${pad2(ev.start.getMinutes())} ${ev.title}`;
                    const pill = mkEl("div", "engine-cal-split-event text-truncate", txt);
                    pill.title = ev.title;
                    half.appendChild(pill);
                }
            });
            if (draft && draft.start < slotEnd && draft.end > slotStart) {
                half.classList.add("engine-cal-split-half--draft");
                if (draft.start >= slotStart && draft.start < slotEnd) {
                    half.appendChild(mkEl("div", "engine-cal-split-draft text-truncate", draft.title));
                }
            }
            return half;
        }

        function renderHourCell(d, hr, draft) {
            const cell = mkEl("div", "engine-cal-split-cell");
            cell.dataset.slotDate = formatDateYmd(d);
            cell.dataset.slotHour = String(hr);
            cell.addEventListener("click", (e) => {
                if (e.target === cell) applyMinuteRangeSelection(d, hr * 60, null);
            });
            const h0 = buildHalfSlot(d, hr, 0, draft);
            const h1 = buildHalfSlot(d, hr, 1, draft);
            if (h0.classList.contains("engine-cal-split-half--draft")
                || h1.classList.contains("engine-cal-split-half--draft")) {
                cell.classList.add("engine-cal-split-cell--draft");
            }
            cell.appendChild(h0);
            cell.appendChild(h1);
            return cell;
        }

        function renderGrid() {
            if (!gridEl) return;
            const days = getVisibleDays();
            const first = days[0];
            const last = days.at(-1);
            if (rangeLabel) {
                rangeLabel.textContent = days.length === 1
                    ? formatDateYmd(first)
                    : `${formatDateYmd(first)} – ${formatDateYmd(last)}`;
            }
            const draft = getDraftInterval();
            updateConflictStatus(draft);
            gridEl.textContent = "";
            const table = mkEl("div", `engine-cal-split-table engine-cal-split-table--${state.viewMode}`);
            const hdrRow = mkEl("div", "engine-cal-split-hdr-row");
            hdrRow.appendChild(mkEl("div", "engine-cal-split-time-col", ""));
            const locale = document.documentElement?.lang || "pl";
            days.forEach((d) => {
                const dayName = d.toLocaleDateString(locale, { weekday: "short", day: "2-digit", month: "2-digit" });
                hdrRow.appendChild(mkEl("div", "engine-cal-split-day-hdr text-truncate", dayName));
            });
            table.appendChild(hdrRow);
            for (let hr = START_HOUR; hr <= END_HOUR; hr += 1) {
                const row = mkEl("div", "engine-cal-split-row");
                row.appendChild(mkEl("div", "engine-cal-split-time-col font-monospace", `${pad2(hr)}:00`));
                days.forEach((d) => row.appendChild(renderHourCell(d, hr, draft)));
                table.appendChild(row);
            }
            gridEl.appendChild(table);
        }

        async function loadRangeEvents() {
            const days = getVisibleDays();
            const startStr = `${formatDateYmd(days[0])} 00:00:00`;
            const endStr = `${formatDateYmd(days.at(-1))} 23:59:59`;
            const key = `${startStr}|${endStr}`;
            if (state.rangeKey === key) { renderGrid(); return; }
            state.rangeKey = key;
            renderGrid();
            if (!globalThis.AmmonlyApiClient?.raw) return;
            try {
                const url = prefixPath(
                    `/api/v1/engine/${mod}/calendar-events?start=${encodeURIComponent(startStr)}`
                    + `&end=${encodeURIComponent(endStr)}&user_scope=me`,
                    pane
                );
                const res = await globalThis.AmmonlyApiClient.raw(url, { method: "GET" });
                if (!res.ok) return;
                const json = await res.json();
                state.events = extractEventsList(json).map(normalizeEvent).filter(Boolean);
                renderGrid();
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }

        (pane.querySelectorAll?.(".js-cal-split-view-btn") || []).forEach((btn) => {
            btn.addEventListener("click", () => {
                state.viewMode = btn.dataset.calView === "week" ? "week" : "day";
                state.rangeKey = "";
                (pane.querySelectorAll?.(".js-cal-split-view-btn") || []).forEach((b) => {
                    const active = b === btn;
                    b.classList.toggle("active", active);
                    b.classList.toggle("btn-primary", active);
                    b.classList.toggle("btn-ghost-secondary", !active);
                    b.setAttribute("aria-pressed", active ? "true" : "false");
                });
                loadRangeEvents();
            });
        });

        (pane.querySelectorAll?.(".js-cal-split-nav") || []).forEach((btn) => {
            btn.addEventListener("click", () => {
                const step = Number.parseInt(btn.dataset.calNav || "0", 10);
                if (step === 0) {
                    const now = new Date();
                    state.anchorDate = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 0, 0, 0, 0);
                } else {
                    const deltaDays = state.viewMode === "week" ? step * 7 : step;
                    state.anchorDate.setDate(state.anchorDate.getDate() + deltaDays);
                }
                state.rangeKey = "";
                loadRangeEvents();
            });
        });

        const syncFromInputs = () => {
            const { startInput } = resolveFormInputs(pane);
            const s = parseLocalDateTime(startInput?.value);
            if (s) {
                const targetDay = new Date(s.getFullYear(), s.getMonth(), s.getDate(), 0, 0, 0, 0);
                if (formatDateYmd(targetDay) !== formatDateYmd(state.anchorDate)) {
                    state.anchorDate = targetDay;
                    state.rangeKey = "";
                    loadRangeEvents();
                    return;
                }
            }
            renderGrid();
        };
        const handleScopeMutation = (e) => {
            const nm = String(e?.target?.name || e?.target?.id || "");
            if (nm.includes("start_date")) syncFromInputs();
            else if (nm.includes("end_date") || nm.includes("is_all_day")
                || nm.includes("subject") || nm.includes("title")) {
                renderGrid();
            }
        };
        initInputs.scope?.addEventListener?.("change", handleScopeMutation);
        initInputs.scope?.addEventListener?.("input", handleScopeMutation);

        loadRangeEvents();
    }

    function init(scope = document) {
        (scope?.querySelectorAll?.('[data-cal-split-preview="1"]') || []).forEach(mountPreview);
    }

    if (typeof document !== "undefined") {
        if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", () => init(document));
        else init(document);
        document.addEventListener("htmx:afterSwap", (e) => init(e?.detail?.elt || e?.target || document));
        document.addEventListener("amm:surfaceSwapped", () => init(document));
    }

    root.AmmonlyCalendarCreateSplitPreview = Object.freeze({ init, mountPreview });
})(globalThis);
