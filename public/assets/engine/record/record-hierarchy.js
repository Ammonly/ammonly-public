/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * Ammonly Engine - Record Hierarchy Tree Interactivity
 * 
 * Fetches and renders up to 5 levels of hierarchical tree nodes and enables instant navigation.
 */

(function () {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const modalEl = document.getElementById("modal-record-hierarchy");
    if (!modalEl) {
        return;
    }

    const loaderEl = document.getElementById("hierarchy-loader");
    const containerEl = document.getElementById("hierarchy-tree-container");

    const currentBadgeText = modalEl.dataset.currentLabel || __t("Current");
    const noRelationsText = modalEl.dataset.noRelations || __t("No hierarchical relations for this record.");
    const loadErrorText = modalEl.dataset.loadError || __t("Failed to load relation tree");

    modalEl.addEventListener("show.bs.modal", function (event) {
        const triggerBtn = event.relatedTarget;
        if (!triggerBtn) {
            return;
        }

        const moduleName = triggerBtn.dataset.module;
        const recordId = triggerBtn.dataset.recordId;

        if (!moduleName || !recordId) {
            return;
        }

        const mergeBtn = document.getElementById("btn-hierarchy-merge-selected");
        if (mergeBtn) {
            mergeBtn.dataset.module = moduleName;
        }
        loadHierarchyTree(moduleName, Number.parseInt(recordId, 10));
    });

    /**
     * Fetches hierarchy data from REST API and renders tree graph.
     * 
     * @param {string} moduleName 
     * @param {number} recordId 
     */
    function buildHierarchyEndpointUrl(moduleName, recordId) {
        const rawPath = `/api/v1/engine/${encodeURIComponent(moduleName)}/${recordId}/hierarchy`;
        const rawBase = typeof globalThis.AmmonlyUtils?.resolveBasePath === "function"
            ? globalThis.AmmonlyUtils.resolveBasePath()
            : (document.body?.dataset?.basePath ?? "");
        const resolvedBase = /^[a-z]+_$/i.test(String(rawBase).trim()) ? "" : String(rawBase).trim();
        const fallbackPath = resolvedBase !== "" ? `${resolvedBase}${rawPath}` : rawPath;
        return globalThis.AmmonlyUtils?.prefixPath
            ? globalThis.AmmonlyUtils.prefixPath(rawPath)
            : fallbackPath;
    }

    async function loadHierarchyTree(moduleName, recordId) {
        if (!loaderEl || !containerEl) {
            return;
        }

        loaderEl.classList.remove("d-none");
        containerEl.classList.add("d-none");
        clearDomNode(containerEl);

        try {
            const response = await globalThis.AmmonlyApiClient.raw(buildHierarchyEndpointUrl(moduleName, recordId), {
                headers: { "Accept": "application/json" }
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const json = await response.json();
            const data = json.data || json;

            loaderEl.classList.add("d-none");
            containerEl.classList.remove("d-none");

            if (!data.tree) {
                containerEl.innerHTML = `
                    <div class="alert alert-secondary d-flex align-items-center gap-2 m-0" role="alert">
                        <i class="bi bi-info-circle fs-4" aria-hidden="true"></i>
                        <span>${escapeHtml(noRelationsText)}</span>
                    </div>
                `;
                return;
            }

            const treeHtml = renderTreeNode(data.tree, Number.parseInt(recordId, 10), moduleName);
            containerEl.innerHTML = `<ul class="hierarchy-tree-list">${treeHtml}</ul>`;
        } catch (err) {
            loaderEl.classList.add("d-none");
            containerEl.classList.remove("d-none");
            containerEl.innerHTML = `
                <div class="alert alert-danger d-flex align-items-center gap-2 m-0" role="alert">
                    <i class="bi bi-exclamation-triangle-fill fs-4" aria-hidden="true"></i>
                    <span>${escapeHtml(loadErrorText)}: ${escapeHtml(err.message)}</span>
                </div>
            `;
        }
    }

    /**
     * Recursively renders tree nodes.
     * 
     * @param {object} node 
     * @param {number} currentRecordId 
     * @param {string} moduleName
     * @returns {string} HTML markup for the node and its children
     */
    function resolveNodeIconClass(moduleName) {
        if (moduleName === "tickets") {
            return "bi-ticket-detailed";
        }
        if (moduleName === "companies") {
            return "bi-building";
        }
        return "bi-diagram-2";
    }

    function resolveSafeNodeHref(rawUrl) {
        const trimmed = typeof rawUrl === "string" ? rawUrl.trim() : "";
        if (!trimmed.startsWith("/") || trimmed.startsWith("//")) {
            return "#";
        }
        return globalThis.AmmonlySafeRedirector?.sanitizeUrl?.(trimmed, "#") || trimmed;
    }

    function renderTreeNode(node, currentRecordId, moduleName = "") {
        const isCurrent = node.id === currentRecordId;
        const currentClass = isCurrent ? "is-current" : "";
        const badgeCurrent = isCurrent
            ? `<span class="badge hierarchy-badge-current rounded-pill ms-2">${escapeHtml(currentBadgeText)}</span>`
            : "";
        const recNoBadge = node.record_no
            ? `<span class="badge bg-azure-lt text-azure font-monospace me-1.5">${escapeHtml(node.record_no)}</span>`
            : "";
        const statusBadge = node.status
            ? `<span class="badge bg-secondary-lt text-secondary ms-1.5">${escapeHtml(node.status)}</span>`
            : "";
        const priorityBadge = node.priority
            ? `<span class="badge bg-amber-lt text-amber ms-1">${escapeHtml(node.priority)}</span>`
            : "";
        const lockIcon = node.is_locked
            ? `<i class="bi bi-lock-fill text-warning ms-1.5" title="Locked"></i>`
            : "";
        const roleSubtitle = node.job_title
            ? `<div class="hierarchy-node-subtitle">${escapeHtml(node.job_title)}</div>`
            : "";
        const iconClass = resolveNodeIconClass(moduleName);

        let childrenHtml = "";
        if (Array.isArray(node.children) && node.children.length > 0) {
            const renderedChildren = node.children
                .map((child) => renderTreeNode(child, currentRecordId, moduleName))
                .join("");
            childrenHtml = `<ul class="hierarchy-tree-list">${renderedChildren}</ul>`;
        }

        const safeHref = resolveSafeNodeHref(node.url);

        return `
            <li class="hierarchy-tree-item">
                <div class="hierarchy-node-card ${currentClass} d-flex align-items-center gap-2">
                    <input type="checkbox"
                           class="form-check-input m-0 js-hierarchy-node-checkbox"
                           value="${Number(node.id)}"
                           ${isCurrent ? "checked" : ""}
                           aria-label="Select #${Number(node.id)}">
                    <a href="${escapeHtml(safeHref)}"
                       class="d-flex align-items-center flex-grow-1 text-decoration-none text-reset min-w-0">
                        <div class="hierarchy-node-icon me-2">
                            <i class="bi ${iconClass} fs-5" aria-hidden="true"></i>
                        </div>
                        <div class="hierarchy-node-content flex-grow-1 min-w-0">
                            <div class="d-flex align-items-center flex-wrap">
                                ${recNoBadge}
                                <span class="hierarchy-node-title">${escapeHtml(node.title)}</span>
                                ${statusBadge}${priorityBadge}${lockIcon}${badgeCurrent}
                            </div>
                            ${roleSubtitle}
                        </div>
                        <div class="text-secondary ms-2">
                            <i class="bi bi-chevron-right small" aria-hidden="true"></i>
                        </div>
                    </a>
                </div>
                ${childrenHtml}
            </li>
        `;
    }

    /**
     * Escapes HTML to prevent XSS injection.
     * 
     * @param {string} str 
     * @returns {string} Safe HTML string
     */
})();
