/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer-address-book-table.js
 * @description Table rows renderer and data fetcher for Address Book modal in Ammonly Email Composer.
 */

(function (root) {
    "use strict";

    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function localEscapeHtml(value) {
        if (value === null || value === undefined) {
            return "";
        }
        return String(value)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    /**
     * Renders rows in the Address Book modal table.
     *
     * @param {HTMLElement} tbody Table tbody element.
     * @param {Array<Object>} items Recipient items.
     * @param {Function} onInsert Callback when single item is inserted.
     */
    function renderAddressBookRows(tbody, items, onInsert) {
        clearDomNode(tbody);
        const recModule = root.AmmonlyEmailComposerRecipients;
        const esc = (val) => (globalThis.AmmonlyUtils?.escapeHtml || recModule?.escapeHtml || localEscapeHtml)(val);

        items.forEach(function (item) {
            const tr = document.createElement("tr");
            tr.className = "webmail-ab-row";

            const typeMeta = recModule
                ? recModule.resolveItemTypeDisplay(item.type || "contact")
                : { chipClass: "", avatarClass: "", badgeClass: "", typeLabel: __t("Contact") };

            const initials = esc(recModule ? recModule.getInitials(item.name) : "@");
            const nameEsc = esc(item.name || "");
            const emailEsc = esc(item.email || "");
            const subEsc = esc(item.company || item.title || "—");
            const formattedAttr = esc(item.formatted || "");
            const avatarCls = esc(typeMeta.avatarClass || "");
            const badgeCls = esc(typeMeta.badgeClass || "");
            const typeLabelEsc = esc(typeMeta.typeLabel || __t("Contact"));
            const selectLabelEsc = esc(__t("Select"));
            const insertTitleEsc = esc(__t("Insert this contact"));
            const insertLabelEsc = esc(__t("Insert"));

            tr.innerHTML = '<td class="text-center webmail-ab-col-select">'
                + '  <input type="checkbox" class="form-check-input js-ab-row-checkbox"'
                + '         data-formatted="' + formattedAttr + '" aria-label="' + selectLabelEsc + ' ' + nameEsc + '">'
                + '</td>'
                + '<td>'
                + '  <div class="d-flex align-items-center gap-2">'
                + '    <div class="webmail-recipient-avatar ' + avatarCls + '">' + initials + '</div>'
                + '    <span class="fw-semibold text-truncate">' + nameEsc + '</span>'
                + '  </div>'
                + '</td>'
                + '<td><code class="text-body font-monospace small">' + emailEsc + '</code></td>'
                + '<td><span class="text-muted small text-truncate">' + subEsc + '</span></td>'
                + '<td class="text-center">'
                + '  <span class="badge ' + badgeCls + ' webmail-recipient-badge">'
                +        typeLabelEsc
                + '  </span>'
                + '</td>'
                + '<td class="text-end webmail-ab-col-action">'
                + '  <button type="button" class="btn btn-outline-primary btn-xs js-ab-insert-single"'
                + '          title="' + insertTitleEsc + '" aria-label="' + insertLabelEsc + '">'
                + '    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>' + insertLabelEsc
                + '  </button>'
                + '</td>';

            const insertBtn = tr.querySelector(".js-ab-insert-single");
            if (insertBtn) {
                insertBtn.addEventListener("click", function (e) {
                    e.stopPropagation();
                    onInsert(item.formatted);
                });
            }

            tr.addEventListener("click", function (e) {
                if (e.target.closest("button, input[type='checkbox']")) {
                    return;
                }
                const cb = tr.querySelector(".js-ab-row-checkbox");
                if (cb) {
                    cb.checked = !cb.checked;
                    cb.dispatchEvent(new Event("change", { bubbles: true }));
                }
            });

            tbody.appendChild(tr);
        });
    }

    /**
     * Fetches address book data from the REST API endpoint.
     *
     * @param {string} query Search keyword.
     * @param {string} type Filter type (e.g. contact, user, all).
     * @returns {Promise<Response>} Fetch response promise.
     */
    async function fetchAddressBookData(query, type) {
        const params = new URLSearchParams();
        params.set("limit", "100");
        if (query) {
            params.set("q", query);
        }
        if (type && type !== "all") {
            params.set("type", type);
        }

        const rawUrl = "/api/v1/mail/webmail/recipients?" + params.toString();
        const url = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
        return globalThis.AmmonlyApiClient.raw(url, {
            credentials: "same-origin",
            headers: {
                "X-Requested-With": "XMLHttpRequest",
                "Accept": "application/json",
            },
        });
    }

    /**
     * Extracts initial search query from active recipient field.
     *
     * @param {string} targetId Recipient input container ID.
     * @returns {string} Initial query string.
     */
    function extractInitialSearchQuery(targetId) {
        const typeahead = document.getElementById(targetId + "-typeahead");
        const targetInput = document.getElementById(targetId);
        if (typeahead?.value.trim()) {
            return typeahead.value.trim();
        }
        if (targetInput?.value) {
            const parts = targetInput.value.split(/[,;]/);
            const lastToken = (parts.at(-1) || "").trim();
            const isComplete = lastToken.includes("@") && (lastToken.endsWith(">") || lastToken.includes("."));
            if (!isComplete && lastToken.length > 0) {
                return lastToken;
            }
        }
        return "";
    }

    root.AmmonlyEmailComposerAddressBookTable = {
        renderAddressBookRows,
        fetchAddressBookData,
        extractInitialSearchQuery,
    };
})(globalThis);
