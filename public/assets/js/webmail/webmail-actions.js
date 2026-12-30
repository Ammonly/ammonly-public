/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-actions.js
 * @description Universal event delegation for webmail actions, bulk message triggers, and UI controls.
 */

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function getCsrf() {
        return root.AmmonlyWebmailTree ? root.AmmonlyWebmailTree.getCsrfToken() : "";
    }

    function handleBulkSelectAll(checked) {
        root.AmmonlyWebmailSelection?.setAllScopeSelected(false);
        document.querySelectorAll(".webmail-message-row").forEach((r) => {
            if (!r.closest(".d-none")) r.classList.toggle("selected", checked);
        });
        root.AmmonlyWebmailSelection?.updateBulkToolbarUI();
    }

    function handleRowCheckboxChange(cb) {
        const row = cb.closest(".webmail-message-row");
        if (row) {
            row.classList.toggle("selected", cb.checked);
            if (!cb.checked) root.AmmonlyWebmailSelection?.setAllScopeSelected(false);
        }
        root.AmmonlyWebmailSelection?.updateBulkToolbarUI();
    }

    function executeBulkAction(action, toolbar) {
        const mailboxId = toolbar.getAttribute("data-mailbox-id");
        const folder = toolbar.getAttribute("data-folder");
        const filter = toolbar.getAttribute("data-filter") || "all";
        const isAllScope = root.AmmonlyWebmailSelection?.isAllScopeSelected();
        const selectedRows = Array.from(document.querySelectorAll(".webmail-message-row.selected"));
        const uids = selectedRows.map((r) => r.getAttribute("data-uid")).filter(Boolean);
        if (uids.length === 0 && !isAllScope) return;

        const affectsActivePreview = (action === "archive" || action === "trash")
            && (isAllScope || selectedRows.some((r) => r.classList.contains("active")));

        const formData = new FormData();
        formData.append("mailbox_id", mailboxId);
        formData.append("folder", folder);
        formData.append("filter", filter);
        formData.append("action", action);
        if (isAllScope) {
            formData.append("all_scope", "1");
        } else {
            uids.forEach((u) => formData.append("uids[]", u));
        }

        const actionUrl = globalThis.AmmonlyUtils?.prefixPath?.("/htmx/mail/messages/action")
            || "/htmx/mail/messages/action";
        globalThis.AmmonlyApiClient.raw(actionUrl, {
            method: "POST", headers: { "X-CSRF-Token": getCsrf() }, body: formData
        }).then(async function (res) {
            if (!res || !res.ok) {
                const json = await res?.json?.().catch(() => null);
                const msg = globalThis.AmmonlyApiClient?.extractError?.(json, __t("Request could not be completed."))
                    || __t("Request could not be completed.");
                (globalThis.AmmonlyUtils?.showToast || root.showToast)?.("danger", msg);
                return;
            }
            if (affectsActivePreview) {
                root.AmmonlyWebmailMessages?.renderEmptyPreviewPlaceholder?.();
            }
            document.body.dispatchEvent(new CustomEvent("webmailMessageActionCompleted", { detail: { action } }));
        }).catch(function (err) {
            globalThis.AmmonlyDebug?.(err);
        });
    }

    function initBulkMessageActions() {
        if (document.__ammonlyWebmailBulkBound) return;
        document.__ammonlyWebmailBulkBound = true;
        document.addEventListener("change", function (e) {
            if (e.target.id === "webmail-select-all-page") {
                handleBulkSelectAll(e.target.checked);
                return;
            }

            if (e.target.classList.contains("webmail-row-checkbox")) {
                handleRowCheckboxChange(e.target);
            }
        });

        document.addEventListener("click", function (e) {
            const btnScope = e.target.closest("#btn-webmail-select-all-scope");
            if (btnScope) {
                e.preventDefault();
                const current = root.AmmonlyWebmailSelection?.isAllScopeSelected();
                const nextState = !current;
                root.AmmonlyWebmailSelection?.setAllScopeSelected(nextState);
                if (nextState) {
                    document.querySelectorAll(".webmail-message-row").forEach((r) => r.classList.add("selected"));
                }
                root.AmmonlyWebmailSelection?.updateBulkToolbarUI();
                return;
            }

            const clearBtn = e.target.closest("#btn-webmail-clear-selection");
            if (clearBtn) {
                e.preventDefault();
                root.AmmonlyWebmailMessages?.clearAutoMarkAsReadTimer();
                root.AmmonlyWebmailSelection?.setAllScopeSelected(false);
                document.querySelectorAll(".webmail-message-row").forEach((r) => r.classList.remove("selected"));
                root.AmmonlyWebmailSelection?.updateBulkToolbarUI();
                return;
            }

            const bulkBtn = e.target.closest(".webmail-bulk-action-btn");
            if (bulkBtn) {
                e.preventDefault();
                root.AmmonlyWebmailMessages?.clearAutoMarkAsReadTimer();
                const action = bulkBtn.getAttribute("data-action");
                const toolbar = document.getElementById("webmail-bulk-toolbar");
                if (action && toolbar) {
                    executeBulkAction(action, toolbar);
                }
            }
        });
    }

    function handleCommandButton(cmdBtn) {
        const cmd = cmdBtn.getAttribute("data-command");
        const val = cmdBtn.getAttribute("data-value") || null;
        if (!cmd) {
            return;
        }
        const richWrap = cmdBtn.closest?.(".js-webmail-rich-editor") || null;
        const editor = richWrap
            ? richWrap.querySelector?.("[data-rich-visual]")
            : document.getElementById("compose-editor-body");
        if (editor && !editor.classList?.contains?.("d-none")) {
            editor.focus?.();
        }
        const syncFn = richWrap
            ? () => root.AmmonlyWebmailAppearance?.syncRichEditor?.(richWrap)
            : () => root.AmmonlyWebmailCompose?.syncComposeEditorInputs?.();
        if (cmd === "dirLtr" || cmd === "dirRtl") {
            root.AmmonlyEmailComposerForm?.applyParagraphDirection?.(editor, cmd === "dirRtl" ? "rtl" : "ltr");
            syncFn();
            return;
        }
        document.execCommand(cmd, false, val);
        syncFn();
    }

    function handleMobileMessageRowClick(msgRow, e) {
        const ws = document.getElementById("webmail-workspace");
        const isDrilldownMode = root.innerWidth < 768 || ws?.getAttribute("data-layout") === "list";
        if (msgRow && !e.target.closest(".webmail-checkbox-cell, .webmail-row-actions") && isDrilldownMode) {
            if (ws) {
                ws.classList.add("is-viewing-message");
                try {
                    root.history.pushState({ webmailMobileView: "preview" }, "");
                } catch (err) {
                    globalThis.AmmonlyDebug?.(err);
                }
            }
            const previewCont = document.getElementById("webmail-preview-container");
            if (previewCont) {
                globalThis.AmmonlyDom.emptyState(previewCont, {
                    spinner: true,
                    spinnerClass: "spinner-border text-primary mb-2",
                    className: "d-flex flex-column align-items-center justify-content-center h-100 p-4 text-muted",
                    message: __t("Loading messages..."),
                });
            }
        }
    }

    function addSieveRuleRow() {
        const cont = document.getElementById("webmail-sieve-rules-container");
        const firstRow = cont?.querySelector(".js-sieve-rule-row");
        if (!cont || !firstRow || cont.querySelectorAll(".js-sieve-rule-row").length >= 50) {
            return;
        }
        const clone = /** @type {HTMLElement} */ (firstRow.cloneNode(true));
        clone.querySelectorAll("input[type='text']").forEach((inp) => { inp.value = ""; });
        const nameInp = clone.querySelector("input[name='rule_name[]']");
        if (nameInp) {
            nameInp.value = "Rule #" + (cont.querySelectorAll(".js-sieve-rule-row").length + 1);
        }
        cont.appendChild(clone);
    }

    function removeSieveRuleRow(actionEl) {
        const row = actionEl.closest(".js-sieve-rule-row");
        const cont = document.getElementById("webmail-sieve-rules-container");
        if (!row || !cont) {
            return;
        }
        if (cont.querySelectorAll(".js-sieve-rule-row").length > 1) {
            row.remove();
            return;
        }
        row.querySelectorAll("input[type='text']").forEach((inp) => { inp.value = ""; });
    }

    function isDrawerFoldersMode(ws) {
        return root.innerWidth < 768 || Boolean(ws && ws.clientWidth > 0 && ws.clientWidth <= 1040);
    }

    const DIRECT_ACTION_HANDLERS = {
        "toggle-folders": () => {
            const ws = document.getElementById("webmail-workspace");
            if (isDrawerFoldersMode(ws)) {
                document.getElementById("webmail-folders-pane")?.classList.remove("is-collapsed");
                ws?.classList.toggle("is-mobile-folders-open");
            } else {
                ws?.classList.remove("is-mobile-folders-open");
                root.webmailToggleFoldersPane?.();
            }
        },
        "back-to-list": () => {
            document.getElementById("webmail-workspace")?.classList.remove("is-viewing-message");
            if (root.history.state?.webmailMobileView === "preview") root.history.back();
        },
        "open-standalone": () => root.webmailOpenStandalone?.(),
        "fetch-new-mail": () => root.webmailFetchNewMail?.(),
        "print-message": () => root.webmailPrintMessage?.(),
        "prev-message": () => root.webmailSelectPrevMessage?.(),
        "next-message": () => root.webmailSelectNextMessage?.(),
        "close-compose": () => document.getElementById("webmail-compose-container")?.replaceChildren(),
        "submit-compose": () => document.getElementById("webmail-compose-submit-btn")?.click(),
        "trigger-file-upload": () => document.getElementById("compose-file-input")?.click(),
        "close-settings": () => document.getElementById("webmail-settings-modal-container")?.replaceChildren(),
        "close-source-modal": () => root.webmailCloseSourceModal?.(),
        "close-attachment-preview": () => root.webmailCloseSourceModal?.(),
        "preview-zoom-in": () => root.webmailTransformPreviewImage?.(25, 0, false),
        "preview-zoom-out": () => root.webmailTransformPreviewImage?.(-25, 0, false),
        "preview-zoom-reset": () => root.webmailTransformPreviewImage?.(0, 0, true),
        "preview-rotate-left": () => root.webmailTransformPreviewImage?.(0, -90, false),
        "preview-rotate-right": () => root.webmailTransformPreviewImage?.(0, 90, false),
        "toggle-reader-format": () => root.webmailToggleReaderFormat?.(),
        "toggle-reader-theme": () => root.webmailToggleReaderAttr?.(
            "data-theme", "dark", "ammonly_webmail_reader_theme"
        ),
        "toggle-reader-quotes": () => root.webmailToggleReaderAttr?.(
            "data-collapse-quotes", "1", "ammonly_webmail_collapse_quotes"
        ),
        "toggle-reader-dir": () => root.webmailCycleReaderDirection?.(),
        "toggle-reader-headers": (actionEl) => root.webmailToggleReaderHeaders?.(actionEl),
        "dismiss-mdn-banner": (actionEl) => {
            const bannerId = actionEl.getAttribute("data-target-id");
            if (bannerId) document.getElementById(bannerId)?.remove();
        },
        "copy-source": (actionEl) => root.webmailCopySourceToClipboard?.(actionEl),
        "close-mailbox-info": () => root.webmailCloseMailboxInfoModal?.(),
        "close-mailbox-unassign": () => root.webmailCloseMailboxUnassignModal?.(),
        "close-folder-modal": () => root.webmailCloseFolderModal?.(),
        "close-folder-delete": () => root.webmailCloseFolderDeleteModal?.(),
        "open-webmail-shortcuts": () => root.AmmonlyWebmailShortcuts?.openCheatsheetModal?.(),
        "open-webmail-folder-move-modal": () => root.AmmonlyWebmailPreviewToolbar?.openModal?.(
            "webmail-move-folder-modal", "#webmail-target-folder-select"
        ),
        "open-webmail-charset-modal": () => root.AmmonlyWebmailPreviewToolbar?.openModal?.(
            "webmail-charset-modal", "#webmail-charset-select"
        ),
        "add-sieve-rule": () => addSieveRuleRow(),
        "remove-sieve-rule": (actionEl) => removeSieveRuleRow(actionEl)
    };

    function executeWebmailAction(action, actionEl, e) {
        const handler = DIRECT_ACTION_HANDLERS[action];
        if (handler) {
            e.preventDefault();
            handler(actionEl);
        }
    }

    function initWebmailActionDelegation() {
        if (document.__ammonlyWebmailDelegationBound) return;
        document.__ammonlyWebmailDelegationBound = true;
        document.addEventListener("click", function (e) {
            if (e.target.closest("[data-stop-propagation='true']")) {
                e.stopPropagation();
            }

            const cmdBtn = e.target.closest("[data-command]");
            if (cmdBtn) {
                e.preventDefault();
                if (!e.__ammonlyComposeDirHandled) {
                    handleCommandButton(cmdBtn);
                }
                return;
            }

            const msgRow = e.target.closest(".webmail-message-row");
            handleMobileMessageRowClick(msgRow, e);

            const folderLink = e.target.closest(".webmail-folder-link");
            if (folderLink) {
                const ws = document.getElementById("webmail-workspace");
                ws?.classList.remove("is-mobile-folders-open");
                if (root.innerWidth < 768 || ws?.getAttribute("data-layout") === "list") {
                    ws?.classList.remove("is-viewing-message");
                }
            }

            const wsBackdrop = document.getElementById("webmail-workspace");
            if (wsBackdrop && wsBackdrop.classList.contains("is-mobile-folders-open")) {
                if (!e.target.closest(".webmail-folders-pane") && !e.target.closest("[data-action='toggle-folders']")) {
                    wsBackdrop.classList.remove("is-mobile-folders-open");
                }
            }

            const actionEl = e.target.closest("[data-action]");
            if (actionEl) {
                executeWebmailAction(actionEl.getAttribute("data-action"), actionEl, e);
            }
        });
    }

    function resolveWebmailPasswordInput(btn) {
        const raw = String(btn.getAttribute?.("data-target") || btn.dataset?.target || "").trim();
        if (!raw) return null;
        const id = raw.startsWith("#") ? raw.slice(1) : raw;
        return document.getElementById?.(id) || document.querySelector?.(raw) || null;
    }

    function applyWebmailToggleIcon(icon, isRevealing) {
        if (!icon) return;
        if (icon.classList) {
            icon.classList.toggle("bi-eye", !isRevealing);
            icon.classList.toggle("bi-eye-slash", isRevealing);
            return;
        }
        icon.className = isRevealing ? "bi bi-eye-slash text-primary" : "bi bi-eye";
    }

    function handleWebmailPasswordToggle(e) {
        if (e.__ammonlyPasswordToggled) return;
        const btn = e.target?.closest?.(".btn-toggle-password");
        const input = btn ? resolveWebmailPasswordInput(btn) : null;
        if (!btn || !input) return;
        e.__ammonlyPasswordToggled = true;
        e.preventDefault?.();
        const isPassword = (input.getAttribute?.("type") || input.type) === "password";
        const nextType = isPassword ? "text" : "password";
        input.type = nextType;
        input.setAttribute?.("type", nextType);
        btn.setAttribute?.("aria-pressed", isPassword ? "true" : "false");
        applyWebmailToggleIcon(btn.querySelector?.("i"), isPassword);
    }

    function initPasswordToggle() {
        if (document.__ammonlyWebmailToggleBound) return;
        document.__ammonlyWebmailToggleBound = true;
        document.addEventListener("click", handleWebmailPasswordToggle);
    }

    root.AmmonlyWebmailActions = {
        init: function () {
            initBulkMessageActions();
            initWebmailActionDelegation();
            initPasswordToggle();
        }
    };
})(globalThis);
