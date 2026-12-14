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
        }).then(function () {
            document.body.dispatchEvent(new CustomEvent("webmailMessageActionCompleted", { detail: { action } }));
        }).catch(function (err) {
            globalThis.AmmonlyDebug?.(err);
        });
    }

    function initBulkMessageActions() {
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
        const editor = document.getElementById("compose-editor-body");
        if (editor && !editor.classList.contains("d-none")) {
            editor.focus();
        }
        if (cmd === "dirLtr" || cmd === "dirRtl") {
            root.AmmonlyEmailComposerForm?.applyParagraphDirection?.(editor, cmd === "dirRtl" ? "rtl" : "ltr");
            root.AmmonlyWebmailCompose?.syncComposeEditorInputs?.();
            return;
        }
        document.execCommand(cmd, false, val);
        root.AmmonlyWebmailCompose?.syncComposeEditorInputs?.();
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
                previewCont.innerHTML = (
                    '<div class="d-flex flex-column align-items-center justify-content-center h-100 p-4 text-muted">' +
                    '<div class="spinner-border text-primary mb-2" role="status"></div>' +
                    '<span class="small">' + __t("Loading messages...") + '</span></div>'
                );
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

    function executeWebmailAction(action, actionEl, e) {
        switch (action) {
            case "toggle-folders": {
                e.preventDefault();
                const ws = document.getElementById("webmail-workspace");
                if (isDrawerFoldersMode(ws)) {
                    document.getElementById("webmail-folders-pane")?.classList.remove("is-collapsed");
                    ws?.classList.toggle("is-mobile-folders-open");
                } else {
                    ws?.classList.remove("is-mobile-folders-open");
                    root.webmailToggleFoldersPane?.();
                }
                break;
            }
            case "back-to-list":
                e.preventDefault();
                document.getElementById("webmail-workspace")?.classList.remove("is-viewing-message");
                if (root.history.state?.webmailMobileView === "preview") {
                    root.history.back();
                }
                break;
            case "open-standalone":
                e.preventDefault();
                root.webmailOpenStandalone?.();
                break;
            case "fetch-new-mail":
                e.preventDefault();
                root.webmailFetchNewMail?.();
                break;
            case "print-message":
                e.preventDefault();
                root.webmailPrintMessage?.();
                break;
            case "prev-message":
                e.preventDefault();
                root.webmailSelectPrevMessage?.();
                break;
            case "next-message":
                e.preventDefault();
                root.webmailSelectNextMessage?.();
                break;
            case "close-compose":
                e.preventDefault();
                document.getElementById("webmail-compose-container")?.replaceChildren();
                break;
            case "submit-compose":
                e.preventDefault();
                document.getElementById("webmail-compose-submit-btn")?.click();
                break;
            case "trigger-file-upload":
                e.preventDefault();
                document.getElementById("compose-file-input")?.click();
                break;
            case "close-settings":
                e.preventDefault();
                document.getElementById("webmail-settings-modal-container")?.replaceChildren();
                break;
            case "close-source-modal":
            case "close-attachment-preview":
                e.preventDefault();
                root.webmailCloseSourceModal?.();
                break;
            case "preview-zoom-in":
                e.preventDefault();
                root.webmailTransformPreviewImage?.(25, 0, false);
                break;
            case "preview-zoom-out":
                e.preventDefault();
                root.webmailTransformPreviewImage?.(-25, 0, false);
                break;
            case "preview-zoom-reset":
                e.preventDefault();
                root.webmailTransformPreviewImage?.(0, 0, true);
                break;
            case "preview-rotate-left":
                e.preventDefault();
                root.webmailTransformPreviewImage?.(0, -90, false);
                break;
            case "preview-rotate-right":
                e.preventDefault();
                root.webmailTransformPreviewImage?.(0, 90, false);
                break;
            case "toggle-reader-theme":
                e.preventDefault();
                root.webmailToggleReaderAttr?.("data-theme", "dark", "ammonly_webmail_reader_theme");
                break;
            case "toggle-reader-quotes":
                e.preventDefault();
                root.webmailToggleReaderAttr?.("data-collapse-quotes", "1", "ammonly_webmail_collapse_quotes");
                break;
            case "toggle-reader-dir":
                e.preventDefault();
                root.webmailCycleReaderDirection?.();
                break;
            case "dismiss-mdn-banner": {
                e.preventDefault();
                const bannerId = actionEl.getAttribute("data-target-id");
                if (bannerId) {
                    document.getElementById(bannerId)?.remove();
                }
                break;
            }
            case "copy-source":
                e.preventDefault();
                root.webmailCopySourceToClipboard?.(actionEl);
                break;
            case "close-mailbox-info":
                e.preventDefault();
                root.webmailCloseMailboxInfoModal?.();
                break;
            case "close-mailbox-unassign":
                e.preventDefault();
                root.webmailCloseMailboxUnassignModal?.();
                break;
            case "close-folder-modal":
                e.preventDefault();
                root.webmailCloseFolderModal?.();
                break;
            case "close-folder-delete":
                e.preventDefault();
                root.webmailCloseFolderDeleteModal?.();
                break;
            case "open-webmail-shortcuts":
                e.preventDefault();
                root.AmmonlyWebmailShortcuts?.openCheatsheetModal?.();
                break;
            case "add-sieve-rule":
                e.preventDefault();
                addSieveRuleRow();
                break;
            case "remove-sieve-rule":
                e.preventDefault();
                removeSieveRuleRow(actionEl);
                break;
        }
    }

    function initWebmailActionDelegation() {
        document.addEventListener("click", function (e) {
            if (e.target.closest("[data-stop-propagation='true']")) {
                e.stopPropagation();
            }

            const cmdBtn = e.target.closest("[data-command]");
            if (cmdBtn) {
                e.preventDefault();
                handleCommandButton(cmdBtn);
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

    function initPasswordToggle() {
        document.addEventListener("click", function (e) {
            const btn = e.target.closest(".btn-toggle-password");
            if (!btn) {
                return;
            }
            e.preventDefault();
            const targetId = btn.getAttribute("data-target");
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }
            const isPassword = input.getAttribute("type") === "password";
            input.setAttribute("type", isPassword ? "text" : "password");
            const icon = btn.querySelector("i");
            if (icon) {
                icon.className = isPassword ? "bi bi-eye-slash text-primary" : "bi bi-eye";
            }
        });
    }

    root.AmmonlyWebmailActions = {
        init: function () {
            initBulkMessageActions();
            initWebmailActionDelegation();
            initPasswordToggle();
        }
    };
})(globalThis);
