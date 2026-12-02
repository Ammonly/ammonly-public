/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file value-presenter.js
 * @description Central Single Source of Truth for presenting, translating, and formatting record field values.
 * @module Engine/ValuePresenter
 */

(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const SPECIAL_ACCESS_MAP = {
        0: {
            label: __t("Hidden"),
            cls: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
            icon: 'bi-eye-slash'
        },
        1: {
            label: __t("Visible"),
            cls: 'bg-success-subtle text-success border border-success-subtle',
            icon: 'bi-eye'
        },
        2: {
            label: __t("Archived"),
            cls: 'bg-warning-subtle text-warning border border-warning-subtle',
            icon: 'bi-archive'
        },
        3: {
            label: __t("Deleted"),
            cls: 'bg-danger-subtle text-danger border border-danger-subtle',
            icon: 'bi-trash'
        },
    };

    const STATUS_MAP = {
        active: {
            label: __t("Active"),
            cls: 'bg-success-subtle text-success border border-success-subtle',
            icon: 'bi-check-circle'
        },
        inactive: {
            label: __t("Inactive"),
            cls: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
            icon: 'bi-dash-circle'
        },
        planned: {
            label: __t("Planned"),
            cls: 'bg-info-subtle text-info border border-info-subtle',
            icon: 'bi-calendar-event'
        },
        in_progress: {
            label: __t("In progress"),
            cls: 'bg-warning-subtle text-warning border border-warning-subtle',
            icon: 'bi-play-circle'
        },
        overdue: {
            label: __t("Overdue"),
            cls: 'bg-danger-subtle text-danger border border-danger-subtle',
            icon: 'bi-exclamation-triangle'
        },
        completed: {
            label: __t("Completed"),
            cls: 'bg-success-subtle text-success border border-success-subtle',
            icon: 'bi-check2-circle'
        },
        cancelled: {
            label: __t("Cancelled"),
            cls: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
            icon: 'bi-x-circle'
        },
        postponed: {
            label: __t("Postponed"),
            cls: 'bg-dark-subtle text-dark border border-dark-subtle',
            icon: 'bi-arrow-repeat'
        },
        draft: {
            label: __t("Draft"),
            cls: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
            icon: 'bi-pencil'
        },
        open: {
            label: __t("Open"),
            cls: 'bg-primary-subtle text-primary border border-primary-subtle',
            icon: 'bi-folder2-open'
        },
        closed: {
            label: __t("Closed"),
            cls: 'bg-dark-subtle text-dark border border-dark-subtle',
            icon: 'bi-check-all'
        },
        accepted: {
            label: __t("Accepted"),
            cls: 'bg-success-subtle text-success border border-success-subtle',
            icon: 'bi-check2-all'
        },
        rejected: {
            label: __t("Rejected"),
            cls: 'bg-danger-subtle text-danger border border-danger-subtle',
            icon: 'bi-x-octagon'
        },
        blocked: {
            label: __t("Blocked"),
            cls: 'bg-danger-subtle text-danger border border-danger-subtle',
            icon: 'bi-lock'
        },
    };

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

    function isTruthy(val) {
        return val === 1 || val === '1' || val === true || val === 'on' || (val === "Yes" || val === __t("Yes"))
            || val === 'Active' || val === 'Yes' || val === 'active';
    }

    function isToggleKey(fieldKey, uitype) {
        const u = String(uitype || '').toLowerCase();
        if (u === '5001' || u === '5004' || u === 'boolean_toggle' || u === 'superuser_toggle'
            || u === 'boolean' || u === 'toggle') {
            return true;
        }
        if (!fieldKey || typeof fieldKey !== 'string') return false;
        return fieldKey === 'is_superuser'
            || fieldKey.startsWith('is_')
            || fieldKey.startsWith('has_')
            || fieldKey.startsWith('can_')
            || fieldKey.startsWith('enable_')
            || fieldKey.startsWith('allow_');
    }

    function isSpecialAccessKey(fieldKey, uitype) {
        const u = String(uitype || '').toLowerCase();
        if (u === '6010' || u === 'special_access') return true;
        return fieldKey === 'special_access' || fieldKey === 'record_status';
    }

    function isSensitiveKey(fieldKey, uitype) {
        const u = String(uitype || '').toLowerCase();
        if (u === '1008' || u === 'password_input') return true;
        return fieldKey === 'password' || fieldKey === 'password_hash'
            || fieldKey === 'api_token' || fieldKey === 'auth_key';
    }

    function parseSpecialAccessId(val) {
        let sa = Number.parseInt(val, 10);
        if (Number.isNaN(sa)) {
            const v = String(val || '').toLowerCase().trim();
            if (v === 'visible' || v === __t("Visible").toLowerCase()) sa = 1;
            else if (v === 'archived' || v === __t("Archived").toLowerCase()) sa = 2;
            else if (v === 'deleted' || v === __t("Deleted").toLowerCase()) sa = 3;
            else if (v === 'hidden' || v === __t("Hidden").toLowerCase()) sa = 0;
            else sa = 1;
        }
        return sa;
    }

    function formatSpecialAccess(val) {
        const sa = parseSpecialAccessId(val);
        const conf = SPECIAL_ACCESS_MAP[sa] || SPECIAL_ACCESS_MAP[1];
        return `<span class="badge ${conf.cls}"><i class="bi ${escapeHtml(conf.icon)} me-1"></i>${
            escapeHtml(conf.label)
        }</span>`;
    }

    function renderSpecialAccessDom(val) {
        const sa = parseSpecialAccessId(val);
        const conf = SPECIAL_ACCESS_MAP[sa] || SPECIAL_ACCESS_MAP[1];
        const span = document.createElement('span');
        span.className = `badge ${conf.cls}`;
        span.innerHTML = `<i class="bi ${escapeHtml(conf.icon)} me-1"></i>${escapeHtml(conf.label)}`;
        return span;
    }

    function resolveToggleBadgeMeta(truthy, fieldKey) {
        const fk = String(fieldKey || '');
        if (fk === 'is_default') {
            return truthy
                ? {
                    label: __t("Default"),
                    cls: 'badge bg-warning-subtle text-warning border border-warning-subtle',
                    icon: 'bi-star-fill'
                }
                : {
                    label: __t("Optional"),
                    cls: 'badge bg-secondary-subtle text-secondary border border-secondary-subtle',
                    icon: 'bi-star'
                };
        }
        let label = truthy ? 'on' : 'off';
        if (fk === 'is_active' || fk === 'status') {
            label = truthy ? __t("Active") : __t("Inactive");
        }
        return {
            label,
            cls: truthy
                ? 'badge bg-success-subtle text-success border border-success-subtle'
                : 'badge bg-secondary-subtle text-secondary border border-secondary-subtle',
            icon: truthy ? 'bi-check2' : 'bi-x'
        };
    }

    function formatToggle(val, fieldKey) {
        const meta = resolveToggleBadgeMeta(isTruthy(val), fieldKey);
        return `<span class="${meta.cls}"><i class="bi ${escapeHtml(meta.icon)} me-1"></i>${
            escapeHtml(meta.label)
        }</span>`;
    }

    function renderToggleDom(val, fieldKey) {
        const meta = resolveToggleBadgeMeta(isTruthy(val), fieldKey);
        const span = document.createElement('span');
        span.className = meta.cls;
        span.innerHTML = `<i class="bi ${escapeHtml(meta.icon)} me-1"></i>${escapeHtml(meta.label)}`;
        return span;
    }

    const PICKLIST_COLOR_CLASSES = {
        danger: 'bg-danger-subtle text-danger border border-danger-subtle',
        success: 'bg-success-subtle text-success border border-success-subtle',
        warning: 'bg-warning-subtle text-warning border border-warning-subtle',
        info: 'bg-info-subtle text-info border border-info-subtle',
        primary: 'bg-primary-subtle text-primary border border-primary-subtle',
        secondary: 'bg-secondary-subtle text-secondary border border-secondary-subtle',
        dark: 'bg-dark-subtle text-dark border border-dark-subtle',
        purple: 'bg-purple-lt text-purple border',
        azure: 'bg-azure-lt text-azure border',
        teal: 'bg-teal-lt text-teal border',
        indigo: 'bg-indigo-lt text-indigo border',
        orange: 'bg-orange-lt text-orange border',
        cyan: 'bg-cyan-lt text-cyan border',
    };

    function resolvePicklistBadgeSpec(val, badgeMeta) {
        if (!badgeMeta || typeof badgeMeta !== 'object') {
            return null;
        }
        const label = __t(String(val ?? '').trim());
        if (!label) {
            return null;
        }
        const rawColor = String(badgeMeta.color || '').toLowerCase().trim();
        const rawIcon = String(badgeMeta.icon || '').trim();
        if (!rawColor && !rawIcon) {
            return null;
        }
        const cls = Object.hasOwn(PICKLIST_COLOR_CLASSES, rawColor)
            ? PICKLIST_COLOR_CLASSES[rawColor]
            : PICKLIST_COLOR_CLASSES.secondary;
        let iconCls = '';
        if (rawIcon) {
            iconCls = rawIcon.startsWith('bi ') ? rawIcon : `bi ${rawIcon}`;
        }
        const raw = String(badgeMeta.raw ?? '').trim();
        return { label, cls, iconCls, raw };
    }

    function formatPicklistBadgeHtml(val, badgeMeta) {
        const spec = resolvePicklistBadgeSpec(val, badgeMeta);
        if (!spec) {
            return null;
        }
        const rawAttr = spec.raw ? ` data-raw-value="${escapeHtml(spec.raw)}"` : '';
        const iconHtml = spec.iconCls
            ? `<i class="${escapeHtml(spec.iconCls)} me-1" aria-hidden="true"></i>`
            : '';
        return `<span class="badge ${spec.cls}"${rawAttr}>${iconHtml}${escapeHtml(spec.label)}</span>`;
    }

    function renderPicklistBadgeDom(val, badgeMeta) {
        const spec = resolvePicklistBadgeSpec(val, badgeMeta);
        if (!spec) {
            return document.createTextNode(__t(String(val ?? '')));
        }
        const span = document.createElement('span');
        span.className = `badge ${spec.cls}`;
        if (spec.raw) {
            span.setAttribute('data-raw-value', spec.raw);
        }
        if (spec.iconCls) {
            const icon = document.createElement('i');
            icon.className = `${spec.iconCls} me-1`;
            icon.setAttribute('aria-hidden', 'true');
            span.appendChild(icon);
        }
        span.appendChild(document.createTextNode(spec.label));
        return span;
    }

    function formatStatus(val) {
        const key = String(val || '').toLowerCase().trim();
        const conf = Object.hasOwn(STATUS_MAP, key) ? STATUS_MAP[key] : null;
        if (conf) {
            return `<span class="badge ${conf.cls}"><i class="bi ${escapeHtml(conf.icon)} me-1"></i>${
                escapeHtml(conf.label)
            }</span>`;
        }
        return null;
    }

    function formatUserDisplay(val, fieldKey, record) {
        if (!record || typeof record !== 'object') {
            return val !== null && val !== undefined ? String(val) : '';
        }
        const labelKey = `${fieldKey}_label`;
        if (record[labelKey] !== undefined && record[labelKey] !== null) {
            return String(record[labelKey]);
        }
        const nameKey = `${fieldKey}_name`;
        if (record[nameKey] !== undefined && record[nameKey] !== null) {
            return String(record[nameKey]);
        }
        return val !== null && val !== undefined ? String(val) : '';
    }

    function formatRecordContextualHtml(val, fieldKey, record) {
        if (record && fieldKey && record[`${fieldKey}_badge`]) {
            const picklistBadgeHtml = formatPicklistBadgeHtml(val, record[`${fieldKey}_badge`]);
            if (picklistBadgeHtml) return picklistBadgeHtml;
        }
        const statusHtml = formatStatus(val);
        if (statusHtml) return statusHtml;
        if (record && fieldKey) {
            const userLabel = formatUserDisplay(val, fieldKey, record);
            if (userLabel && userLabel !== String(val)) return escapeHtml(userLabel);
        }
        return null;
    }

    function formatFallbackValueHtml(val) {
        if (typeof val === 'object') {
            return Array.isArray(val)
                ? escapeHtml(val.map((item) => __t(String(item))).join(', '))
                : `<code>${escapeHtml(JSON.stringify(val))}</code>`;
        }
        if (typeof val === 'string' && val.startsWith('[') && val.endsWith(']')) {
            try {
                const arr = JSON.parse(val);
                if (Array.isArray(arr)) return escapeHtml(arr.map((item) => __t(String(item))).join(', '));
            } catch (err) {
                globalThis.AmmonlyDebug?.(err);
            }
        }
        return escapeHtml(__t(String(val)));
    }

    function formatDisplayHtml(val, fieldKey, uitype, record) {
        if (val === null || val === undefined || val === '') {
            return '<span class="text-secondary opacity-50 fst-italic">' + __t("none") + '</span>';
        }
        if (isSensitiveKey(fieldKey, uitype)) {
            return '<span class="text-secondary font-monospace">••••••••••</span>';
        }
        if (isSpecialAccessKey(fieldKey, uitype)) return formatSpecialAccess(val);
        if (isToggleKey(fieldKey, uitype)) return formatToggle(val, fieldKey);
        return formatRecordContextualHtml(val, fieldKey, record) ?? formatFallbackValueHtml(val);
    }

    globalThis.AmmonlyValuePresenter = {
        escapeHtml,
        isTruthy,
        isToggleKey,
        isSpecialAccessKey,
        isSensitiveKey,
        formatSpecialAccess,
        renderSpecialAccessDom,
        formatToggle,
        renderToggleDom,
        formatPicklistBadgeHtml,
        renderPicklistBadgeDom,
        formatStatus,
        formatUserDisplay,
        formatDisplayHtml,
        SPECIAL_ACCESS_MAP,
        STATUS_MAP,
    };
})();
