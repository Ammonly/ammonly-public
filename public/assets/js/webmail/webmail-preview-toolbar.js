/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-preview-toolbar.js
 * @description Priority-plus automatic toolbar overflow controller & Move-to-Folder / Character-Encoding modal handlers
 *              for the Webmail reading pane.
 */

(function (root) {
    function getCsrf() {
        return root.AmmonlyWebmailTree ? root.AmmonlyWebmailTree.getCsrfToken() : "";
    }

    function syncOverflowMenuDividers(menuList) {
        if (!menuList) return;
        let seenVisible = false;
        let lastDivider = null;
        for (const li of Array.from(menuList.children || [])) {
            if (li.classList?.contains("webmail-overflow-divider")) {
                li.classList.toggle("d-none", !seenVisible);
                if (seenVisible) lastDivider = li;
                seenVisible = false;
            } else if (!li.classList?.contains("d-none")) {
                seenVisible = true;
            }
        }
        if (!seenVisible && lastDivider) lastDivider.classList.add("d-none");
    }

    function resetToolbarOverflowState(toolbar, candidates, mirrors, overflowWrap) {
        toolbar.classList.remove("is-labels-collapsed");
        candidates.forEach((el) => el.classList.remove("is-overflow-hidden"));
        mirrors.forEach((li) => li.classList.add("d-none"));
        overflowWrap?.classList.add("d-none");
    }

    function revealMirrorsForKey(mirrors, key) {
        for (const li of mirrors) {
            if (li.getAttribute("data-overflow-mirror") === key) {
                li.classList.remove("d-none");
            }
        }
    }

    function collapseOverflowingItems(toolbar, candidates, mirrors) {
        const sorted = candidates.slice().sort((a, b) => (
            Number.parseInt(a.getAttribute("data-overflow-priority") || "99", 10)
            - Number.parseInt(b.getAttribute("data-overflow-priority") || "99", 10)
        ));
        let hiddenCount = 0;
        for (const item of sorted) {
            if (toolbar.scrollWidth <= toolbar.clientWidth) break;
            item.classList.add("is-overflow-hidden");
            hiddenCount += 1;
            revealMirrorsForKey(mirrors, item.getAttribute("data-overflow-key"));
        }
        return hiddenCount;
    }

    function syncPreviewToolbarOverflow(explicitToolbar) {
        const toolbar = explicitToolbar || document.getElementById("webmail-preview-toolbar");
        if (!toolbar) return;
        const overflowWrap = toolbar.querySelector("#webmail-preview-overflow, .webmail-action-overflow");
        const menuList = toolbar.querySelector("#webmail-overflow-menu-list");
        const candidates = Array.from(toolbar.querySelectorAll("[data-overflow-key]"));
        const mirrors = menuList ? Array.from(menuList.querySelectorAll("[data-overflow-mirror]")) : [];

        resetToolbarOverflowState(toolbar, candidates, mirrors, overflowWrap);
        const availWidth = toolbar.clientWidth || 0;
        if (availWidth <= 0 || toolbar.scrollWidth <= availWidth) {
            syncOverflowMenuDividers(menuList);
            return;
        }

        toolbar.classList.add("is-labels-collapsed");
        if (toolbar.scrollWidth > availWidth) {
            overflowWrap?.classList.remove("d-none");
            if (collapseOverflowingItems(toolbar, candidates, mirrors) === 0) {
                overflowWrap?.classList.add("d-none");
            }
        }
        syncOverflowMenuDividers(menuList);
    }

    function closeModal(modalEl) {
        if (!modalEl) return;
        const inst = root.bootstrap?.Modal?.getInstance?.(modalEl);
        try { inst?.hide?.(); inst?.dispose?.(); } catch (err) { globalThis.AmmonlyDebug?.(err); }
        modalEl.classList?.remove("show", "d-block");
        modalEl.setAttribute?.("aria-hidden", "true");
        document.querySelectorAll?.(".modal-backdrop").forEach((bd) => bd.remove());
        document.body?.classList?.remove("modal-open");
        document.body?.style?.removeProperty?.("overflow");
        document.body?.style?.removeProperty?.("padding-right");
    }

    function openModal(modalId, focusSelector) {
        const modalEl = document.getElementById(modalId);
        if (!modalEl) return;
        if (root.bootstrap?.Modal) {
            root.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        } else {
            modalEl.classList?.add("show", "d-block");
            modalEl.removeAttribute?.("aria-hidden");
        }
        if (focusSelector) modalEl.querySelector?.(focusSelector)?.focus?.();
    }

    function submitFolderForm(form) {
        const action = form.querySelector?.("[name='action']")?.value || "move";
        const targetFolder = form.querySelector?.("[name='target_folder']")?.value || "";
        if (!targetFolder) return;
        const formData = new FormData();
        formData.append("mailbox_id", form.getAttribute("data-mailbox-id") || "");
        formData.append("folder", form.getAttribute("data-folder") || "INBOX");
        formData.append("uid", form.getAttribute("data-uid") || "");
        formData.append("target_folder", targetFolder);
        formData.append("action", action);
        const rawUrl = form.getAttribute("data-action-url") || "/htmx/mail/messages/action";
        const actionUrl = globalThis.AmmonlyUtils?.prefixPath?.(rawUrl) || rawUrl;
        closeModal(form.closest?.(".modal") || document.getElementById("webmail-move-folder-modal"));
        globalThis.AmmonlyApiClient.raw(actionUrl, {
            method: "POST", headers: { "X-CSRF-Token": getCsrf() }, body: formData
        }).then(function () {
            if (action === "move") root.AmmonlyWebmailMessages?.renderEmptyPreviewPlaceholder?.();
            document.body?.dispatchEvent?.(
                new CustomEvent("webmailMessageActionCompleted", { detail: { action, targetFolder } })
            );
        }).catch((err) => globalThis.AmmonlyDebug?.(err));
    }

    function submitCharsetForm(form) {
        const baseUrl = form.getAttribute("data-preview-base-url") || "";
        if (!baseUrl) return;
        const cs = form.querySelector?.("[name='charset_override']")?.value || "";
        const nextUrl = cs ? (baseUrl + "&charset_override=" + encodeURIComponent(cs)) : baseUrl;
        closeModal(form.closest?.(".modal") || document.getElementById("webmail-charset-modal"));
        root.htmx?.ajax?.("GET", nextUrl, { target: "#webmail-preview-container", swap: "innerHTML" });
    }

    function init() {
        syncPreviewToolbarOverflow();
        const pane = document.getElementById("webmail-preview-pane");
        if (pane && typeof root.ResizeObserver === "function") {
            new root.ResizeObserver(() => syncPreviewToolbarOverflow()).observe(pane);
        }
        root.addEventListener?.("resize", () => syncPreviewToolbarOverflow());

        document.addEventListener("submit", function (e) {
            const form = e.target;
            if (!form || !form.id) return;
            if (form.id === "webmail-move-folder-form") {
                e.preventDefault();
                submitFolderForm(form);
            } else if (form.id === "webmail-charset-form") {
                e.preventDefault();
                submitCharsetForm(form);
            }
        });

        document.body?.addEventListener?.("htmx:beforeSwap", function (e) {
            if (e.detail?.target?.id === "webmail-preview-container") {
                e.detail.target.querySelectorAll?.(".modal.show")?.forEach(closeModal);
            }
        });
        document.body?.addEventListener?.("htmx:afterSwap", function (e) {
            if (e.detail?.target?.id === "webmail-preview-container") {
                syncPreviewToolbarOverflow();
            }
        });
    }

    root.AmmonlyWebmailPreviewToolbar = {
        syncPreviewToolbarOverflow: syncPreviewToolbarOverflow,
        openModal: openModal,
        closeModal: closeModal,
        submitFolderForm: submitFolderForm,
        submitCharsetForm: submitCharsetForm,
        init: init
    };
})(globalThis);
