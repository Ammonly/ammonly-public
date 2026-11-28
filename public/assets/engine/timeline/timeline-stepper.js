/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file timeline-stepper.js
 * @description Interactive time-travel revision stepper and live DOM mutation restorer.
 * @module EngineTimeline/Stepper
 */

"use strict";

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let currentRevisionIndex = 0;

    function getChangedFields(evt) {
        if (evt.action === 'update' && Array.isArray(evt.changes)) {
            return evt.changes.map(c => c.field_key);
        }
        if (evt.action === 'create' && evt.payload) {
            return Object.keys(evt.payload);
        }
        return [];
    }

    function computeRevisionStep(evt, runningState) {
        let nextState = { ...runningState };
        if (evt.action === 'create' && evt.payload) {
            nextState = { ...evt.payload };
        } else if (evt.action === 'update' && Array.isArray(evt.changes)) {
            for (const ch of evt.changes) {
                if (ch.field_key) {
                    nextState[ch.field_key] = ch.new_value;
                }
            }
        }
        return nextState;
    }

    function buildRevisionSnapshots(events) {
        const snapshots = [];
        if (!Array.isArray(events) || events.length === 0) {
            return snapshots;
        }

        const chronological = [...events].reverse();
        let runningState = {};

        for (let i = 0; i < chronological.length; i++) {
            const evt = chronological[i];
            runningState = computeRevisionStep(evt, runningState);
            snapshots.push({
                index: i,
                state: { ...runningState },
                changedFields: getChangedFields(evt)
            });
        }
        return snapshots;
    }

    function initStepper(events, onNavigate) {
        const stepperBar = document.getElementById('timeline-stepper-bar');
        if (!stepperBar) return;

        if (events.length <= 1) {
            stepperBar.classList.add('d-none');
            return;
        }

        stepperBar.classList.remove('d-none');
        currentRevisionIndex = 0;
        updateStepperDisplay(events, currentRevisionIndex);
    }

    function jumpToRevision(index, events, snapshots) {
        if (index < 0 || index >= events.length) return;
        currentRevisionIndex = index;
        highlightTimelineCard(currentRevisionIndex);
        updateStepperDisplay(events, currentRevisionIndex);
        applyRevisionToDom(currentRevisionIndex, events, snapshots);
    }

    function navigateRevision(delta, events, snapshots) {
        const newIndex = currentRevisionIndex + delta;
        if (newIndex < 0 || newIndex >= events.length) {
            return;
        }

        currentRevisionIndex = newIndex;
        highlightTimelineCard(currentRevisionIndex);
        updateStepperDisplay(events, currentRevisionIndex);
        applyRevisionToDom(currentRevisionIndex, events, snapshots);
    }

    function setSelectElementValue(el, val) {
        el.value = val !== null && val !== undefined ? String(val) : '';
        if (el.tomselect) {
            try {
                el.tomselect.setValue(val, true);
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
    }

    function setElementValue(el, val) {
        if (el.type === 'checkbox') {
            el.checked = (val === 1 || val === '1' || val === true);
            return;
        }
        if (el.tagName === 'SELECT') {
            setSelectElementValue(el, val);
            return;
        }
        const stringVal = val !== null && val !== undefined ? String(val) : '';
        if (el.value !== undefined) {
            el.value = stringVal;
        } else {
            el.textContent = stringVal;
        }
    }

    function highlightChangedField(fieldEl, key, changedFields) {
        if (changedFields.includes(key)) {
            fieldEl.classList.add('record-field-updated');
            setTimeout(() => {
                fieldEl.classList.remove('record-field-updated');
            }, 2000);
        }
    }

    function applyFieldSnapshot(key, val, changedFields) {
        const fieldEl = document.getElementById(`field-${key}`)
            || document.querySelector(`[name="${key}"]`);

        if (fieldEl) {
            setElementValue(fieldEl, val);
            highlightChangedField(fieldEl, key, changedFields);
        }
    }

    function highlightTimelineCard(eventIndex) {
        const cardEl = document.getElementById(`timeline-card-${eventIndex}`);
        if (cardEl) {
            document.querySelectorAll('.timeline-item--highlight').forEach(el => {
                el.classList.remove('timeline-item--highlight');
            });
            cardEl.classList.add('timeline-item--highlight');
            cardEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }

    function applyRevisionToDom(eventIndex, events, snapshots) {
        const total = events.length;
        const chronoIndex = total - 1 - eventIndex;
        const snapshotObj = snapshots[chronoIndex];

        if (!snapshotObj) return;

        const snapshotState = snapshotObj.state || {};
        const changedFields = snapshotObj.changedFields || [];

        document.querySelectorAll('.record-field-updated').forEach(el => {
            el.classList.remove('record-field-updated');
        });

        for (const [key, val] of Object.entries(snapshotState)) {
            applyFieldSnapshot(key, val, changedFields);
        }

        highlightTimelineCard(eventIndex);
    }

    function resolveActionText(action) {
        if (action === 'create') {
            return __t("Creation");
        }
        if (action === 'delete') {
            return __t("Deletion");
        }
        return __t("Modification");
    }

    function updateStepperDisplay(events, revisionIndex) {
        const total = events.length;
        const olderBtn = document.getElementById('btn-timeline-older')
            || document.getElementById('btn-timeline-prev');
        const newerBtn = document.getElementById('btn-timeline-newer')
            || document.getElementById('btn-timeline-next');
        const counterEl = document.getElementById('timeline-stepper-counter');
        const descEl = document.getElementById('timeline-stepper-desc');

        const currentVersionNumber = total - revisionIndex;

        if (olderBtn) {
            olderBtn.disabled = (revisionIndex >= total - 1);
        }
        if (newerBtn) {
            newerBtn.disabled = (revisionIndex <= 0);
        }
        if (counterEl) {
            counterEl.textContent = `${__t("Version")} ${currentVersionNumber} ${__t("of")} ${total}`;
        }
        if (descEl) {
            const currentEvent = events[revisionIndex];
            if (currentEvent) {
                const action = currentEvent.action || 'update';
                const actor = currentEvent.actor_username || 'System';
                const actionText = resolveActionText(action);
                descEl.textContent = `${actionText} (${actor})`;
            }
        }
    }

    globalThis.AmmonlyTimelineStepper = {
        buildRevisionSnapshots,
        initStepper,
        jumpToRevision,
        navigateRevision,
        applyRevisionToDom,
        highlightTimelineCard,
        updateStepperDisplay,
    };
})();
