/**
 * @license For full copyright and license information, please see the LICENSE.md file.
 * @file public/assets/engine/workflow_suite.js
 * @description Compact Workflow Summary (Metadata Ribbon, Pipeline Rows, Filterable 5-Column Mapped Fields),
 *              Execution Trace & Replay Inspector, PinData, Blueprints, and 7-Step Wizard Controller.
 */

(function () {
    'use strict';
    if (globalThis.__ammonlyWorkflowSuiteInitialized) { return; }
    globalThis.__ammonlyWorkflowSuiteInitialized = true;

    const esc = (val) => String(val ?? '').replaceAll('&', '&amp;').replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;').replaceAll('"', '&quot;').replaceAll("'", '&#039;');
    const byId = (id) => document.getElementById(id);
    const setTxt = (id, text) => { const el = byId(id); if (el) { el.textContent = text; } };
    const setHtml = (id, html) => { const el = byId(id); if (el) { el.innerHTML = html; } };
    const valOf = (id, def = '') => byId(id)?.value || def;
    const onClk = (id, fn) => byId(id)?.addEventListener('click', fn);

    let cachedMappings = [];
    let activeModuleFilter = '';
    let activeSearchQuery = '';

    const resolveBasePath = () => byId('view-tree-container-workflows')?.dataset.basePath
        || document.body?.dataset?.basePath || '';
    const resolveManagerUrl = (wfId) => `${byId('view-tree-container-workflows')?.dataset.routeUrl
        || `${resolveBasePath()}/automation/workflows`}?view_mode=tree&workflow_id=${encodeURIComponent(String(wfId))}`;
    const getSummaryWorkflowId = () => Number.parseInt(byId('workflow-summary-root')?.dataset.workflowId || '0', 10);
    const getMonitorWorkflowId = () => Number.parseInt(byId('workflow-monitor-root')?.dataset.workflowId || '0', 10);

    const apiFetch = async (url, options = {}) => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const headers = {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
            ...(options.headers || {}),
        };
        return (await globalThis.fetch(url, { ...options, headers })).json();
    };
    const postJson = (url, payload) => apiFetch(url, {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload || {}),
    });
    const safeRun = async (label, fn) => { try { await fn(); } catch (err) { globalThis.console.warn(label, err); } };

    function renderSummaryRibbon(d) {
        const top = d.topology || {};
        const sched = d.schedule || {};
        const wm = d.watermark_scope || {};
        setTxt('wf-sum-topology', `${top.source_tier || 'CRM'} <-> ${top.target_tier || 'HELPDESK'}`);
        setTxt('wf-sum-direction-label', `(${top.conflict_resolution || 'crm_wins'})`);
        setTxt('wf-sum-trigger', sched.trigger_type || 'after_save');
        const freqDetail = `${sched.execution_frequency || 'always'} · ${sched.sync_interval_minutes || 5}m`;
        setTxt('wf-sum-schedule-detail', freqDetail);
        setTxt('wf-sum-watermark-mode', wm.mode || 'new_only');
        setTxt('wf-sum-watermark-detail', wm.label || 'Delta');
        setTxt('wf-sum-runs-count', `${sched.total_runs ?? 0} runs`);
        setTxt('wf-sum-last-run', sched.last_run_at ? `(${sched.last_run_at})` : '(never)');

        const hc = d.health_check || {};
        const isHealthy = hc.is_valid !== false;
        const healthEl = byId('wf-sum-health-badge');
        if (healthEl) {
            healthEl.className = `badge ${isHealthy ? 'bg-success-lt text-success' : 'bg-danger-lt text-danger'}`;
            healthEl.textContent = isHealthy ? 'DAG: Valid' : `DAG: ${hc.warning_count || 1} warn`;
        }
        const stg = d.settings || {};
        setTxt('wf-sum-error-policy', `Policy: ${stg.on_error || 'stop'} (${stg.retry_count ?? 0})`);
        setTxt('wf-sum-pinned-badge', `PinData: ${Object.keys(d.pin_data || {}).length}`);
    }

    function normalizeMappingEntry(m) {
        const srcMod = String(m.source_module || '').trim();
        const dstMod = String(m.target_module || srcMod).trim();
        const dir = String(m.direction || 'bidirectional').toLowerCase();
        const arrow = dir.includes('bi') ? '<->' : '->';
        const modPair = (srcMod && dstMod && srcMod !== dstMod)
            ? `${srcMod} ${arrow} ${dstMod}`
            : (srcMod || dstMod || 'module');
        const shortGroup = srcMod.includes('.') ? srcMod.split('.').pop() : (srcMod || 'other');
        return {
            modulePair: modPair,
            moduleGroup: shortGroup,
            sourceField: String(m.source_field || ''),
            targetField: String(m.target_field || m.source_field || ''),
            arrow,
            direction: dir,
            transform: String(m.transform || 'direct'),
            description: String(m.description || ''),
        };
    }

    function resolveSummaryMappings(d, scripts) {
        const raw = (Array.isArray(d.field_mappings) && d.field_mappings.length > 0)
            ? d.field_mappings
            : scripts.flatMap((s) => (s.field_mappings || []).map((m) => ({
                ...m,
                source_module: m.source_module || s.source_module,
                target_module: m.target_module || s.target_module,
            })));
        return raw.map(normalizeMappingEntry);
    }

    function renderMappingsFilterPills() {
        const pillsBox = byId('wf-mappings-module-pills');
        if (!pillsBox) { return; }
        const counts = new Map();
        for (const item of cachedMappings) {
            counts.set(item.moduleGroup, (counts.get(item.moduleGroup) || 0) + 1);
        }
        if (counts.size <= 1) {
            pillsBox.innerHTML = '';
            return;
        }
        const pills = [`<button type="button" class="btn btn-xs ${
            activeModuleFilter === '' ? 'btn-primary' : 'btn-ghost-secondary'
        } js-wf-map-mod-pill" data-mod="">All (${cachedMappings.length})</button>`];
        for (const [mod, count] of counts.entries()) {
            const cls = activeModuleFilter === mod ? 'btn-primary' : 'btn-ghost-secondary';
            pills.push(`<button type="button" class="btn btn-xs ${cls} js-wf-map-mod-pill" `
                + `data-mod="${esc(mod)}">${esc(mod)} (${count})</button>`);
        }
        pillsBox.innerHTML = pills.join('');
        pillsBox.querySelectorAll('.js-wf-map-mod-pill').forEach((btn) => {
            btn.addEventListener('click', () => {
                activeModuleFilter = btn.dataset.mod || '';
                renderMappingsFilterPills();
                renderFilteredMappingsRows();
            });
        });
    }

    function renderFilteredMappingsRows() {
        const q = activeSearchQuery.trim().toLowerCase();
        const filtered = cachedMappings.filter((m) => {
            if (activeModuleFilter !== '' && m.moduleGroup !== activeModuleFilter) { return false; }
            if (q === '') { return true; }
            const hay = [m.modulePair, m.sourceField, m.targetField, m.transform, m.description]
                .join(' ').toLowerCase();
            return hay.includes(q);
        });
        setTxt('wf-mappings-count-badge', `${filtered.length} / ${cachedMappings.length} fields`);

        if (filtered.length === 0) {
            setHtml('wf-summary-mappings-tbody', `<tr><td colspan="5" class="text-secondary small py-3 text-center">
                No field mappings match the current filter.</td></tr>`);
            return;
        }
        setHtml('wf-summary-mappings-tbody', filtered.map((m) => {
            const isBi = m.direction.includes('bi');
            const dirCls = isBi ? 'bg-azure-lt text-azure' : 'bg-secondary-lt text-secondary';
            const fieldMap = m.sourceField === m.targetField
                ? `<code>${esc(m.sourceField)}</code>`
                : `<code>${esc(m.sourceField)}</code> <span class="text-secondary">${esc(m.arrow)}</span> `
                  + `<code>${esc(m.targetField)}</code>`;
            return `<tr>
                <td><code class="small text-primary">${esc(m.modulePair)}</code></td>
                <td>${fieldMap}</td>
                <td><span class="badge ${dirCls}">${esc(m.direction)}</span></td>
                <td><span class="badge bg-purple-lt text-purple">${esc(m.transform)}</span></td>
                <td class="small text-secondary wf-col-desc">${esc(m.description)}</td>
            </tr>`;
        }).join(''));
    }

    function renderSummaryDetailsLists(d) {
        const mechs = Array.isArray(d.special_mechanisms) ? d.special_mechanisms : [];
        setHtml('wf-summary-mechanisms-list', mechs.length > 0
            ? mechs.map((m) => {
                const cls = m.enabled ? 'bg-success-lt text-success' : 'bg-secondary-lt text-secondary opacity-75';
                const icon = m.enabled ? 'bi-check2' : 'bi-dash';
                return `<span class="badge ${cls}" title="${esc(m.description || '')}">
                    <i class="bi ${icon} me-1" aria-hidden="true"></i>${esc(m.title)}</span>`;
            }).join('')
            : '<span class="small text-secondary">Standard CRUD rules</span>');

        const rules = d.filter_conditions?.rules || [];
        setHtml('wf-summary-conditions-box', rules.length > 0
            ? rules.map((r) => `<code class="small px-1 py-0 border rounded bg-body-tertiary">${esc(r.field)} ${
                esc(r.operator)
            } "${esc(r.value)}"</code>`).join('')
            : '<span class="text-secondary">special_access = 1</span>');

        const nodes = Array.isArray(d.nodes_summary) ? d.nodes_summary : [];
        const renderNodeBadge = (n) => {
            const tone = n.is_pinned ? 'bg-warning-lt text-warning' : 'bg-info-lt text-info';
            const pinTag = n.is_pinned ? ' [PIN]' : '';
            return `<span class="badge ${tone}">#${esc(n.id)} ${esc(n.label || n.type)}${pinTag}</span>`;
        };
        setHtml('wf-summary-nodes-badges', nodes.length > 0
            ? nodes.map(renderNodeBadge).join('')
            : '<span class="text-secondary">0 nodes</span>');
    }

    function renderSummaryData(d) {
        renderSummaryRibbon(d);
        globalThis.AmmonlyWorkflowsManager?.applySummaryState?.(d);

        const scripts = (Array.isArray(d.scripts_pipeline) && d.scripts_pipeline.length > 0)
            ? d.scripts_pipeline : (d.all_available_scripts || []);
        setTxt('wf-scripts-count-badge', `${scripts.length} step(s)`);
        setHtml('wf-summary-scripts-grid', scripts.length > 0
            ? scripts.map((s, idx) => `<div class="py-1 px-2 border rounded bg-body-tertiary d-flex
                align-items-center justify-content-between gap-2" title="${esc(s.description || '')}">
                <div class="d-flex align-items-center gap-2 min-w-0">
                    <span class="badge bg-primary-lt text-primary flex-shrink-0">#${idx + 1}</span>
                    <span class="fw-medium small text-truncate">${esc(s.title || s.script_key)}</span>
                </div>
                <code class="small text-secondary flex-shrink-0">${esc(s.script_key)}</code></div>`).join('')
            : '<div class="small text-secondary">Declarative DAG workflow (no external sync scripts)</div>');

        renderSummaryDetailsLists(d);
        cachedMappings = resolveSummaryMappings(d, scripts);
        activeModuleFilter = '';
        renderMappingsFilterPills();
        renderFilteredMappingsRows();
    }

    const loadSummary = () => safeRun('Workflow summary load warning:', async () => {
        const workflowId = getSummaryWorkflowId();
        if (!workflowId) { return; }
        const json = await apiFetch(`/api/v1/workflows/${workflowId}/summary`);
        if (json?.data) { renderSummaryData(json.data); }
    });

    function bindSummaryTabControls() {
        const searchEl = byId('wf-mappings-search');
        searchEl?.addEventListener('input', () => {
            activeSearchQuery = searchEl.value || '';
            renderFilteredMappingsRows();
        });
        onClk('btn-wf-test-replay-now', () => safeRun('Replay trigger error:', async () => {
            const workflowId = getSummaryWorkflowId();
            if (workflowId) { await postJson(`/api/v1/workflows/${workflowId}/replay/0`, { record_id: 1 }); }
            await loadSummary();
            globalThis.AmmonlyWorkflowsManager?.switchPane?.('monitor');
        }));
    }

    const initSummaryTab = () => {
        const rootEl = byId('workflow-summary-root');
        if (!rootEl) { return; }
        if (rootEl.dataset.bound !== '1') {
            rootEl.dataset.bound = '1';
            bindSummaryTabControls();
        }
        if (getSummaryWorkflowId() > 0) { loadSummary(); }
    };

    function renderTraceNodeCard(nodeId, n) {
        const steps = Array.isArray(n.steps_executed) ? n.steps_executed : [];
        const diffs = n.mapped_fields_diff ? Object.entries(n.mapped_fields_diff) : [];
        const isPinned = Boolean(n.pinned_data_used);
        const outSnap = esc(JSON.stringify(n.output_snapshot || { id: 1, pinned_node: nodeId }));
        const pinBtnCls = isPinned ? 'btn-warning' : 'btn-outline-warning';
        const nodeTitle = esc(n.script_key || n.node_type || 'node');
        const diffsHtml = diffs.length > 0 ? `<div class="mt-2 pt-2 border-top small font-monospace">${
            diffs.map(([field, df]) => `<div>${esc(field)} -&gt; ${esc(df.target_field)}: ${
                esc(JSON.stringify(df.to))
            }</div>`).join('')
        }</div>` : '';
        return `<div class="p-3 border rounded mb-2 bg-body">
            <div class="d-flex align-items-center justify-content-between mb-1 flex-wrap gap-1">
                <span class="fw-bold small">Node #${esc(nodeId)} (${nodeTitle})</span>
                <div class="d-flex align-items-center gap-1">
                    <button type="button" class="btn btn-xs ${pinBtnCls} js-wf-pin-node-btn"
                        data-node-id="${esc(nodeId)}" data-pinned="${isPinned ? '1' : '0'}"
                        data-snapshot="${outSnap}" title="Pin or Unpin node output (n8n PinData)"
                        aria-label="Pin or Unpin node output">
                        <i class="bi bi-pin-angle-fill" aria-hidden="true"></i> ${isPinned ? 'Unpin' : 'Pin Data'}
                    </button>
                    <span class="badge bg-success-lt text-success">${esc(n.status || 'success')} (${
                        Number(n.duration_ms || 0)
                    } ms)</span></div></div>
            ${steps.map((st) => `<div class="small text-secondary">* <strong>${
                esc(st.step)
            }</strong>: ${esc(st.detail)}</div>`).join('')}${diffsHtml}</div>`;
    }

    function parsePinButtonSnapshot(btn) {
        if (btn.dataset.pinned === '1' || !btn.dataset.snapshot) { return null; }
        try { return JSON.parse(btn.dataset.snapshot); } catch (err) {
            globalThis.console.warn('Snapshot parse fallback:', err);
            return { pinned: true };
        }
    }

    function renderTraceInspector(traceObj, label) {
        setTxt('wf-inspector-trace-title', label || 'Step-by-Step Execution Trace');
        const nodeExecs = traceObj?.node_executions || {};
        const keys = Object.keys(nodeExecs);
        if (keys.length === 0) {
            setHtml('wf-inspector-trace-body', `<div class="p-2 border rounded bg-body-tertiary font-monospace
                small">${esc(JSON.stringify(traceObj || {}, null, 2))}</div>`);
            return;
        }
        setHtml('wf-inspector-trace-body', keys.map((id) => renderTraceNodeCard(id, nodeExecs[id] || {})).join(''));
        byId('wf-inspector-trace-body')?.querySelectorAll('.js-wf-pin-node-btn').forEach((btn) => {
            btn.addEventListener('click', () => safeRun('PinData update error:', async () => {
                const workflowId = getMonitorWorkflowId();
                if (!workflowId) { return; }
                await postJson(`/api/v1/workflows/${workflowId}/pin-data`, {
                    node_id: btn.dataset.nodeId || '', pin_data: parsePinButtonSnapshot(btn),
                });
                const res = await postJson(`/api/v1/workflows/${workflowId}/replay/0`, { record_id: 1 });
                if (res?.data?.trace) { renderTraceInspector(res.data.trace, 'Execution Trace (PinData Updated)'); }
            }));
        });
    }

    const loadMonitor = () => safeRun('Monitor load warning:', async () => {
        const workflowId = getMonitorWorkflowId();
        const tbody = workflowId ? byId('wf-monitor-runs-tbody') : null;
        if (!tbody) { return; }
        const json = await apiFetch(`/api/v1/workflows/${workflowId}/monitor`);
        const runs = json?.data?.runs || [];
        setTxt('wf-monitor-runs-badge', String(runs.length));
        if (runs.length === 0) {
            tbody.innerHTML = `<tr><td colspan="5" class="text-secondary small py-3 text-center">
                No runs recorded yet.</td></tr>`;
            return;
        }
        tbody.innerHTML = runs.map((r, idx) => `<tr class="cursor-pointer js-wf-run-row" data-run-idx="${idx}">
            <td><code>#${esc(r.id)}</code></td>
            <td><span class="badge bg-secondary-lt">${esc(r.trigger_type)}</span></td>
            <td><span class="badge bg-success-lt text-success">${esc(r.status)}</span></td>
            <td class="small text-secondary">${Number(r.execution_time_ms || 0)} ms</td>
            <td class="text-end"><button type="button" class="btn btn-xs btn-outline-primary js-wf-replay-btn"
                data-run-id="${esc(r.id)}" title="Replay run" aria-label="Replay run">
                <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Replay</button></td></tr>`).join('');
        tbody.querySelectorAll('.js-wf-run-row').forEach((row) => row.addEventListener('click', () => {
            const r = runs[Number(row.dataset.runIdx || 0)];
            if (r) { renderTraceInspector(r.context_snapshot_decoded || {}, `Execution Trace #${r.id}`); }
        }));
        tbody.querySelectorAll('.js-wf-replay-btn').forEach((btn) => btn.addEventListener('click', (ev) => {
            ev.stopPropagation();
            safeRun('Replay error:', async () => {
                const runId = Number(btn.dataset.runId || 0);
                const res = await postJson(`/api/v1/workflows/${workflowId}/replay/${runId}`, {});
                if (res?.data?.trace) {
                    renderTraceInspector(res.data.trace, `Replayed Trace (from #${runId})`);
                    await loadMonitor();
                }
            });
        }));
        renderTraceInspector(runs[0].context_snapshot_decoded || {}, `Execution Trace #${runs[0].id}`);
    });

    const initMonitorTab = () => {
        const rootEl = byId('workflow-monitor-root');
        if (!rootEl) { return; }
        if (rootEl.dataset.bound !== '1') {
            rootEl.dataset.bound = '1';
            onClk('btn-wf-monitor-refresh', loadMonitor);
            onClk('btn-wf-monitor-simulate', () => safeRun('Simulation error:', async () => {
                const workflowId = getMonitorWorkflowId();
                if (!workflowId) { return; }
                const res = await postJson(`/api/v1/workflows/${workflowId}/replay/0`, { record_id: 1 });
                if (res?.data?.trace) { renderTraceInspector(res.data.trace, 'Live Test Execution Trace'); }
                await loadMonitor();
            }));
        }
        if (getMonitorWorkflowId() > 0) { loadMonitor(); }
    };

    const loadWorkflow = async (workflowId) => {
        const id = Number.parseInt(String(workflowId || '0'), 10);
        if (!id) { return; }
        if (byId('workflow-summary-root')) { byId('workflow-summary-root').dataset.workflowId = String(id); }
        if (byId('workflow-monitor-root')) { byId('workflow-monitor-root').dataset.workflowId = String(id); }
        await Promise.all([loadSummary(), loadMonitor()]);
    };

    const bootAll = () => {
        initSummaryTab();
        initMonitorTab();
        globalThis.AmmonlyWorkflowWizard?.initWizardBoard?.();
    };
    globalThis.AmmonlyWorkflowSuite = {
        loadWorkflow, refreshSummary: loadSummary, refreshMonitor: loadMonitor, bootAll,
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootAll);
    } else { bootAll(); }
    document.addEventListener('htmx:afterSettle', bootAll);
})();
