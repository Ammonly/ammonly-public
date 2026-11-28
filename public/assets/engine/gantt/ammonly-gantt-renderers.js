/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ammonly-gantt-renderers.js
 * @description SVG timeline canvas and hierarchical tree DOM rendering for Ammonly Gantt.
 * @module Engine/GanttRenderers
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#39;");
    const ROW_HEIGHT = 38;

    /**
     * Resolves indentation level in pixels for tree item.
     *
     * @param {string} type Item type.
     * @returns {number} Indent in pixels.
     */
    function resolveTreeIndent(type) {
        if (type === "task") {
            return 28;
        }
        if (type === "stage") {
            return 14;
        }
        return 0;
    }

    /**
     * Synchronizes vertical scrolling between tree and timeline.
     *
     * @param {HTMLElement} treePane
     * @param {HTMLElement} timelinePane
     */
    function syncScroll(treePane, timelinePane) {
        let isSyncing = false;
        timelinePane.addEventListener("scroll", () => {
            if (!isSyncing) {
                isSyncing = true;
                treePane.scrollTop = timelinePane.scrollTop;
                isSyncing = false;
            }
        });
        treePane.addEventListener("scroll", () => {
            if (!isSyncing) {
                isSyncing = true;
                timelinePane.scrollTop = treePane.scrollTop;
                isSyncing = false;
            }
        });
    }

    /**
     * Builds hierarchical tree DOM.
     *
     * @param {Array<Object>} items
     * @param {Object} state
     * @param {HTMLElement} container
     * @param {Function} onToggleCollapse
     * @returns {HTMLElement}
     */
    function buildTreePane(items, state, container, onToggleCollapse) {
        const pane = document.createElement("aside");
        pane.className = "ammonly-gantt-tree-pane";

        const header = document.createElement("div");
        header.className = "ammonly-gantt-tree-header";
        header.innerHTML = `<span>${__t("Task / Item")}</span>`;
        pane.appendChild(header);

        items.forEach((item) => {
            const row = document.createElement("div");
            row.className = `ammonly-gantt-tree-row is-${item.type || "task"}`;

            const indent = resolveTreeIndent(item.type);
            const hasChildren = item.type === "project" || item.type === "stage";
            const collapsed = state.collapsedNodes.has(item.id);

            let toggleHtml = "";
            if (hasChildren) {
                toggleHtml = `<span class="ammonly-gantt-tree-toggle ${collapsed ? "is-collapsed" : ""}" ` +
                             `data-node-id="${escapeHtml(item.id)}"><i class="bi bi-chevron-down"></i></span>`;
            } else {
                toggleHtml = `<span style="width: 20px; display: inline-block;"></span>`;
            }

            const progressText = `${Math.round(Number(item.progress || 0))}%`;
            const safeName = escapeHtml(item.name);
            row.innerHTML = `
                <div style="padding-left: ${Number(indent)}px; display: flex; align-items: center; width: 100%;">
                    ${toggleHtml}
                    <span class="ammonly-gantt-tree-label" title="${safeName}">${safeName}</span>
                    <span class="badge bg-secondary-subtle text-secondary small ms-1">`
                    + `${escapeHtml(progressText)}</span>
                </div>
            `;

            const toggle = row.querySelector(".ammonly-gantt-tree-toggle");
            if (toggle) {
                toggle.addEventListener("click", (e) => {
                    e.stopPropagation();
                    const nid = toggle.dataset.nodeId;
                    if (typeof onToggleCollapse === "function") {
                        onToggleCollapse(nid);
                    }
                });
            }

            pane.appendChild(row);
        });

        return pane;
    }

    /**
     * Resolves bar CSS class modifier based on item type.
     *
     * @param {string} type Item type identifier.
     * @returns {string} CSS class modifier.
     */
    function resolveBarClass(type) {
        if (type === "project") {
            return "project";
        }
        if (type === "stage") {
            return "stage";
        }
        return "task";
    }

    /**
     * Resolves bar SVG height attribute based on item type.
     *
     * @param {string} type Item type identifier.
     * @returns {string} Bar height string.
     */
    function resolveBarHeight(type) {
        if (type === "project") {
            return "18";
        }
        if (type === "stage") {
            return "16";
        }
        return "14";
    }

    /**
     * Appends a milestone diamond polygon to the SVG container.
     */
    function renderMilestoneDiamond(svg, x, y, item) {
        const mx = x + 10;
        const my = y + 8;
        const polygon = document.createElementNS("http://www.w3.org/2000/svg", "polygon");
        polygon.setAttribute("points", `${mx},${my - 8} ${mx + 8},${my} ${mx},${my + 8} ${mx - 8},${my}`);
        polygon.setAttribute("class", "gantt-milestone-diamond");
        polygon.dataset.title = item.name;
        svg.appendChild(polygon);
    }

    /**
     * Appends a standard or stage/project bar with optional progress fill to SVG.
     */
    function renderTaskBar(svg, x, y, width, item) {
        const barClass = resolveBarClass(item.type);
        const barHeight = resolveBarHeight(item.type);

        const rect = document.createElementNS("http://www.w3.org/2000/svg", "rect");
        rect.setAttribute("x", String(x));
        rect.setAttribute("y", String(y));
        rect.setAttribute("width", String(width));
        rect.setAttribute("height", barHeight);
        rect.setAttribute("class", `gantt-bar gantt-bar-${barClass}`);
        rect.dataset.title = `${item.name} (${Math.round(item.progress)}%)`;
        svg.appendChild(rect);

        if (item.progress > 0) {
            const progWidth = (width * Math.min(100, item.progress)) / 100;
            const progRect = document.createElementNS("http://www.w3.org/2000/svg", "rect");
            progRect.setAttribute("x", String(x));
            progRect.setAttribute("y", String(y));
            progRect.setAttribute("width", String(progWidth));
            progRect.setAttribute("height", barHeight);
            progRect.setAttribute("class", "gantt-bar-progress");
            svg.appendChild(progRect);
        }
    }

    /**
     * Renders task, stage, and milestone bars in SVG.
     */
    function renderSvgBars(svg, items, state, colWidth) {
        items.forEach((item, index) => {
            const y = index * ROW_HEIGHT + (ROW_HEIGHT - 18) / 2;
            const startTs = new Date(item.start).getTime();
            const endTs = new Date(item.end).getTime();

            const startDays = Math.max(0, (startTs - state.startDate.getTime()) / 86400000);
            const durationDays = Math.max(0.5, (endTs - startTs) / 86400000);

            const x = startDays * colWidth;
            const width = Math.max(colWidth * 0.75, durationDays * colWidth);

            if (item.is_milestone) {
                renderMilestoneDiamond(svg, x, y, item);
                return;
            }

            renderTaskBar(svg, x, y, width, item);
        });
    }

    /**
     * Renders vertical grid lines and today indicator in SVG.
     */
    function renderSvgGrid(svg, state, colWidth, totalWidth, totalHeight, todayStr) {
        for (let i = 0; i <= state.dayCount; i++) {
            const x = i * colWidth;
            const line = document.createElementNS("http://www.w3.org/2000/svg", "line");
            line.setAttribute("x1", String(x));
            line.setAttribute("y1", "0");
            line.setAttribute("x2", String(x));
            line.setAttribute("y2", String(totalHeight));
            line.setAttribute("class", "gantt-grid-line");
            svg.appendChild(line);

            const cellDate = new Date(state.startDate.getTime() + i * 86400000);
            if (cellDate.toISOString().slice(0, 10) === todayStr) {
                const todayLine = document.createElementNS("http://www.w3.org/2000/svg", "line");
                todayLine.setAttribute("x1", String(x));
                todayLine.setAttribute("y1", "0");
                todayLine.setAttribute("x2", String(x));
                todayLine.setAttribute("y2", String(totalHeight));
                todayLine.setAttribute("class", "gantt-grid-line-today");
                svg.appendChild(todayLine);
            }
        }
    }

    /**
     * Builds timeline header and SVG canvas.
     */
    function buildTimelinePane(items, state, colWidth, totalWidth, totalHeight) {
        const pane = document.createElement("div");
        pane.className = "ammonly-gantt-timeline-pane";

        const header = document.createElement("div");
        header.className = "ammonly-gantt-timeline-header d-flex";
        header.style.width = `${totalWidth}px`;

        const todayStr = new Date().toISOString().slice(0, 10);

        for (let i = 0; i < state.dayCount; i++) {
            const cellDate = new Date(state.startDate.getTime() + i * 86400000);
            const dateIso = cellDate.toISOString().slice(0, 10);
            const dayNum = cellDate.getDate();
            const dayOfWeek = cellDate.getDay();
            const isWeekend = dayOfWeek === 0 || dayOfWeek === 6;
            const isToday = dateIso === todayStr;

            const cell = document.createElement("div");
            cell.className = `gantt-header-cell ${isWeekend ? "is-weekend" : ""} ${isToday ? "is-today" : ""}`;
            cell.style.width = `${colWidth}px`;
            cell.style.minWidth = `${colWidth}px`;
            cell.textContent = String(dayNum);
            cell.title = dateIso;
            header.appendChild(cell);
        }
        pane.appendChild(header);

        const paneHeight = Math.max(totalHeight, ROW_HEIGHT);
        const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
        svg.setAttribute("class", "gantt-svg-canvas");
        svg.setAttribute("width", String(totalWidth));
        svg.setAttribute("height", String(paneHeight));

        renderSvgGrid(svg, state, colWidth, totalWidth, paneHeight, todayStr);
        renderSvgBars(svg, items, state, colWidth);

        pane.appendChild(svg);
        return pane;
    }

    globalThis.AmmonlyGanttRenderers = {
        buildTreePane,
        buildTimelinePane,
        syncScroll,
    };
})();
