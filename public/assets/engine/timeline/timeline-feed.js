/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file timeline-feed.js
 * @description Timeline Feed renderer: activity cards, diff comparisons, payload attributes, and date dividers.
 * @module EngineTimeline/Feed
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let dynamicFieldLabels = {};
    const FRIENDLY_FIELD_LABELS = {
        id: 'ID', username: 'Login', first_name: 'First Name', last_name: 'Last Name',
        c_cn: 'Full Name', email: 'Email Address', phone: 'Phone', job_title: 'Job Title',
        avatar_url: 'Image', logo_url: 'Logo', profile_id: 'Profile', access_id: 'Access Scope',
        structure_id: 'Structure', parent_id: 'Parent Unit', company_id: 'Company', contact_id: 'Contact',
        role: 'Role', account_type: 'Account Type', status: 'Status',
        is_superuser: 'Superuser', special_access: 'Access', dav_account: 'DAV account',
        has_dav_account: 'Has DAV account', locale: 'Language', timezone: 'Timezone',
        working_hours_start: 'Working Hours (From)', working_hours_end: 'Working Hours (To)',
        default_meeting_duration: 'Default Meeting Duration', default_time_precision: 'Default Time Precision',
        created_at: 'Created At', created_by: 'Created By', updated_at: 'Updated At', updated_by: 'Updated By',
        deleted_at: 'Deleted At', deleted_by: 'Deleted By', owner: 'Owner',
        co_owners: 'Co-Owners', actor_id: 'Actor', password: 'Password', password_hash: 'Password',
        label: 'Label', name: 'System name', is_active: 'Activity status', is_default: 'Default',
        is_primary: 'Primary', is_mandatory: 'Required', is_unique: 'Unique', scope: 'Scope',
        sort_order: 'Sort Order', description: 'Description', field_key: 'Name',
        uitype_id: 'Field type (UiType)', view_scope: 'Visibility in views', record_limit: 'Record limit',
        port: 'Port', host: 'Host / IP', protocol: 'Protocol', ip_address: 'Primary IP address',
        secondary_ip: 'Secondary IP address', stratum: 'Stratum', category: 'Category',
        setting_key: 'Setting key', setting_value: 'Setting value',
        picklist_value_lock_policy: 'Picklist Value Lock Policy'
    };
    const STATUS_BADGES = {
        active: 'Active', inactive: 'Inactive', planned: 'Planned', in_progress: 'In progress',
        completed: 'Completed', cancelled: 'Cancelled', overdue: 'Overdue', draft: 'Draft',
        open: 'Open', closed: 'Closed'
    };
    function setFieldLabels(labels) {
        if (labels && typeof labels === 'object') {
            dynamicFieldLabels = { ...dynamicFieldLabels, ...labels };
        }
    }
    const escapeHtml = (val) => globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(val)
        : String(val ?? "").replace(/[&<>"']/g, (c) => (
            { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" }[c]
        ));
    function parseDateString(dateStr) {
        if (!dateStr) return new Date();
        return new Date(dateStr.replace(' ', 'T'));
    }
    function formatDateDivider(date) {
        if (Number.isNaN(date.getTime())) return __t("Change history");
        const today = new Date();
        const yesterday = new Date();
        yesterday.setDate(today.getDate() - 1);
        if (date.toDateString() === today.toDateString()) return __t("Today");
        if (date.toDateString() === yesterday.toDateString()) return __t("Yesterday");
        const months = [
            __t("January"), __t("February"), __t("March"), __t("April"), __t("May"), __t("June"),
            __t("July"), __t("August"), __t("September"), __t("October"), __t("November"), __t("December")
        ];
        return `${date.getDate()} ${months[date.getMonth()]} ${date.getFullYear()}`;
    }
    function formatRelativeTime(dateString) {
        if (!dateString) return '';
        const d = parseDateString(dateString);
        if (Number.isNaN(d.getTime())) return String(dateString);
        const now = new Date();
        const diffMs = now.getTime() - d.getTime();
        const diffSec = Math.floor(diffMs / 1000);
        if (diffSec < 45) return __t("just now");
        if (diffSec < 90) return __t("1 min ago");
        const diffMin = Math.floor(diffSec / 60);
        if (diffMin < 45) return `${diffMin} ${__t("min ago")}`;
        if (diffMin < 90) return __t("1 hr ago");
        const diffHours = Math.floor(diffMin / 60);
        if (diffHours < 24) return `${diffHours} ${__t("hrs ago")}`;
        const diffDays = Math.floor(diffHours / 24);
        if (diffDays === 1) return __t("yesterday");
        if (diffDays < 30) return `${diffDays} ${__t("days ago")}`;
        const year = d.getFullYear();
        const month = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }
    function formatFieldLabel(key) {
        if (!key) return '';
        if (dynamicFieldLabels[key]) return __t(dynamicFieldLabels[key]);
        const fieldTrans = __t(`field.${key}`);
        if (fieldTrans && fieldTrans !== `field.${key}`) return fieldTrans;
        if (FRIENDLY_FIELD_LABELS[key]) return __t(FRIENDLY_FIELD_LABELS[key]);
        const directTrans = __t(key);
        if (directTrans && directTrans !== key) return directTrans;
        if (key.endsWith('_id') && key.length > 3) {
            const baseKey = key.slice(0, -3);
            const baseTrans = __t(`field.${baseKey}`);
            if (baseTrans && baseTrans !== `field.${baseKey}`) return baseTrans;
        }
        const humanized = key.replaceAll('_', ' ').replace(/\b\w/g, (c) => c.toUpperCase());
        return __t(humanized);
    }
    function formatSpecialAccess(val) {
        const sa = Number.parseInt(val, 10);
        if (sa === 1 || (val === "Visible" || val === __t("Visible"))) {
            return '<span class="badge bg-success-subtle text-success">' + __t("Visible") + '</span>';
        }
        if (sa === 2 || (val === "Archived" || val === __t("Archived"))) {
            return '<span class="badge bg-warning-subtle text-warning">' + __t("Archived") + '</span>';
        }
        if (sa === 3 || (val === "Deleted" || val === __t("Deleted"))) {
            return '<span class="badge bg-danger-subtle text-danger">' + __t("Deleted") + '</span>';
        }
        if (sa === 0 || (val === "Hidden" || val === __t("Hidden"))) {
            return '<span class="badge bg-secondary-subtle text-secondary">' + __t("Hidden") + '</span>';
        }
        return escapeHtml(String(val));
    }
    function isToggleField(fieldKey) {
        return fieldKey === 'is_superuser'
            || fieldKey.startsWith('is_')
            || fieldKey.startsWith('has_')
            || fieldKey.startsWith('can_')
            || fieldKey.startsWith('enable_')
            || fieldKey.startsWith('allow_');
    }
    function formatToggleValue(fieldKey, val) {
        const isTrue = val === 1 || val === '1' || val === true || val === 'on' || (val === "Yes"
            || val === __t("Yes"));
        if (fieldKey === 'is_active') {
            const cls = isTrue ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary';
            return `<span class="badge ${cls}">${isTrue ? __t("Active") : __t("Inactive")}</span>`;
        }
        const cls = isTrue ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary';
        return `<span class="badge ${cls}">${isTrue ? 'on' : 'off'}</span>`;
    }

    function formatComplexValueDisplay(val) {
        if (typeof val === 'object') {
            return Array.isArray(val) ? escapeHtml(val.join(', ')) : `<code>${escapeHtml(JSON.stringify(val))}</code>`;
        }
        if (typeof val === 'string' && val.startsWith('[') && val.endsWith(']')) {
            try {
                const arr = JSON.parse(val);
                if (Array.isArray(arr)) return escapeHtml(arr.join(', '));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        return escapeHtml(String(val));
    }

    function formatValueDisplay(fieldKey, val) {
        if (globalThis.AmmonlyValuePresenter?.formatDisplayHtml) {
            return globalThis.AmmonlyValuePresenter.formatDisplayHtml(val, fieldKey);
        }
        if (val === null || val === undefined || val === '') {
            return '<span class="text-secondary opacity-50 fst-italic">' + __t("none") + '</span>';
        }
        if (fieldKey === 'special_access' || fieldKey === 'record_status') return formatSpecialAccess(val);
        if (isToggleField(fieldKey)) return formatToggleValue(fieldKey, val);
        if (STATUS_BADGES[val]) {
            const cls = val === 'active' ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary';
            return `<span class="badge ${cls}">${escapeHtml(__t(STATUS_BADGES[val]))}</span>`;
        }
        if (fieldKey === 'password' || fieldKey === 'password_hash') {
            return '<span class="text-secondary font-monospace">••••••••••</span>';
        }
        return formatComplexValueDisplay(val);
    }

    function renderDiffRows(changes) {
        if (!Array.isArray(changes) || changes.length === 0) {
            return '<div class="text-secondary small fst-italic">' + __t("No change details") + '</div>';
        }

        let itemsHtml = '';
        for (const ch of changes) {
            if (ch.field_key === 'password' || ch.field_key === 'password_hash') {
                itemsHtml += `
                    <div class="timeline-diff-item d-flex align-items-center gap-2">
                        <span class="timeline-diff-label">
                            <i class="bi bi-key-fill text-warning me-1" aria-hidden="true"></i>${__t("Password")}
                        </span>
                        <span class="badge bg-secondary-subtle text-body fw-normal">${__t("Password changed")}</span>
                    </div>`;
                continue;
            }

            const fieldLabel = escapeHtml(formatFieldLabel(ch.field_key));
            const oldValFormatted = formatValueDisplay(ch.field_key, ch.old_value);
            const newValFormatted = formatValueDisplay(ch.field_key, ch.new_value);

            itemsHtml += `
                <div class="timeline-diff-item">
                    <span class="timeline-diff-label">${fieldLabel}</span>
                    <span class="timeline-val--old">${oldValFormatted}</span>
                    <i class="bi bi-arrow-right text-secondary opacity-50 mx-1" aria-hidden="true"></i>
                    <span class="timeline-val--new">${newValFormatted}</span>
                </div>`;
        }

        return `<div class="timeline-diff-list">${itemsHtml}</div>`;
    }

    function renderPayloadAttributes(payload) {
        const allowedKeys = Object.keys(dynamicFieldLabels);
        const keys = Object.keys(payload).filter((k) => {
            if (allowedKeys.length > 0 && !dynamicFieldLabels[k]) return false;
            return !((k === 'dav_account' || k === 'has_dav_account') && !dynamicFieldLabels[k]);
        });
        if (keys.length === 0) {
            return '<div class="text-secondary small fst-italic">' + __t("No initial data") + '</div>';
        }

        let itemsHtml = '';
        for (const key of keys) {
            const label = escapeHtml(formatFieldLabel(key));
            const valFormatted = formatValueDisplay(key, payload[key]);
            itemsHtml += `
                <div class="timeline-attr-item">
                    <span class="timeline-attr-label">${label}</span>
                    <span class="timeline-attr-value">${valFormatted}</span>
                </div>`;
        }

        return `<div class="timeline-attr-list">${itemsHtml}</div>`;
    }

    function resolveActorType(actorName) {
        const lower = actorName.toLowerCase();
        if (lower === 'system') return 'system';
        if (lower === 'admin') return 'admin';
        return 'user';
    }

    function resolveTimelineActionSummary(action, evt) {
        if (action === 'create') {
            return {
                actionBadge: `<span class="badge bg-success-subtle text-success">${__t("Record creation")}</span>`,
                bodyContent: renderPayloadAttributes(evt.payload || {}),
                canRestore: true,
            };
        }
        if (action === 'delete') {
            return {
                actionBadge: `<span class="badge bg-danger-subtle text-danger">${__t("Record deletion")}</span>`,
                bodyContent: '',
                canRestore: false,
            };
        }
        const changes = Array.isArray(evt.changes) ? evt.changes : [];
        const isPwd = changes.length === 1
            && (changes[0]?.field_key === 'password' || changes[0]?.field_key === 'password_hash');
        const actionBadge = isPwd
            ? `<span class="badge bg-warning-subtle text-warning-emphasis">${__t("Password change")}</span>`
            : `<span class="badge bg-primary-subtle text-primary">${__t("Field editing (")}${changes.length})</span>`;
        return { actionBadge, bodyContent: renderDiffRows(changes), canRestore: !isPwd };
    }

    function renderRestoreFooter(canRestore, eventIndex, versionNumber) {
        if (!canRestore) return '';
        const btnTitle = __t("Restore state from this version into edit mode");
        return `<div class="timeline-card__footer"><button type="button" `
            + `class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1.5 shadow-sm `
            + `js-btn-restore-to-edit" data-index="${eventIndex}" data-version="${versionNumber}" title="${btnTitle}">`
            + `<i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>`
            + `<span>${__t("Restore state")}</span></button></div>`;
    }

    function renderTimelineCard(evt, versionNumber, eventIndex) {
        const action = evt.action || 'update';
        const actorName = escapeHtml(evt.actor_username || 'System');
        const actorType = resolveActorType(actorName);
        const avatarInitial = actorType === 'system'
            ? '<i class="bi bi-cpu" aria-hidden="true"></i>' : actorName.charAt(0).toUpperCase();
        const exactTime = escapeHtml(evt.created_at || '');
        const relTime = escapeHtml(formatRelativeTime(evt.created_at));
        const ipAddress = escapeHtml(evt.actor_ip || '');
        const { actionBadge, bodyContent, canRestore } = resolveTimelineActionSummary(action, evt);
        const restoreFooter = renderRestoreFooter(canRestore, eventIndex, versionNumber);

        return `
            <div class="timeline-item" id="timeline-card-${eventIndex}" data-index="${eventIndex}"
                 tabindex="0" role="region" aria-label="${__t("Version")} ${versionNumber}" style="cursor: pointer;">
                <div class="timeline-avatar timeline-avatar--${actorType}" title="${actorName}">
                    ${avatarInitial}
                </div>
                <div class="timeline-card">
                    <div class="timeline-card__header">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="timeline-actor-name">${actorName}</span>
                            ${actionBadge}
                            <span class="badge bg-secondary-subtle text-secondary fw-normal">
                                ${__t("Version #")}${versionNumber}
                            </span>
                        </div>
                        <div class="d-flex align-items-center gap-2 timeline-meta-time">
                            <span title="${exactTime}"><i class="bi bi-clock me-1"></i>${relTime}</span>
                            ${ipAddress ? `<span class="opacity-75">(${ipAddress})</span>` : ''}
                        </div>
                    </div>
                    ${bodyContent ? `<div class="timeline-card__body">${bodyContent}</div>` : ''}
                    ${restoreFooter}
                </div>
            </div>`;
    }

    function highlightCard(streamContainer, cardEl, onCardClick) {
        streamContainer.querySelectorAll('.timeline-item').forEach((el) => {
            el.classList.remove('timeline-item--highlight');
        });
        cardEl.classList.add('timeline-item--highlight');
        const idx = Number.parseInt(cardEl.dataset.index || '0', 10);
        if (typeof onCardClick === 'function') onCardClick(idx);
    }

    function bindCardItem(streamContainer, cardEl, onCardClick) {
        cardEl.addEventListener('click', (e) => {
            if (e.target.closest('.js-btn-restore-to-edit')) return;
            highlightCard(streamContainer, cardEl, onCardClick);
        });

        cardEl.addEventListener('keydown', (e) => {
            if (e.target.closest('.js-btn-restore-to-edit')) return;
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                highlightCard(streamContainer, cardEl, onCardClick);
            }
        });
    }

    function bindFeedCardListeners(streamContainer, onCardClick) {
        streamContainer.querySelectorAll('.timeline-item').forEach((cardEl) => {
            bindCardItem(streamContainer, cardEl, onCardClick);
        });
    }

    function bindRestoreButtons(streamContainer, onRestoreClick) {
        streamContainer.querySelectorAll('.js-btn-restore-to-edit').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                const idx = Number.parseInt(btn.dataset.index || '0', 10);
                const verNum = Number.parseInt(btn.dataset.version || '1', 10);
                if (typeof onRestoreClick === 'function') {
                    onRestoreClick(idx, verNum);
                }
            });
        });
    }

    function renderTimelineFeed(events, onCardClick, onRestoreClick) {
        const streamContainer = document.getElementById('timeline-stream');
        if (!streamContainer) return;

        streamContainer.classList.remove('d-none');
        let html = '';
        let lastDateString = '';
        const totalCount = events.length;

        events.forEach((evt, idx) => {
            const versionNumber = totalCount - idx;
            const eventDate = parseDateString(evt.created_at);
            const dateDividerText = formatDateDivider(eventDate);

            if (dateDividerText !== lastDateString) {
                html += `
                    <div class="timeline-date-divider">
                        <span class="timeline-date-divider__pill">${escapeHtml(dateDividerText)}</span>
                    </div>`;
                lastDateString = dateDividerText;
            }

            html += renderTimelineCard(evt, versionNumber, idx);
        });

        streamContainer.innerHTML = html;
        bindFeedCardListeners(streamContainer, onCardClick);
        bindRestoreButtons(streamContainer, onRestoreClick);
    }

    globalThis.AmmonlyTimelineFeed = {
        renderTimelineFeed,
        setFieldLabels,
        formatRelativeTime,
        formatFieldLabel,
        escapeHtml,
    };
})();
