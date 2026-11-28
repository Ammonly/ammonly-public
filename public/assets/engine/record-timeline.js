/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file record-timeline.js
 * @description Record Timeline and Audit stream main entrypoint and controller.
 * @module EngineTimeline
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let timelineEvents = [];
    let revisionSnapshots = [];
    let initialDomState = null;
    let currentPage = 1;
    let pageSize = 20;
    let hasMoreEvents = false;
    let isLoadingMore = false;

    function initTimeline() {
        const root = document.getElementById('timeline-manager-card');
        if (!root) {
            return;
        }

        pageSize = Number.parseInt(root.dataset.limit || '20', 10);
        if (Number.isNaN(pageSize) || pageSize < 1) {
            pageSize = 20;
        }

        const labelsAttr = root.dataset.fieldLabels;
        if (labelsAttr && globalThis.AmmonlyTimelineFeed?.setFieldLabels) {
            try {
                const parsedLabels = JSON.parse(labelsAttr);
                globalThis.AmmonlyTimelineFeed.setFieldLabels(parsedLabels);
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }

        captureInitialDomState();
        bindTimelineControls(root);
        loadTimelineDate(root, 1, false);
    }

    function navigateStepperRevision(direction) {
        globalThis.AmmonlyTimelineStepper?.navigateRevision(direction, timelineEvents, revisionSnapshots);
    }

    function handleStepperBarKeydown(e) {
        if (e.key === 'ArrowLeft') {
            e.preventDefault();
            navigateStepperRevision(1);
        } else if (e.key === 'ArrowRight') {
            e.preventDefault();
            navigateStepperRevision(-1);
        }
    }

    function bindTimelineControls(root) {
        document.getElementById('btn-timeline-refresh')?.addEventListener('click', () => {
            currentPage = 1;
            loadTimelineDate(root, 1, false);
        });

        const olderBtn = document.getElementById('btn-timeline-older') || document.getElementById('btn-timeline-prev');
        const newerBtn = document.getElementById('btn-timeline-newer') || document.getElementById('btn-timeline-next');

        olderBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            navigateStepperRevision(1);
        });
        newerBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            navigateStepperRevision(-1);
        });

        document.getElementById('timeline-stepper-bar')?.addEventListener('keydown', handleStepperBarKeydown);

        document.getElementById('btn-timeline-load-more')?.addEventListener('click', (e) => {
            e.preventDefault();
            if (!isLoadingMore && hasMoreEvents) {
                loadTimelineDate(root, currentPage + 1, true);
            }
        });
    }

    function captureInitialDomState() {
        initialDomState = {};
        document.querySelectorAll('[id^="field-"]').forEach(el => {
            const fieldKey = el.id.replace('field-', '');
            if (el.type === 'checkbox') {
                initialDomState[fieldKey] = el.checked;
            } else if (el.tagName === 'SELECT' || el.value !== undefined) {
                initialDomState[fieldKey] = el.value;
            } else {
                initialDomState[fieldKey] = el.textContent ? el.textContent.trim() : '';
            }
        });
    }

    function toggleLoadingUi(append, show) {
        const loadingState = document.getElementById('timeline-loading-state');
        const loadMoreSpinner = document.getElementById('timeline-load-more-spinner');
        const loadMoreIcon = document.getElementById('timeline-load-more-icon');

        if (!append) {
            if (loadingState) {
                loadingState.classList.toggle('d-none', !show);
            }
        } else {
            isLoadingMore = show;
            if (loadMoreSpinner) {
                loadMoreSpinner.classList.toggle('d-none', !show);
            }
            if (loadMoreIcon) {
                loadMoreIcon.classList.toggle('d-none', show);
            }
        }
    }

    function loadTimelineDate(root, page = 1, append = false) {
        const moduleName = root.dataset.moduleName;
        const recordId = root.dataset.recordId;

        if (!moduleName || !recordId || recordId === '0') {
            showEmptyState();
            return;
        }

        toggleLoadingUi(append, true);
        if (!append) {
            hideAllStateContainers();
        }

        const modParam = encodeURIComponent(moduleName);
        const basePath = document.body.dataset.basePath || '';
        const docLang = encodeURIComponent(document.documentElement.lang || '');
        const langSuffix = docLang ? `&lang=${docLang}` : '';
        const searchParams = new URLSearchParams(globalThis.location?.search || '');
        const tierParam = searchParams.get('tier') || searchParams.get('level') || '';
        const tierSuffix = tierParam ? `&tier=${encodeURIComponent(tierParam)}` : '';
        const apiUrl = `${basePath}/htmx/engine/${modParam}/${recordId}/timeline`
            + `?page=${page}&limit=${pageSize}${langSuffix}${tierSuffix}`;

        fetch(apiUrl, {
            method: 'GET',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(res => {
            if (!res.ok) {
                throw new Error(`HTTP ${res.status}: ${res.statusText}`);
            }
            return res.json();
        })
        .then(data => {
            toggleLoadingUi(append, false);
            handleTimelineResponse(data, append, page);
        })
        .catch(err => {
            toggleLoadingUi(append, false);
            const errorState = document.getElementById('timeline-error-state');
            if (errorState) {
                errorState.classList.remove('d-none');
                const msgEl = document.getElementById('timeline-error-message');
                if (msgEl) {
                    msgEl.textContent = `${__t('Error loading history')} (${err.message}).`;
                }
            }
        });
    }

    function hideAllStateContainers() {
        const emptyState = document.getElementById('timeline-empty-state');
        const errorState = document.getElementById('timeline-error-state');
        const streamContainer = document.getElementById('timeline-stream');
        const stepperBar = document.getElementById('timeline-stepper-bar');
        const loadMoreContainer = document.getElementById('timeline-load-more-container');

        if (emptyState) emptyState.classList.add('d-none');
        if (errorState) errorState.classList.add('d-none');
        if (streamContainer) streamContainer.classList.add('d-none');
        if (stepperBar) stepperBar.classList.add('d-none');
        if (loadMoreContainer) loadMoreContainer.classList.add('d-none');
    }

    function showEmptyState() {
        const emptyState = document.getElementById('timeline-empty-state');
        const streamContainer = document.getElementById('timeline-stream');
        const stepperBar = document.getElementById('timeline-stepper-bar');

        if (streamContainer) streamContainer.classList.add('d-none');
        if (stepperBar) stepperBar.classList.add('d-none');
        if (emptyState) emptyState.classList.remove('d-none');
    }

    function handleRestoreAction(eventIndex, versionNumber) {
        const root = document.getElementById('timeline-manager-card');
        const moduleName = root ? root.dataset.moduleName : '';
        const recordId = root ? root.dataset.recordId : '';

        if (!moduleName || !recordId) {
            return;
        }

        const total = timelineEvents.length;
        const chronoIndex = total - 1 - eventIndex;
        const snapshotObj = revisionSnapshots[chronoIndex];
        const snapshotState = snapshotObj ? snapshotObj.state : {};
        const currentEvent = timelineEvents[eventIndex] || {};

        const meta = {
            versionNumber: versionNumber,
            date: currentEvent.created_at ? currentEvent.created_at.slice(0, 16) : '',
            actor: currentEvent.actor_username || 'System',
            timestamp: Date.now(),
            fields: snapshotState
        };

        const editForm = document.getElementById('record-form');
        const isEditMode = editForm?.dataset.mode === 'edit';

        if (isEditMode && globalThis.AmmonlyRecordRestore) {
            globalThis.AmmonlyRecordRestore.applyStateToForm(snapshotState, meta);
        } else {
            const storageKey = `ammonly_restore_${moduleName}_${recordId}`;
            try {
                sessionStorage.setItem(storageKey, JSON.stringify(meta));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
            const modParam = encodeURIComponent(moduleName);
            const idParam = encodeURIComponent(recordId);
            const verParam = encodeURIComponent(versionNumber ?? '');
            const basePath = document.body.dataset.basePath || '';
            const targetUrl = `${basePath}/${modParam}/${idParam}/edit?restored_version=${verParam}`;
            globalThis.AmmonlySafeRedirector?.safeRedirect(targetUrl, `${basePath}/${modParam}`);
        }
    }

    function handleTimelineResponse(data, append, page) {
        const responseDate = data?.data ?? {};
        const newEvents = Array.isArray(responseDate.events) ? responseDate.events : [];
        const fallbackCount = append ? timelineEvents.length + newEvents.length : newEvents.length;
        const totalCount = responseDate.total_count ?? fallbackCount;

        hasMoreEvents = Boolean(responseDate.has_more);
        currentPage = page;
        timelineEvents = append ? timelineEvents.concat(newEvents) : newEvents;

        if (responseDate.field_labels && globalThis.AmmonlyTimelineFeed?.setFieldLabels) {
            globalThis.AmmonlyTimelineFeed.setFieldLabels(responseDate.field_labels);
        }

        if (globalThis.AmmonlyTimelineStepper) {
            revisionSnapshots = globalThis.AmmonlyTimelineStepper.buildRevisionSnapshots(timelineEvents);
        }

        const badge = document.getElementById('timeline-counter-badge');
        if (badge) {
            badge.textContent = String(totalCount);
        }

        if (timelineEvents.length === 0) {
            showEmptyState();
            return;
        }

        if (globalThis.AmmonlyTimelineFeed) {
            globalThis.AmmonlyTimelineFeed.renderTimelineFeed(
                timelineEvents,
                (idx) => {
                    if (globalThis.AmmonlyTimelineStepper) {
                        globalThis.AmmonlyTimelineStepper.jumpToRevision(idx, timelineEvents, revisionSnapshots);
                    }
                },
                (idx, verNum) => {
                    handleRestoreAction(idx, verNum);
                }
            );
        }

        if (globalThis.AmmonlyTimelineStepper) {
            globalThis.AmmonlyTimelineStepper.initStepper(timelineEvents);
        }

        const loadMoreContainer = document.getElementById('timeline-load-more-container');
        if (loadMoreContainer) {
            loadMoreContainer.classList.toggle('d-none', !hasMoreEvents);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initTimeline);
    } else {
        initTimeline();
    }
})();
