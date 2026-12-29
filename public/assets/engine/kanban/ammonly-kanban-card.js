/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file ammonly-kanban-card.js
 * @description Composable Kanban card DOM builder with process metrics, Momentum & SLA badges,
 *              Quick-Peek trigger, WCAG 2.2 keyboard grab attributes, and strict XSS escaping.
 * @module Engine/KanbanCard
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    const escapeHtml = (val) => {
        if (globalThis.AmmonlyUtils?.escapeHtml) return globalThis.AmmonlyUtils.escapeHtml(val);
        const box = { innerHTML: "" };
        globalThis.AmmonlyDom.setChildren(box, [String(val ?? "")]);
        return box.innerHTML;
    };

    function prefixPath(rawPath) {
        if (globalThis.AmmonlyUtils?.prefixPath) return globalThis.AmmonlyUtils.prefixPath(rawPath);
        let base = String(document.body?.dataset?.basePath || "");
        while (base.endsWith("/")) base = base.slice(0, -1);
        return base && !rawPath.startsWith(`${base}/`) ? `${base}${rawPath}` : rawPath;
    }

    function resolvePriorityBadge(priority, color) {
        if (color) {
            const colorMap = {
                danger: "bg-danger text-white border-danger",
                orange: "bg-warning-subtle text-warning-emphasis border-warning-subtle",
                yellow: "bg-warning-subtle text-warning-emphasis border-warning-subtle",
                warning: "bg-warning-subtle text-warning-emphasis border-warning-subtle",
                azure: "bg-azure-subtle text-azure-emphasis border-azure-subtle",
                primary: "bg-azure-subtle text-azure-emphasis border-azure-subtle",
                success: "bg-success-subtle text-success-emphasis border-success-subtle",
                purple: "bg-purple-subtle text-purple-emphasis border-purple-subtle",
            };
            return colorMap[color] || "bg-secondary-subtle text-secondary border-secondary-subtle";
        }
        const p = String(priority || "normal").toLowerCase();
        if (p === "critical" || p === "p1_critical" || p === "urgent") {
            return "bg-danger text-white border-danger";
        }
        if (p === "high" || p === "p2_high" || p === "medium" || p === "p3_medium") {
            return "bg-warning-subtle text-warning-emphasis border-warning-subtle";
        }
        return p === "low" || p === "p4_low"
            ? "bg-secondary-subtle text-secondary border-secondary-subtle"
            : "bg-info-subtle text-info border-info-subtle";
    }

    function buildCardSearchString(item) {
        const parts = [
            item.name || item.title,
            item.number,
            item.owner_name,
            item.priority,
            item.currency,
            ...(Array.isArray(item.summary_badges) ? item.summary_badges.map((b) => b.value) : []),
        ];
        return parts.filter(Boolean).join(" ").toLowerCase();
    }

    function renderSummaryBadges(badges) {
        if (!Array.isArray(badges) || badges.length === 0) {
            return "";
        }
        const items = badges.map((b) => {
            const iconClass = b.icon || "bi bi-tag";
            const colorMod = b.color ? `ammonly-kanban-card__badge-pill--${escapeHtml(b.color)}` : "";
            return `<span class="ammonly-kanban-card__badge-pill ${colorMod}" `
                + `title="${escapeHtml(b.label)}: ${escapeHtml(b.value)}">`
                + `<i class="${escapeHtml(iconClass)}"></i>`
                + `<span class="ammonly-kanban-card__badge-text">${escapeHtml(b.value)}</span></span>`;
        }).join("");
        return `<div class="ammonly-kanban-card__badges">${items}</div>`;
    }

    function renderProcessMomentumRow(item) {
        const pills = [];
        if (typeof item.amount === "number" && item.amount > 0) {
            const curr = item.currency ? ` ${escapeHtml(item.currency)}` : "";
            const prob = typeof item.probability === "number" ? ` · ${item.probability}%` : "";
            pills.push(
                `<span class="badge bg-primary-subtle text-primary border border-primary-subtle small">`
                + `${escapeHtml(item.amount.toLocaleString("en-US"))}${curr}${prob}</span>`
            );
        }
        if (item.sla_breached) {
            const hrs = Number(item.sla_hours_elapsed || 0);
            pills.push(
                `<span class="badge bg-danger-subtle text-danger border border-danger-subtle small" `
                + `title="${escapeHtml(__t("Stage SLA exceeded"))} (${hrs}h)">`
                + `<i class="bi bi-hourglass-bottom me-1"></i>SLA ${hrs}h</span>`
            );
        }
        if (item.no_next_step) {
            pills.push(
                `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle small" `
                + `title="${escapeHtml(__t("No scheduled follow-up activity"))}">`
                + `<i class="bi bi-calendar-exclamation me-1"></i>${escapeHtml(__t("No next step"))}</span>`
            );
        }
        return pills.length > 0 ? `<div class="d-flex flex-wrap gap-1 my-1">${pills.join("")}</div>` : "";
    }

    function renderDueBadge(item) {
        if (!item.due_date) {
            return item.progress !== null && item.progress !== undefined
                ? `<span class="badge bg-secondary-subtle text-secondary small" `
                    + `data-kanban-card-pct="${escapeHtml(item.id)}">${Math.round(Number(item.progress) || 0)}%</span>`
                : "";
        }
        const shortDate = String(item.due_date).substring(0, 10);
        const cls = item.is_overdue ? "ammonly-kanban-card__due--overdue" : "text-secondary";
        const icon = item.is_overdue ? "bi-exclamation-octagon-fill" : "bi-calendar3";
        return `<span class="ammonly-kanban-card__due ${cls}">`
            + `<i class="bi ${icon}"></i><span>${escapeHtml(shortDate)}</span></span>`;
    }

    function renderOwnerAvatar(name, avatarUrl) {
        const rawUrl = typeof avatarUrl === "string" ? avatarUrl : "";
        const trimmedUrl = /[\u0000-\u001F\u007F\\]/.test(rawUrl) ? "" : rawUrl.trim();
        const isSafeUrl = (trimmedUrl.startsWith("/") && !trimmedUrl.startsWith("//") && !trimmedUrl.startsWith("/\\"))
            || /^https?:\/\/[^\s"'<>]+$/i.test(trimmedUrl);
        if (isSafeUrl) {
            return `<img src="${escapeHtml(trimmedUrl)}" class="ammonly-kanban-card__avatar" `
                + `alt="${escapeHtml(name)}">`;
        }
        const initial = name && String(name).length > 0 ? String(name).substring(0, 1).toUpperCase() : "?";
        return `<span class="ammonly-kanban-card__avatar">${escapeHtml(initial)}</span>`;
    }

    function createCardElement(moduleName, item) {
        const card = document.createElement("div");
        card.className = `ammonly-kanban-card ${item.is_overdue ? "ammonly-kanban-card--overdue" : ""}`;
        card.dataset.id = String(item.id);
        card.dataset.status = String(item.status || "");
        card.dataset.search = buildCardSearchString(item);
        card.setAttribute?.("tabindex", "0");
        card.setAttribute?.("aria-grabbed", "false");

        const hasProg = item.progress !== null && item.progress !== undefined;
        const progress = hasProg ? Math.min(100, Math.max(0, Number(item.progress) || 0)) : null;
        const prioBadgeCls = resolvePriorityBadge(item.priority, item.priority_color);
        const prioLabel = item.priority_label || item.priority || "Normal";
        const rawDetail = `/${encodeURIComponent(moduleName.replaceAll("_", "-"))}/${encodeURIComponent(item.id)}`;
        const safeDetailUrl = prefixPath(rawDetail);
        const displayTitle = item.name || item.title || `#${item.id}`;
        const numberLabel = item.number || `#${item.id}`;

        const progressHtml = progress !== null
            ? `<div class="ammonly-kanban-card__progress" title="Progress: ${Math.round(progress)}%">`
                + `<div class="progress-bar bg-primary" data-kanban-card-prog="${escapeHtml(item.id)}" `
                + `role="progressbar" style="width: ${progress}%;" aria-valuenow="${progress}" `
                + `aria-valuemin="0" aria-valuemax="100"></div></div>`
            : "";

        globalThis.AmmonlyDom.setSanitizedHtml(card, `
            <div class="ammonly-kanban-card__header">
                <span class="ammonly-kanban-card__number">${escapeHtml(numberLabel)}</span>
                <div class="d-inline-flex align-items-center gap-1">
                    <span class="badge border ${prioBadgeCls} ammonly-kanban-card__priority-badge">
                        ${escapeHtml(prioLabel)}
                    </span>
                    <button type="button"
                            class="btn btn-icon btn-sm btn-ghost-secondary p-0 js-kanban-quick-peek"
                            data-record-id="${escapeHtml(item.id)}"
                            data-detail-url="${escapeHtml(safeDetailUrl)}"
                            title="${escapeHtml(__t("Quick preview"))}"
                            aria-label="${escapeHtml(__t("Quick preview"))}">
                        <i class="bi bi-layout-sidebar-reverse small" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <a href="${escapeHtml(safeDetailUrl)}" class="ammonly-kanban-card__title"
               title="${escapeHtml(displayTitle)}">${escapeHtml(displayTitle)}</a>
            ${renderProcessMomentumRow(item)}
            ${renderSummaryBadges(item.summary_badges || [])}
            ${progressHtml}
            <div class="ammonly-kanban-card__footer">
                <div class="ammonly-kanban-card__owner text-truncate" title="${escapeHtml(item.owner_name || "")}">
                    ${renderOwnerAvatar(item.owner_name, item.owner_avatar)}
                    <span class="text-truncate">${escapeHtml(item.owner_name || "None")}</span>
                </div>
                <div>${renderDueBadge(item)}</div>
            </div>
        `);
        return card;
    }

    function createEmptyPlaceholder() {
        const ph = document.createElement("div");
        ph.className = "ammonly-kanban-column__empty";
        ph.textContent = __t("No items in this status");
        return ph;
    }

    function applyCardProgressRollup(recordId, rollup, rootEl = document) {
        if (typeof rollup?.progress !== "number") {
            return;
        }
        const safeId = String(recordId).replaceAll('"', "");
        const progBar = rootEl.querySelector?.(`[data-kanban-card-prog="${safeId}"]`);
        const pctBadge = rootEl.querySelector?.(`[data-kanban-card-pct="${safeId}"]`);
        if (progBar) { progBar.style.width = `${rollup.progress}%`; }
        if (pctBadge) { pctBadge.textContent = `${Math.round(rollup.progress)}%`; }
    }

    function filterCardsByQuery(container, query) {
        const q = String(query || "").trim().toLowerCase();
        container.querySelectorAll?.(".ammonly-kanban-card").forEach((c) => {
            const matches = q === "" || (c.dataset.search || "").includes(q);
            c.classList.toggle("d-none", !matches);
        });
    }

    globalThis.AmmonlyKanbanCard = {
        createCardElement,
        createEmptyPlaceholder,
        applyCardProgressRollup,
        filterCardsByQuery,
    };
})();
