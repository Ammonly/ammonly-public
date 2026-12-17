/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer.js
 * @description Universal Email Composer Coordinator for Ammonly.
 * Orchestrates compose drawer, rich editor synchronization, recipient tokenization, and delivery.
 */

(function (root) {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    let activeComposeTicketId = 0;

    /**
     * Builds URLSearchParams for mail compose endpoint.
     *
     * @param {Object} opts Option dictionary.
     * @return {URLSearchParams} Prepared query parameters.
     */
    function buildComposeParams(opts) {
        const params = new URLSearchParams();
        if (opts.to) {
            params.set("to", opts.to);
        }
        if (opts.subject) {
            params.set("subject", opts.subject);
        }
        if (opts.ticketId > 0) {
            params.set("ticket_id", String(opts.ticketId));
        }
        if (opts.mailboxId > 0) {
            params.set("mailbox_id", String(opts.mailboxId));
        }
        if (opts.body) {
            params.set("body", opts.body);
        }
        if (opts.inReplyTo) {
            params.set("in_reply_to", String(opts.inReplyTo));
        }
        if (opts.module) {
            params.set("module", opts.module);
        }
        if (opts.recordId > 0) {
            params.set("record_id", String(opts.recordId));
        }
        if (opts.attachPdf) {
            params.set("attach_pdf", "1");
        }
        if (opts.attachDocumentId > 0) {
            params.set("attach_document_id", String(opts.attachDocumentId));
        }
        if (opts.presentation) {
            params.set("presentation", String(opts.presentation));
        }
        return params;
    }

    /**
     * Resolves ticket ID from active page context if within Tickets module.
     *
     * @return {number} Ticket primary ID or 0.
     */
    function detectPageTicketId() {
        const match = (/\/tickets\/(\d+)/).exec(root.location.pathname);
        return match ? Number.parseInt(match[1], 10) : 0;
    }

    function normalizeComposeOptions(opts) {
        return {
            to: opts.to || "",
            subject: opts.subject || "",
            ticketId: opts.ticketId || 0,
            mailboxId: opts.mailboxId || 0,
            body: opts.body || "",
            inReplyTo: opts.inReplyTo || "",
            module: opts.module || "",
            recordId: opts.recordId || 0,
            attachPdf: Boolean(opts.attachPdf),
            attachDocumentId: Number.parseInt(String(opts.attachDocumentId || 0), 10) || 0,
            presentation: opts.presentation || "",
        };
    }

    function resolveFallbackComposeContainer() {
        let container = document.getElementById("global-mail-compose-container");
        if (!container) {
            container = document.createElement("div");
            container.id = "global-mail-compose-container";
            document.body.appendChild(container);
        }
        return container;
    }

    function prefixUrl(path) {
        return typeof root.AmmonlyUtils?.prefixPath === "function"
            ? root.AmmonlyUtils.prefixPath(path)
            : path;
    }

    /**
     * Opens the Compose Drawer and loads composition template for recipient.
     *
     * @param {Object} options Parameters: {to, subject, ticketId, mailboxId}.
     */
    async function openMailComposer(options) {
        const opts = options || {};
        activeComposeTicketId = opts.ticketId || detectPageTicketId();
        const win = root.AmmonlyEmailComposerWindow;
        const container = win ? win.resolveComposeContainer() : resolveFallbackComposeContainer();
        const params = buildComposeParams(normalizeComposeOptions(opts));

        try {
            const res = await globalThis.AmmonlyApiClient.raw(prefixUrl("/htmx/mail/compose?" + params.toString()), {
                headers: { "X-Requested-With": "XMLHttpRequest" },
            });
            const ct = (res.headers?.get?.("content-type") || "").toLowerCase();
            if (!res.ok || (ct && !ct.includes("text/html"))) {
                root.showToast?.(__t("Failed to load mail compose modal."), "danger");
                return;
            }

            container.innerHTML = await res.text();
            root.htmx?.process(container);

            root.AmmonlyEmailComposerForm?.initComposerControls(container);
            root.AmmonlyEmailComposerForm?.focusFirstComposerField(container);
        } catch (err) {
            console.error("Mail composer open error:", err);
            root.showToast?.(__t("Error while opening mail compose form."), "danger");
        }
    }

    function resolveTriggerEmailAndSubject(trigger) {
        let email = trigger.dataset.email || "";
        let subject = trigger.dataset.subject || "";
        const href = trigger.getAttribute("href") || "";

        if (!email && href.startsWith("mailto:")) {
            const raw = href.slice(7);
            const qIdx = raw.indexOf("?");
            const rawEmail = qIdx !== -1 ? raw.slice(0, qIdx) : raw;
            try {
                email = decodeURIComponent(rawEmail);
            } catch {
                email = rawEmail;
            }
            const qParams = qIdx !== -1 ? new URLSearchParams(raw.slice(qIdx + 1)) : null;
            if (!subject && qParams?.has("subject")) {
                subject = qParams.get("subject") || "";
            }
        }

        return { email: email.trim(), subject: subject.trim() };
    }

    /**
     * Handles global click events to intercept email triggers and mailto: links.
     *
     * @param {MouseEvent} event Click event.
     */
    function handleGlobalEmailClick(event) {
        const trigger = event.target.closest(
            ".js-trigger-email-compose, [data-action='compose-email'], a[href^='mailto:']"
        );
        if (!trigger) {
            return;
        }

        event.preventDefault();

        const { email, subject } = resolveTriggerEmailAndSubject(trigger);
        const ticketId = Number.parseInt(trigger.dataset.ticketId || String(detectPageTicketId()), 10);
        const mod = trigger.dataset.module || "";
        const recId = Number.parseInt(trigger.dataset.recordId || "0", 10);
        const attachPdf = trigger.dataset.attachPdf === "1" || trigger.dataset.attachPdf === "true";
        const attachDocId = Number.parseInt(trigger.dataset.attachDocumentId || "0", 10) || 0;
        const presentation = trigger.dataset.presentation || "";

        openMailComposer({
            to: email,
            subject: subject,
            ticketId: Math.max(0, ticketId),
            module: mod,
            recordId: Math.max(0, recId),
            attachPdf: attachPdf,
            attachDocumentId: Math.max(0, attachDocId),
            presentation: presentation,
        });
    }

    function applyTicketEmailsPanelHtml(html) {
        if (typeof html !== "string" || !html) {
            return;
        }
        const panel = document.getElementById("ticket-linked-emails-panel");
        if (!panel) {
            return;
        }
        panel.outerHTML = html;
        const updated = document.getElementById("ticket-linked-emails-panel");
        if (updated) {
            root.htmx?.process(updated);
        }
    }

    function refreshTicketEmailsPanel(ticketId) {
        if (ticketId <= 0 || !document.getElementById("ticket-linked-emails-panel")) {
            return;
        }
        globalThis.AmmonlyApiClient.raw(prefixUrl("/htmx/engine/tickets/" + ticketId + "/emails"), {
            headers: { "X-Requested-With": "XMLHttpRequest" },
        })
            .then(function (res) {
                const ct = (res.headers?.get?.("content-type") || "").toLowerCase();
                if (!res.ok || (ct && !ct.includes("text/html"))) {
                    return null;
                }
                return res.text();
            })
            .then(applyTicketEmailsPanelHtml)
            .catch(function (err) {
                console.error("Ticket emails refresh failed:", err);
            });
    }

    /**
     * Listens for successful message delivery via HTMX HX-Trigger.
     */
    function initMailSentListener() {
        document.body.addEventListener("mailMessageSent", function () {
            if (root.showToast) {
                root.showToast("Message was sent successfully!", "success");
            }

            root.setTimeout(function () {
                root.AmmonlyEmailComposerWindow?.closeMailComposer();
            }, 600);

            refreshTicketEmailsPanel(activeComposeTicketId || detectPageTicketId());
            root.AmmonlyRecord360TimelineActions?.handleOutboundMailSent?.();
        });
    }

    /**
     * Handles HTMX dynamic swapping to re-initialize composer controls.
     *
     * @param {CustomEvent} evt HTMX swap/load event.
     */
    function handleComposeSwap(evt) {
        const targetId = evt.detail?.target?.id;
        if (targetId === "global-mail-compose-container" || targetId === "webmail-compose-container") {
            const container = evt.detail.target;
            const modalEl = container.querySelector("#modal-select-mail-template");
            const drawer = container.querySelector("#webmail-compose-drawer");
            if (modalEl && typeof bootstrap !== "undefined" && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else if (drawer) {
                const alreadyBound = drawer.dataset.composerBound === "1";
                root.AmmonlyEmailComposerForm?.initComposerControls(drawer);
                if (!alreadyBound) {
                    root.AmmonlyEmailComposerForm?.focusFirstComposerField(drawer);
                }
            }
        }
    }

    function handleComposeConfigRequest(evt) {
        const path = String(evt.detail?.path || "");
        if (!path.includes("/htmx/mail/send") && !path.includes("/htmx/mail/draft")) {
            return;
        }
        const drawer = document.getElementById("webmail-compose-drawer");
        if (drawer) {
            root.AmmonlyEmailComposerForm?.flushPendingRecipients?.(drawer, evt.detail?.parameters);
        }
    }

    /**
     * Initializes global event listeners.
     */
    function init() {
        document.addEventListener("click", handleGlobalEmailClick);
        const win = root.AmmonlyEmailComposerWindow;
        if (win?.handleComposerUiActions) {
            document.addEventListener("click", win.handleComposerUiActions);
        }
        initMailSentListener();
        win?.initDraggableComposer();

        document.addEventListener("htmx:afterSwap", handleComposeSwap);
        document.addEventListener("htmx:afterSettle", handleComposeSwap);
        document.addEventListener("htmx:configRequest", handleComposeConfigRequest);

        document.addEventListener("input", function (e) {
            const target = e.target;
            if (target?.classList?.contains("js-webmail-recipient-input")) {
                if (target.dataset.acBound !== "1") {
                    const drawer = target.closest("#webmail-compose-drawer")
                        || target.closest("#webmail-compose-container")
                        || document;
                    root.AmmonlyEmailComposerAutocomplete?.setupAutocompleteForInput(target, drawer);
                    target.dispatchEvent(new Event("input"));
                }
            }
        });
        document.addEventListener("focusin", function (e) {
            const target = e.target;
            if (target?.classList?.contains("js-webmail-recipient-input")) {
                if (target.dataset.acBound !== "1") {
                    const drawer = target.closest("#webmail-compose-drawer")
                        || target.closest("#webmail-compose-container")
                        || document;
                    root.AmmonlyEmailComposerAutocomplete?.setupAutocompleteForInput(target, drawer);
                }
            }
        });

        const existingDrawer = document.getElementById("webmail-compose-drawer");
        if (existingDrawer) {
            root.AmmonlyEmailComposerForm?.initComposerControls(
                existingDrawer.parentElement || existingDrawer
            );
        }

        root.AmmonlyKeyboardManager?.registerScoped?.("email_composer_escape", function (e) {
            if (e.key !== "Escape") return false;
            if (document.querySelector(".modal.show, .dropdown-menu.show, .ammonly-ac-dropdown:not(.d-none)")) {
                return false;
            }
            const drawer = document.getElementById("webmail-compose-drawer");
            if (!drawer) return false;
            root.AmmonlyEmailComposerWindow?.closeMailComposer();
            return true;
        });
    }

    // Expose global backward-compatible functions
    root.openMailComposer = openMailComposer;
    root.closeMailComposer = function () {
        root.AmmonlyEmailComposerWindow?.closeMailComposer();
    };
    root.webmailToggleComposeMaximize = function () {
        root.AmmonlyEmailComposerWindow?.toggleComposeMaximize();
    };
    root.webmailToggleComposePopout = function () {
        root.AmmonlyEmailComposerWindow?.toggleComposePopout();
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})(globalThis);
