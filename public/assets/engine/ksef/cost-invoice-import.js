/**
 * @license For full copyright and license information, please see the LICENSE.md file.
 *
 * CSP-safe multi-file Cost Invoice Import queue controller & Source Document verification panel hydrator.
 */
(function () {
    'use strict';

    if (globalThis.__ammonlyCostInvoiceImportBound) {
        return;
    }
    globalThis.__ammonlyCostInvoiceImportBound = true;

    const CONCURRENCY_LIMIT = 2;
    let stagedQueue = [];
    let isRunningBatch = false;

    function getModalEl() {
        return document.getElementById('modal-cost-invoice-import');
    }

    function getLabel(modalEl, attrName, fallback) {
        return (modalEl && modalEl.getAttribute(attrName)) || fallback;
    }

    function readFileAsDataUrl(file) {
        return new Promise(function (resolve, reject) {
            if (typeof file.dataBase64 === 'string' && file.dataBase64 !== '') {
                resolve(file.dataBase64);
                return;
            }
            const reader = new globalThis.FileReader();
            reader.onload = function () { resolve(String(reader.result || '')); };
            reader.onerror = function () { reject(new Error('Failed to read local file.')); };
            reader.readAsDataURL(file);
        });
    }

    function detectLocalMethodLabel(modalEl, fileName, apiItem) {
        const method = String(apiItem?.draft?.extraction_method || '');
        if (method.startsWith('local_xml') || /\.xml$/i.test(fileName)) {
            return getLabel(modalEl, 'data-lbl-method-xml', 'Local XML');
        }
        if (method.startsWith('local_pdf_')) {
            return getLabel(modalEl, 'data-lbl-method-pdf', 'Embedded XML (PDF)');
        }
        return apiItem?.used_local_parser
            ? getLabel(modalEl, 'data-lbl-method-xml', 'Local XML')
            : getLabel(modalEl, 'data-lbl-method-ai', 'AI Vision / OCR');
    }

    function clearChildren(el) {
        while (el && el.firstChild) { el.firstChild.remove(); }
    }

    function buildBadge(text, tone) {
        const span = document.createElement('span');
        span.className = 'badge bg-' + tone + '-subtle text-' + tone + '-emphasis';
        span.textContent = text;
        return span;
    }

    function renderQueueTable() {
        const modalEl = getModalEl();
        const tbody = document.getElementById('cost-invoice-import-queue-tbody');
        const countEl = document.getElementById('cost-invoice-queue-count');
        const startBtn = document.getElementById('btn-cost-invoice-start-import');
        if (!modalEl || !tbody) { return; }
        if (countEl) { countEl.textContent = String(stagedQueue.length); }
        if (startBtn) {
            startBtn.disabled = isRunningBatch || !stagedQueue.some(function (e) { return e.state === 'queued'; });
        }
        clearChildren(tbody);
        if (stagedQueue.length === 0) {
            const emptyTr = document.createElement('tr');
            const emptyTd = document.createElement('td');
            emptyTd.setAttribute('colspan', '4');
            emptyTd.className = 'text-center text-body-secondary py-3 small';
            emptyTd.textContent = '0';
            emptyTr.appendChild(emptyTd);
            tbody.appendChild(emptyTr);
            return;
        }
        stagedQueue.forEach(function (entry) { tbody.appendChild(buildQueueRow(entry)); });
    }

    function buildQueueRow(entry) {
        const tr = document.createElement('tr');
        const nameTd = document.createElement('td');
        nameTd.className = 'fw-medium small';
        nameTd.textContent = entry.file.name || 'invoice';
        tr.appendChild(nameTd);

        const methodTd = document.createElement('td');
        methodTd.appendChild(buildBadge(entry.methodLabel, entry.isLocal ? 'success' : 'primary'));
        tr.appendChild(methodTd);

        const statusTd = document.createElement('td');
        statusTd.appendChild(buildBadge(entry.statusText, entry.tone));
        if (entry.detailText) {
            const sub = document.createElement('div');
            sub.className = 'text-body-secondary small mt-1';
            sub.textContent = entry.detailText;
            statusTd.appendChild(sub);
        }
        tr.appendChild(statusTd);

        const actionTd = document.createElement('td');
        actionTd.className = 'text-end';
        if (entry.targetHref) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm btn-outline-primary js-cost-import-open-url';
            btn.setAttribute('data-target-href', entry.targetHref);
            btn.textContent = entry.actionLabel;
            actionTd.appendChild(btn);
        }
        tr.appendChild(actionTd);
        return tr;
    }

    function enqueueFiles(fileList) {
        const modalEl = getModalEl();
        if (!modalEl || !fileList || isRunningBatch) { return; }
        const maxFiles = Number.parseInt(modalEl.getAttribute('data-max-files') || '20', 10) || 20;
        Array.from(fileList).forEach(function (file) {
            if (stagedQueue.length >= maxFiles) { return; }
            const isXml = /\.xml$/i.test(file.name || '');
            stagedQueue.push({
                file: file, state: 'queued', isLocal: isXml,
                methodLabel: isXml
                    ? getLabel(modalEl, 'data-lbl-method-xml', 'Local XML')
                    : getLabel(modalEl, 'data-lbl-method-ai', 'AI Vision / OCR'),
                statusText: getLabel(modalEl, 'data-lbl-queued', 'Queued'),
                tone: 'secondary', detailText: '', targetHref: '', actionLabel: ''
            });
        });
        renderQueueTable();
    }

    function applyApiOutcomeToEntry(modalEl, entry, item) {
        entry.methodLabel = detectLocalMethodLabel(modalEl, entry.file.name || '', item);
        entry.isLocal = Boolean(item?.used_local_parser);
        if (item?.status === 'created') {
            entry.state = 'created';
            entry.tone = 'success';
            entry.statusText = getLabel(modalEl, 'data-lbl-created', 'Draft Ready');
            const invNo = item.draft?.invoice_number || item.internal_number || '';
            entry.detailText = invNo ? (invNo + ' (' + (item.draft?.grand_total || '') + ')') : '';
            entry.targetHref = item.edit_url || item.record_url || '';
            entry.actionLabel = getLabel(modalEl, 'data-lbl-open-draft', 'Verify Draft');
            return;
        }
        if (item?.status === 'duplicate_skipped') {
            entry.state = 'duplicate';
            entry.tone = 'warning';
            entry.statusText = getLabel(modalEl, 'data-lbl-duplicate', 'Duplicate Skipped');
            const dup = item.duplicate || {};
            entry.detailText = dup.internal_number || dup.invoice_number || dup.reason || '';
            entry.targetHref = dup.existing_id ? ('/cost-invoices/' + String(dup.existing_id)) : '';
            entry.actionLabel = getLabel(modalEl, 'data-lbl-open-existing', 'Open Existing');
            return;
        }
        entry.state = 'failed';
        entry.tone = 'danger';
        entry.statusText = getLabel(modalEl, 'data-lbl-failed', 'Failed');
        entry.detailText = String(item?.error || 'Import failed.');
    }

    async function processSingleQueuedEntry(modalEl, entry) {
        entry.state = 'processing';
        entry.tone = 'info';
        entry.statusText = getLabel(modalEl, 'data-lbl-processing', 'Reading...');
        renderQueueTable();
        try {
            const b64 = await readFileAsDataUrl(entry.file);
            const loc = (document.documentElement?.lang || 'en').slice(0, 2) === 'pl' ? 'pl' : 'en';
            const body = await globalThis.AmmonlyApiClient.post('/api/v1/cost-invoices/import', {
                locale: loc,
                files: [{ name: entry.file.name || 'invoice.pdf', mime_type: entry.file.type || '', data_base64: b64 }]
            });
            const item = body?.data?.items?.[0];
            const fallbackErr = globalThis.AmmonlyApiClient.extractError(body, 'Import failed.');
            applyApiOutcomeToEntry(modalEl, entry, item || { status: 'failed', error: fallbackErr });
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
            applyApiOutcomeToEntry(modalEl, entry, { status: 'failed', error: err?.message || 'Network error.' });
        }
    }

    async function runImportQueue() {
        const modalEl = getModalEl();
        const pending = (!modalEl || isRunningBatch)
            ? [] : stagedQueue.filter(function (e) { return e.state === 'queued'; });
        if (pending.length === 0) {
            return;
        }
        isRunningBatch = true;
        const progWrap = document.getElementById('cost-invoice-import-progress-wrap');
        const progBar = document.getElementById('cost-invoice-import-progress');
        const summaryEl = document.getElementById('cost-invoice-import-summary');
        progWrap?.classList.remove('d-none');
        summaryEl?.classList.add('d-none');
        let finished = 0;
        let cursor = 0;

        async function worker() {
            while (cursor < pending.length) {
                const idx = cursor++;
                await processSingleQueuedEntry(modalEl, pending[idx]);
                finished++;
                if (progBar) {
                    const pct = Math.round((finished / pending.length) * 100);
                    progBar.value = pct;
                    progBar.setAttribute('value', String(pct));
                }
                renderQueueTable();
            }
        }

        const workers = [];
        for (let i = 0; i < Math.min(CONCURRENCY_LIMIT, pending.length); i++) {
            workers.push(worker());
        }
        await Promise.all(workers);
        isRunningBatch = false;
        finalizeBatchSummary(modalEl, summaryEl);
        renderQueueTable();
        document.dispatchEvent(new CustomEvent('ammonly:grid:reload'));
    }

    function finalizeBatchSummary(modalEl, summaryEl) {
        if (!summaryEl) {
            return;
        }
        const created = stagedQueue.filter(function (e) { return e.state === 'created'; }).length;
        const duplicates = stagedQueue.filter(function (e) { return e.state === 'duplicate'; }).length;
        const failed = stagedQueue.filter(function (e) { return e.state === 'failed'; }).length;
        const tpl = getLabel(
            modalEl, 'data-lbl-summary',
            'Import finished: %created% created, %duplicates% duplicates skipped, %failed% failed.'
        );
        summaryEl.textContent = tpl.replace('%created%', String(created))
            .replace('%duplicates%', String(duplicates)).replace('%failed%', String(failed));
        summaryEl.className = 'alert alert-' + (failed > 0 ? 'warning' : 'success') + ' mb-0 small';
    }

    function hydrateVerificationPanel(panel) {
        if (!panel || panel.dataset?.hydrated === '1') { return; }
        if (panel.dataset) { panel.dataset.hydrated = '1'; }
        let meta = {};
        try { meta = JSON.parse(panel.getAttribute('data-extraction-meta') || '{}') || {}; }
        catch (err) { globalThis.AmmonlyDebug?.(err); }
        if (meta.whitelist_warning) { panel.querySelector('.js-cost-whitelist-warning')?.classList.remove('d-none'); }
        const lowFields = Array.isArray(meta.low_confidence_fields) ? meta.low_confidence_fields : [];
        if (lowFields.length > 0) {
            panel.querySelector('.js-cost-low-confidence-box')?.classList.remove('d-none');
            const list = panel.querySelector('.js-cost-low-confidence-list');
            lowFields.forEach(function (f) {
                const safe = String(f || '').replace(/[^a-z0-9_]/gi, '');
                if (safe) {
                    list?.appendChild(buildBadge(safe, 'warning'));
                    document.querySelector('[name="' + safe + '"]')?.classList?.add('border-warning');
                }
            });
        }
        loadSourceDocumentPreview(panel);
    }

    function loadSourceDocumentPreview(panel) {
        const docId = Number.parseInt(panel.getAttribute('data-source-doc-id') || '0', 10);
        const frame = panel.querySelector('.js-cost-source-preview-frame');
        if (!docId || !frame || !globalThis.AmmonlyApiClient?.get) { return; }
        globalThis.AmmonlyApiClient.get('/api/v1/documents/' + String(docId) + '/files')
            .then(function (body) {
                const files = Array.isArray(body?.data) ? body.data : (body?.data?.files || []);
                const first = files[0];
                if (!first) { return; }
                clearChildren(frame);
                const fallbackHref = '/documents/' + String(docId) + '/files/' + String(first.id) + '/download';
                const dlUrl = first.download_url || fallbackHref;
                const mime = String(first.mime_type || '').toLowerCase();
                if (mime.startsWith('image/')) {
                    const img = document.createElement('img');
                    img.src = dlUrl;
                    img.alt = first.original_name || 'Invoice scan';
                    img.className = 'img-fluid rounded border';
                    frame.appendChild(img);
                    return;
                }
                const link = document.createElement('a');
                link.href = dlUrl;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.className = 'btn btn-sm btn-outline-primary mb-2';
                link.textContent = first.original_name || ('Document #' + String(docId));
                frame.appendChild(link);
                if (mime === 'application/pdf') {
                    const obj = document.createElement('object');
                    obj.data = dlUrl;
                    obj.type = 'application/pdf';
                    obj.className = 'w-100 rounded border';
                    obj.setAttribute('height', '620');
                    frame.appendChild(obj);
                }
            })
            .catch(function (err) { globalThis.AmmonlyDebug?.(err); });
    }

    function executeOneClickCreateSupplier(btn) {
        const invId = Number.parseInt(btn.getAttribute('data-cost-invoice-id') || '0', 10);
        const feedback = document.getElementById('cost-supplier-create-feedback');
        if (!invId) { return; }
        btn.disabled = true;
        globalThis.AmmonlyApiClient.post('/api/v1/cost-invoices/' + String(invId) + '/create-supplier', {})
            .then(function (body) {
                btn.disabled = false;
                if (!feedback) { return; }
                if (!body?.success) {
                    feedback.className = 'alert alert-danger mb-0 small';
                    feedback.textContent = globalThis.AmmonlyApiClient.extractError(body, 'Failed to create supplier.');
                    return;
                }
                const supLabel = body.data?.supplier_name || 'Supplier';
                feedback.className = 'alert alert-success mb-0 small';
                feedback.textContent = supLabel + ' (#' + String(body.data?.supplier_id || '') + ')';
                btn.classList.add('d-none');
            })
            .catch(function (err) { globalThis.AmmonlyDebug?.(err); btn.disabled = false; });
    }

    function hydrateAllPanels() {
        document.querySelectorAll('.js-cost-invoice-verification-panel').forEach(hydrateVerificationPanel);
    }

    document.body.addEventListener('htmx:afterSwap', function (evt) {
        const target = evt.detail?.target;
        if (target && target.id === 'engine-modal-container') {
            const modalEl = target.querySelector('[data-cost-import-auto-show="1"]');
            if (modalEl) {
                stagedQueue = [];
                globalThis.bootstrap?.Modal?.getOrCreateInstance(modalEl)?.show();
            }
        }
        hydrateAllPanels();
    });

    document.addEventListener('click', function (evt) {
        const t = evt.target;
        if (!t || typeof t.closest !== 'function') {
            return;
        }
        if (t.closest('#btn-cost-invoice-start-import')) {
            evt.preventDefault();
            runImportQueue();
        } else if (t.closest('#btn-cost-invoice-clear-queue')) {
            evt.preventDefault();
            if (!isRunningBatch) {
                stagedQueue = [];
                renderQueueTable();
            }
        } else if (t.closest('.js-cost-import-open-url')) {
            evt.preventDefault();
            const href = t.closest('.js-cost-import-open-url').getAttribute('data-target-href') || '';
            if (href && globalThis.AmmonlySafeRedirector?.safeRedirect) {
                globalThis.AmmonlySafeRedirector.safeRedirect(href, '/cost-invoices');
            }
        } else if (t.closest('#btn-cost-invoice-create-supplier')) {
            evt.preventDefault();
            executeOneClickCreateSupplier(t.closest('#btn-cost-invoice-create-supplier'));
        }
    });

    document.addEventListener('change', function (evt) {
        if (evt.target?.id === 'input-cost-invoice-files') {
            enqueueFiles(evt.target.files);
            evt.target.value = '';
        }
    });
    document.addEventListener('dragover', function (evt) {
        if (evt.target?.closest?.('#cost-invoice-import-dropzone')) {
            evt.preventDefault();
        }
    });
    document.addEventListener('drop', function (evt) {
        if (evt.target?.closest?.('#cost-invoice-import-dropzone')) {
            evt.preventDefault();
            enqueueFiles(evt.dataTransfer?.files);
        }
    });

    hydrateAllPanels();
})();
