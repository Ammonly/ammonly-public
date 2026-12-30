/**
 * @license For full copyright and license information, please see the LICENSE.md file.
 *
 * CSP-safe controller for centered KSeF 2.0 Synchronization & QR Verification modals.
 */
(function () {
    'use strict';

    if (globalThis.__ammonlyKsefModalsBound) {
        return;
    }
    globalThis.__ammonlyKsefModalsBound = true;

    let activeStream = null;
    let scanTimer = null;

    function stopCameraStream() {
        if (scanTimer) {
            globalThis.clearInterval(scanTimer);
            scanTimer = null;
        }
        if (activeStream) {
            activeStream.getTracks().forEach(function (t) { t.stop(); });
            activeStream = null;
        }
    }

    function showBootstrapModal(modalEl) {
        if (!modalEl || !globalThis.bootstrap || !globalThis.bootstrap.Modal) {
            return;
        }
        const instance = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl);
        modalEl.addEventListener('hidden.bs.modal', stopCameraStream, { once: true });
        instance.show();
    }

    function updateStepVisuals(stepLimit, isFailed) {
        const bar = document.getElementById('ksef-sync-progress-bar');
        if (bar) {
            const pct = Math.max(0, Math.min(100, stepLimit * 25));
            bar.value = pct;
            bar.setAttribute('value', String(pct));
        }
        document.querySelectorAll('#ksef-sync-steps [data-ksef-step]').forEach(function (li) {
            const num = Number.parseInt(li.getAttribute('data-ksef-step') || '0', 10);
            const icon = li.querySelector('i');
            if (!icon) {
                return;
            }
            if (isFailed && num === stepLimit) {
                icon.className = 'bi bi-x-circle-fill text-danger';
            } else if (num <= stepLimit) {
                icon.className = 'bi bi-check-circle-fill text-success';
            } else {
                icon.className = 'bi bi-circle text-secondary';
            }
        });
    }

    function setAlertMessage(el, cssType, text) {
        if (!el) {
            return;
        }
        el.className = 'alert alert-' + cssType + ' mb-0 mt-2 small';
        el.textContent = text;
    }

    function formatSyncSummary(data) {
        if (data.ksef_number) {
            return 'KSeF: ' + data.ksef_number;
        }
        if (typeof data.imported_count === 'number') {
            return 'Imported: ' + data.imported_count + ' | Skipped: ' + (data.skipped_count || 0);
        }
        return 'Accepted: ' + (data.accepted_count || 0) + ' / ' + (data.processed_count || 0);
    }

    function executeKsefSync(btn) {
        const modalEl = document.getElementById('modal-ksef-sync');
        if (!modalEl) {
            return;
        }
        const mod = modalEl.getAttribute('data-ksef-module') || 'invoices';
        const invIdRaw = modalEl.getAttribute('data-ksef-invoice-id') || '';
        const sidRaw = modalEl.getAttribute('data-ksef-structure-id') || '';
        const sub3El = document.getElementById('ksef-sync-include-subject3');
        const alertEl = document.getElementById('ksef-sync-result-alert');

        const payload = {
            module: mod,
            include_subject3: Boolean(sub3El?.checked)
        };
        if (invIdRaw !== '' && Number.parseInt(invIdRaw, 10) > 0) {
            payload.invoice_id = Number.parseInt(invIdRaw, 10);
        }
        if (sidRaw !== '' && Number.parseInt(sidRaw, 10) > 0) {
            payload.structure_id = Number.parseInt(sidRaw, 10);
        }

        btn.disabled = true;
        updateStepVisuals(1, false);
        const stepTimer = globalThis.setTimeout(function () { updateStepVisuals(2, false); }, 250);

        globalThis.AmmonlyApiClient.post('/api/v1/ksef/sync', payload)
            .then(function (body) {
                globalThis.clearTimeout(stepTimer);
                btn.disabled = false;
                if (!body?.success) {
                    updateStepVisuals(3, true);
                    const errMsg = globalThis.AmmonlyApiClient.extractError(body, 'KSeF synchronization failed.');
                    setAlertMessage(alertEl, 'danger', errMsg);
                    return;
                }
                updateStepVisuals(4, false);
                setAlertMessage(alertEl, 'success', formatSyncSummary(body.data || {}));
                document.dispatchEvent(new CustomEvent('ammonly:grid:reload'));
            })
            .catch(function (err) {
                globalThis.AmmonlyDebug?.(err);
                globalThis.clearTimeout(stepTimer);
                btn.disabled = false;
                updateStepVisuals(3, true);
                setAlertMessage(alertEl, 'danger', err?.message || 'KSeF synchronization failed.');
            });
    }

    function applyScannedQrValue(val) {
        const trimmed = String(val || '').trim();
        if (!trimmed) {
            return;
        }
        const targetId = trimmed.includes('/certificate/')
            ? 'input-ksef-qr-code-ii'
            : 'input-ksef-qr-code-i';
        const input = document.getElementById(targetId);
        if (input) {
            input.value = trimmed;
        }
    }

    function renderQrSuccessState(data, boxEl, txtEl, linkWrap, openBtn) {
        boxEl.className = 'alert alert-success mb-0 small';
        const ksefPart = data.ksef_number ? (' | KSeF: ' + data.ksef_number) : '';
        txtEl.textContent = 'Status: ' + (data.status || 'verified') + ksefPart + ' | NIP: ' + (data.seller_nip || '');
        if (!linkWrap) {
            return;
        }
        if (data.record_id && data.matched_module && openBtn) {
            const slug = data.matched_module === 'invoices' ? '/invoices/' : '/cost-invoices/';
            openBtn.setAttribute('data-target-href', slug + encodeURIComponent(String(data.record_id)));
            linkWrap.classList.remove('d-none');
        } else {
            linkWrap.classList.add('d-none');
        }
    }

    function executeQrVerify(btn) {
        const qr1El = document.getElementById('input-ksef-qr-code-i');
        const qr2El = document.getElementById('input-ksef-qr-code-ii');
        const stubEl = document.getElementById('input-ksef-qr-offline-stub');
        const boxEl = document.getElementById('ksef-qr-result-box');
        const txtEl = document.getElementById('ksef-qr-result-text');
        const linkWrap = document.getElementById('ksef-qr-open-link-wrap');
        const openBtn = document.getElementById('btn-ksef-qr-open-record');

        if (!qr1El || !boxEl || !txtEl) {
            return;
        }
        btn.disabled = true;

        globalThis.AmmonlyApiClient.post('/api/v1/ksef/qr-verify', {
            qr_code_i_url: qr1El.value.trim(),
            qr_code_ii_url: qr2El ? qr2El.value.trim() : '',
            register_offline_stub: Boolean(!stubEl || stubEl.checked)
        })
            .then(function (body) {
                btn.disabled = false;
                if (!body?.success) {
                    boxEl.className = 'alert alert-danger mb-0 small';
                    txtEl.textContent = globalThis.AmmonlyApiClient.extractError(
                        body,
                        'Invalid or unverifiable KSeF QR code.'
                    );
                    linkWrap?.classList.add('d-none');
                    return;
                }
                renderQrSuccessState(body.data || {}, boxEl, txtEl, linkWrap, openBtn);
                document.dispatchEvent(new CustomEvent('ammonly:grid:reload'));
            })
            .catch(function (err) {
                globalThis.AmmonlyDebug?.(err);
                btn.disabled = false;
                boxEl.className = 'alert alert-danger mb-0 small';
                txtEl.textContent = err?.message || 'Network error while verifying KSeF QR code.';
            });
    }

    function toggleQrCamera() {
        const camBox = document.getElementById('ksef-qr-camera-box');
        const videoEl = document.getElementById('ksef-qr-video');
        if (!camBox || !videoEl) {
            return;
        }
        if (activeStream) {
            stopCameraStream();
            camBox.classList.add('d-none');
            return;
        }
        if (!navigator.mediaDevices?.getUserMedia || !('BarcodeDetector' in globalThis)) {
            return;
        }
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
            .then(function (stream) {
                activeStream = stream;
                videoEl.srcObject = stream;
                videoEl.play();
                camBox.classList.remove('d-none');
                const detector = new globalThis.BarcodeDetector({ formats: ['qr_code'] });
                scanTimer = globalThis.setInterval(function () {
                    detector.detect(videoEl).then(function (codes) {
                        if (codes && codes.length > 0 && codes[0].rawValue) {
                            applyScannedQrValue(codes[0].rawValue);
                            stopCameraStream();
                            camBox.classList.add('d-none');
                        }
                    }).catch(function (err) { globalThis.AmmonlyDebug?.(err); });
                }, 400);
            })
            .catch(function (err) {
                globalThis.AmmonlyDebug?.(err);
                camBox.classList.add('d-none');
            });
    }

    function decodeQrImageFile(fileInput) {
        if (!fileInput.files?.[0] || !('BarcodeDetector' in globalThis)) {
            return;
        }
        globalThis.createImageBitmap(fileInput.files[0])
            .then(function (bmp) {
                const detector = new globalThis.BarcodeDetector({ formats: ['qr_code'] });
                return detector.detect(bmp);
            })
            .then(function (codes) {
                (codes || []).forEach(function (c) { applyScannedQrValue(c.rawValue); });
            })
            .catch(function (err) { globalThis.AmmonlyDebug?.(err); });
    }

    document.body.addEventListener('htmx:afterSwap', function (evt) {
        const target = evt.detail?.target;
        if (!target || target.id !== 'engine-modal-container') {
            return;
        }
        const modalEl = target.querySelector('[data-ksef-auto-show="1"]');
        if (modalEl) {
            showBootstrapModal(modalEl);
        }
    });

    document.addEventListener('click', function (evt) {
        const target = evt.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }
        const syncBtn = target.closest('#btn-ksef-start-sync');
        if (syncBtn) {
            evt.preventDefault();
            executeKsefSync(syncBtn);
            return;
        }
        const qrBtn = target.closest('#btn-ksef-qr-verify-submit');
        if (qrBtn) {
            evt.preventDefault();
            executeQrVerify(qrBtn);
            return;
        }
        const camBtn = target.closest('#btn-ksef-qr-camera-toggle');
        if (camBtn) {
            evt.preventDefault();
            toggleQrCamera();
            return;
        }
        const openRecBtn = target.closest('#btn-ksef-qr-open-record');
        if (openRecBtn) {
            evt.preventDefault();
            const href = openRecBtn.getAttribute('data-target-href') || '';
            if (href && globalThis.AmmonlySafeRedirector?.safeRedirect) {
                globalThis.AmmonlySafeRedirector.safeRedirect(href, '/');
            }
        }
    });

    document.addEventListener('change', function (evt) {
        if (evt.target?.id === 'input-ksef-qr-image-file') {
            decodeQrImageFile(evt.target);
        }
    });
})();
