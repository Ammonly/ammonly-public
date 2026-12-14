/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file grid-widget-tile-fetcher.js
 * @description Dedicated asynchronous tile fetcher and skeleton renderer for parallel widget lazy-loading.
 * @module EngineGrid/TileFetcher
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
    /**
     * Resolves the active CSRF token from HTML meta headers.
     *
     * @returns {string} CSRF token string or empty.
     */
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.()
        || (typeof document !== "undefined"
            ? (document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.("content")
                || document.querySelector?.('meta[name="csrf-token"]')?.content || "")
            : "");

    /**
     * Generates a modern Bootstrap 5 skeleton placeholder card for an unrendered widget tile.
     *
     * @param {string} label Widget display title or fallback.
     * @returns {string} Accessible skeleton HTML markup.
     */
    function renderSkeleton(label = '') {
        const safeLabelHtml = label
            ? `<span class="fw-medium text-secondary text-truncate small">${escapeHtml(label)}</span>`
            : '<span class="placeholder col-6 rounded"></span>';

        return `
            <div class="card h-100 shadow-sm border-secondary-subtle widget-tile-skeleton"
                 aria-busy="true" aria-live="polite">
                <div class="card-header py-2 px-3 d-flex align-items-center justify-content-between bg-body-tertiary">
                    <div class="d-flex align-items-center gap-2 placeholder-glow w-50">
                        <i class="bi bi-grid text-secondary opacity-50" aria-hidden="true"></i>
                        ${safeLabelHtml}
                    </div>
                    <div class="placeholder-glow w-25 text-end">
                        <span class="placeholder col-4 rounded"></span>
                    </div>
                </div>
                <div class="card-body p-3 placeholder-glow d-flex flex-column justify-content-between h-100">
                    <div class="w-100">
                        <span class="placeholder col-12 mb-2 rounded py-2"></span>
                        <span class="placeholder col-8 mb-2 rounded"></span>
                        <span class="placeholder col-10 rounded"></span>
                    </div>
                    <div class="d-flex justify-content-center align-items-center py-4 my-auto">
                        <div class="spinner-border spinner-border-sm text-primary opacity-75" role="status">
                            <span class="visually-hidden">Loading widget...</span>
                        </div>
                    </div>
                    <div class="w-100 mt-auto">
                        <span class="placeholder col-4 rounded"></span>
                    </div>
                </div>
            </div>
        `;
    }

    /**
     * Renders a lightweight retry error state inside a failed widget tile container.
     *
     * @param {HTMLElement} contentEl Container element.
     * @param {string} moduleName Module machine name.
     * @param {number} relationId Relation primary key.
     */
    function renderErrorState(contentEl, moduleName, relationId) {
        contentEl.innerHTML = `
            <div class="card h-100 border-danger-subtle shadow-sm p-3 d-flex flex-column
                        align-items-center justify-content-center text-center">
                <i class="bi bi-exclamation-triangle text-danger fs-2 mb-2" aria-hidden="true"></i>
                <div class="small fw-semibold text-danger mb-2">${__t("Error loading widget")}</div>
                <button type="button" class="btn btn-sm btn-outline-secondary btn-retry-tile"
                        data-relation-id="${escapeHtml(relationId)}" data-module="${escapeHtml(moduleName)}">
                    <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i> ${__t("Retry")}
                </button>
            </div>
        `;

        const retryBtn = contentEl.querySelector('.btn-retry-tile');
        if (retryBtn) {
            retryBtn.addEventListener('click', (e) => {
                e.preventDefault();
                contentEl.innerHTML = renderSkeleton();
                fetchTile(moduleName, relationId, contentEl);
            }, { once: true });
        }
    }

    /**
     * Initializes downstream charts or map engines for the freshly loaded container.
     *
     * @param {HTMLElement} contentEl Freshly rendered tile DOM node.
     */
    function initTileEngines(contentEl) {
        if (typeof globalThis.AmmonlyChartWidgetEngine?.initAllCharts === 'function') {
            globalThis.AmmonlyChartWidgetEngine.initAllCharts(contentEl);
        }
        if (typeof globalThis.AmmonlyMapWidgetEngine?.initAllMaps === 'function') {
            globalThis.AmmonlyMapWidgetEngine.initAllMaps(contentEl);
        }
    }

    /**
     * Asynchronously loads single widget tile HTML and initializes charts on arrival.
     *
     * @param {string} moduleName Module machine name.
     * @param {number} relationId Relation primary key.
     * @param {HTMLElement} contentEl Tile content DOM node.
     * @returns {Promise<boolean>} True on success.
     */
    let currentBatchController = null;

    function abortAll() {
        if (currentBatchController) {
            try {
                currentBatchController.abort();
            } catch (err) {
                console.debug('[AmmonlyGridWidgetTileFetcher] Batch abort:', err);
            }
            currentBatchController = null;
        }
    }

    function buildWidgetRenderUrl(moduleName, relationId) {
        const rawUrl = `/api/v1/engine/${encodeURIComponent(moduleName)}/widget/` +
            `${encodeURIComponent(relationId)}/render`;
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
    }

    function buildTileFetchOptions(signal) {
        const domTier = document.querySelector(
            '.dashboard-section[data-tier], .engine-module-section[data-tier]'
        )?.dataset?.tier?.trim() || '';
        const headers = {
            'Accept': 'text/html',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': getCsrfToken(),
        };
        if (domTier) {
            headers['X-Admin-Tier'] = domTier;
        }
        return signal ? { headers, credentials: 'same-origin', signal } : { headers, credentials: 'same-origin' };
    }

    function notifyWidgetRendered(moduleName, relationId, contentEl) {
        if (typeof CustomEvent === 'function' && typeof contentEl.dispatchEvent === 'function') {
            contentEl.dispatchEvent(new CustomEvent('ammonly:widget-rendered', {
                bubbles: true,
                detail: { moduleName, relationId }
            }));
            return;
        }
        globalThis.AmmonlyWidgetManager?.rebindWidgetDragHandle?.(moduleName, contentEl);
    }

    async function fetchTile(moduleName, relationId, contentEl, signal = null) {
        if (!contentEl || signal?.aborted) {
            return false;
        }

        try {
            const url = buildWidgetRenderUrl(moduleName, relationId);
            const response = await globalThis.AmmonlyApiClient.raw(url, buildTileFetchOptions(signal));
            if (signal?.aborted || !contentEl.isConnected) {
                return false;
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const html = await response.text();
            if (signal?.aborted || !contentEl.isConnected) {
                return false;
            }
            contentEl.innerHTML = html;
            initTileEngines(contentEl);
            notifyWidgetRendered(moduleName, relationId, contentEl);
            return true;
        } catch (err) {
            const isAborted = err?.name === 'AbortError' || signal?.aborted || !contentEl.isConnected;
            if (!isAborted) {
                console.error(`Failed loading widget ${relationId} for ${moduleName}:`, err);
                renderErrorState(contentEl, moduleName, relationId);
            }
            return false;
        }
    }

    /**
     * Orchestrates parallel async fetching of multiple widget tiles concurrently.
     *
     * @param {string} moduleName Module machine name.
     * @param {Array<{relationId: number, contentEl: HTMLElement}>} tiles Array of tile descriptors.
     * @returns {Promise<PromiseSettledResult<boolean>[]>} Settled promises.
     */
    function fetchTilesParallel(moduleName, tiles) {
        abortAll();
        if (!Array.isArray(tiles) || tiles.length === 0) {
            return Promise.resolve([]);
        }

        const batchController = typeof AbortController === 'function' ? new AbortController() : null;
        currentBatchController = batchController;
        const signal = batchController?.signal || null;

        const promises = tiles.map((tile) => fetchTile(moduleName, tile.relationId, tile.contentEl, signal));
        return Promise.allSettled(promises).finally(() => {
            if (currentBatchController === batchController) {
                currentBatchController = null;
            }
        });
    }

    globalThis.AmmonlyWidgetTileFetcher = {
        renderSkeleton,
        fetchTile,
        fetchTilesParallel,
        abortAll
    };
})();
