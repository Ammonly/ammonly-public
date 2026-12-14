/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * Interactive log table explorer: row expansion, correlation filtering, and Markdown report copy.
 */
(function () {
    'use strict';

    function setRowExpandedState(summaryRow, shouldExpand) {
        const targetId = summaryRow.dataset.logRowToggle;
        if (!targetId) {
            return;
        }
        const detailRow = document.getElementById(targetId);
        const toggleBtn = summaryRow.querySelector('[data-log-toggle-btn]');
        const chevron = summaryRow.querySelector('.debugging-chevron');
        if (toggleBtn) {
            toggleBtn.setAttribute('aria-expanded', shouldExpand ? 'true' : 'false');
        }
        if (chevron) {
            chevron.classList.toggle('bi-chevron-down', shouldExpand);
            chevron.classList.toggle('bi-chevron-right', !shouldExpand);
        }
        if (detailRow) {
            detailRow.classList.toggle('d-none', !shouldExpand);
        }
    }

    function isSummaryRowExpanded(toggleBtn, detailRow) {
        if (toggleBtn) {
            return toggleBtn.getAttribute('aria-expanded') === 'true';
        }
        return Boolean(detailRow && !detailRow.classList.contains('d-none'));
    }

    function toggleLogDetailRow(summaryRow) {
        const toggleBtn = summaryRow.querySelector('[data-log-toggle-btn]');
        const targetId = summaryRow.dataset.logRowToggle;
        const detailRow = targetId ? document.getElementById(targetId) : null;
        setRowExpandedState(summaryRow, !isSummaryRowExpanded(toggleBtn, detailRow));
    }

    function toggleAllDetailRows(toggleBtn) {
        const container = document.getElementById('log-viewer-container');
        if (!container) {
            return;
        }
        const rows = container.querySelectorAll('.debugging-log-row[data-log-row-toggle]');
        const shouldExpand = toggleBtn.dataset.expanded !== 'true';
        toggleBtn.dataset.expanded = shouldExpand ? 'true' : 'false';
        toggleBtn.setAttribute('aria-expanded', shouldExpand ? 'true' : 'false');

        rows.forEach((row) => {
            setRowExpandedState(row, shouldExpand);
        });
    }

    function submitFilterForm(form) {
        if (globalThis.htmx && typeof globalThis.htmx.trigger === 'function') {
            globalThis.htmx.trigger(form, 'submit');
            return;
        }
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        }
    }

    function applyCorrelationFilter(btn) {
        const form = document.getElementById('debugging-log-filter-form');
        if (!form) {
            return;
        }
        const field = btn.dataset.correlateField;
        const val = btn.dataset.correlateValue || '';
        const targetFile = btn.dataset.correlateFile;

        if (targetFile) {
            const fileInput = form.querySelector('[name="file"]');
            if (fileInput) {
                fileInput.value = targetFile;
            }
        }

        if (field) {
            const input = form.querySelector(`[name="${field}"]`);
            if (input) {
                input.value = val;
            }
        }
        const offsetInput = form.querySelector('[name="offset"]');
        if (offsetInput) {
            offsetInput.value = '0';
        }
        submitFilterForm(form);
    }

    function clearAllFilters() {
        const form = document.getElementById('debugging-log-filter-form');
        if (!form) {
            return;
        }
        ['level', 'error_id', 'session', 'ip', 'search'].forEach((name) => {
            const el = form.querySelector(`[name="${name}"]`);
            if (el) {
                el.value = '';
            }
        });
        submitFilterForm(form);
    }

    function buildMarkdownReport(entry) {
        const lines = [
            `### [${entry.type || 'LOG'}] ${entry.message || ''}`,
            `- **Timestamp:** \`${entry.timestamp || ''}\``,
            `- **Source File:** \`${entry.source_file || 'php_errors.log'}\``,
            `- **Location:** \`${entry.file || 'unknown'}:${entry.line || 0}\``,
            `- **Request:** \`${entry.request_method || 'CLI'} ${entry.request_uri || '/'}\``,
            `- **Client:** IP \`${entry.ip || '0.0.0.0'}\` | User \`${entry.user || 'guest'}\` | ` +
                `Session \`${entry.session || 'none'}\``
        ];
        if (entry.error_id) {
            lines.push(`- **Error ID:** \`${entry.error_id}\``);
        }
        if (entry.occurrences && entry.occurrences > 1) {
            lines.push(`- **Occurrences:** \`x${entry.occurrences}\``);
        }
        if (entry.context_json) {
            lines.push('', '#### Context JSON', '```json', entry.context_json, '```');
        }
        if (entry.trace) {
            lines.push('', '#### Stack Trace', '```text', entry.trace, '```');
        }
        return lines.join('\n');
    }

    function copyMarkdownToClipboard(btn) {
        const rawPayload = btn.dataset.copyLogMarkdown;
        if (!rawPayload || !globalThis.navigator?.clipboard) {
            return;
        }
        try {
            const entry = JSON.parse(rawPayload);
            const detailRow = btn.closest('.debugging-log-detail-row');
            if (detailRow) {
                const traceEl = detailRow.querySelector('[data-log-trace-box]');
                const ctxEl = detailRow.querySelector('[data-log-context-box]');
                if (traceEl && !entry.trace) {
                    entry.trace = traceEl.textContent || '';
                }
                if (ctxEl && !entry.context_json) {
                    entry.context_json = ctxEl.textContent || '';
                }
            }
            const markdown = buildMarkdownReport(entry);
            globalThis.navigator.clipboard.writeText(markdown).then(() => {
                const msg = btn.dataset.copiedLabel || 'Copied log report to clipboard.';
                if (globalThis.AmmToast && typeof globalThis.AmmToast.success === 'function') {
                    globalThis.AmmToast.success(msg);
                }
            });
        } catch (err) {
            if (globalThis.console && typeof globalThis.console.warn === 'function') {
                globalThis.console.warn('Could not copy log markdown:', err);
            }
        }
    }

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const copyBtn = target.closest('[data-copy-log-markdown]');
        if (copyBtn) {
            event.stopPropagation();
            copyMarkdownToClipboard(copyBtn);
            return;
        }

        const correlateBtn = target.closest('[data-correlate-field]');
        if (correlateBtn) {
            event.stopPropagation();
            applyCorrelationFilter(correlateBtn);
            return;
        }

        const clearBtn = target.closest('[data-clear-log-filters]');
        if (clearBtn) {
            event.preventDefault();
            clearAllFilters();
            return;
        }

        const toggleAllBtn = target.closest('[data-log-toggle-all]');
        if (toggleAllBtn) {
            event.preventDefault();
            toggleAllDetailRows(toggleAllBtn);
            return;
        }

        const rowToggleBtn = target.closest('[data-log-toggle-btn]');
        if (rowToggleBtn) {
            event.preventDefault();
            const parentRow = rowToggleBtn.closest('.debugging-log-row[data-log-row-toggle]');
            if (parentRow) {
                toggleLogDetailRow(parentRow);
            }
            return;
        }

        if (target.closest('a, button, input, select, label')) {
            return;
        }

        const summaryRow = target.closest('.debugging-log-row[data-log-row-toggle]');
        if (summaryRow) {
            toggleLogDetailRow(summaryRow);
        }
    });

    document.addEventListener('change', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        const form = document.getElementById('debugging-log-filter-form');
        if (!form) {
            return;
        }
        if (target.matches('[data-log-auto-submit="true"]')) {
            submitFilterForm(form);
            return;
        }
        if (target.matches('[data-log-limit-select="true"]') && target instanceof HTMLSelectElement) {
            const limitInput = form.querySelector('[name="limit"]');
            const offsetInput = form.querySelector('[name="offset"]');
            if (limitInput) {
                limitInput.value = target.value;
            }
            if (offsetInput) {
                offsetInput.value = '0';
            }
            submitFilterForm(form);
        }
    });

    function registerScopedKeydown(scopeId, handler) {
        if (globalThis.AmmonlyKeyboardManager?.registerScoped) {
            globalThis.AmmonlyKeyboardManager.registerScoped(scopeId, handler);
            return;
        }
        const docRef = globalThis.document;
        docRef?.addEventListener?.('keydown', handler);
    }

    registerScopedKeydown('debugging_log_explorer_tabs', (event) => {
        const target = event.target instanceof HTMLElement ? event.target : null;
        if (!target || target.getAttribute('role') !== 'tab') {
            return;
        }
        const tablist = target.closest('[role="tablist"]');
        if (!tablist) {
            return;
        }
        const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
        const idx = tabs.indexOf(target);
        if (idx === -1 || tabs.length === 0) {
            return;
        }
        let nextIdx = -1;
        if (event.key === 'ArrowRight') {
            nextIdx = (idx + 1) % tabs.length;
        } else if (event.key === 'ArrowLeft') {
            nextIdx = (idx - 1 + tabs.length) % tabs.length;
        } else if (event.key === 'Home') {
            nextIdx = 0;
        } else if (event.key === 'End') {
            nextIdx = tabs.length - 1;
        }
        if (nextIdx !== -1 && tabs[nextIdx] instanceof HTMLElement) {
            event.preventDefault();
            tabs.forEach((tab, i) => tab.setAttribute('tabindex', i === nextIdx ? '0' : '-1'));
            tabs[nextIdx].focus();
        }
    });
})();
