/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file document-versions.js
 * @description Detail View: Document Versions Manager, historical revisions, and rollback client.
 * @module Engine/DocumentVersions
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const askConfirm = (msg) => (globalThis.AmmonlyModal?.confirm
        ? globalThis.AmmonlyModal.confirm(msg)
        : Promise.resolve(typeof globalThis["confirm"] !== "function" || Boolean(globalThis["confirm"](msg))));
    const getCsrfToken = () => globalThis.AmmonlyApiClient?.getCsrfToken?.()
        || globalThis.AmmonlyUtils?.getCsrfToken?.();

    const showToast = (msg, type = "info") => (globalThis.AmmonlyUtils?.showToast
        ? globalThis.AmmonlyUtils.showToast(type, msg)
        : (globalThis.ToastNotifier?.show?.(msg, type) ?? globalThis.showToast?.(msg, type)));

    function prefixApiPath(path) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(path) : path;
    }

    function handleRollbackSuccess() {
        showToast(__t("Selected version restored successfully!"), "success");
        setTimeout(() => globalThis.location.reload(), 600);
    }

    function renderVersionItemNode(v) {
        const dom = globalThis.AmmonlyDom;
        const verNumBadge = dom.el(
            "span",
            "badge bg-primary-subtle text-primary border border-primary-subtle font-monospace fs-5 px-2.5 py-1",
            [`v${String(v.version_number ?? "")}`]
        );
        const isCurrentBadge = v.is_current
            ? dom.el("span", "badge bg-success-subtle text-success border border-success-subtle", [
                dom.icon("bi bi-check2 me-1"),
                __t("Current version"),
            ])
            : null;
        const verTypeBadge = dom.el(
            "span",
            "badge bg-secondary-subtle text-secondary border border-secondary-subtle text-uppercase",
            [String(v.version_type ?? "")]
        );
        const verTagBadge = v.version_tag
            ? dom.el("span", "badge bg-info-subtle text-info border border-info-subtle", [String(v.version_tag)])
            : null;
        const rollbackBtn = !v.is_current
            ? dom.el("button", {
                type: "button",
                className: "btn btn-sm btn-outline-warning js-btn-rollback",
                dataset: {
                    versionId: String(v.id ?? ""),
                    versionNumber: String(v.version_number ?? ""),
                },
            }, [dom.icon("bi bi-arrow-counterclockwise me-1"), ` ${__t("Restore")}`])
            : null;
        const summaryNode = v.change_summary
            ? dom.el("p", "mt-2 mb-1 text-body small", [String(v.change_summary)])
            : null;
        const createdAtLabel = v.created_at ? String(v.created_at).slice(0, 16) : "";
        return dom.el("li", "list-group-item document-version-item p-3", [
            dom.el("div", "d-flex align-items-center justify-content-between flex-wrap gap-2", [
                dom.el("div", "d-flex align-items-center gap-2", [
                    verNumBadge, isCurrentBadge, verTypeBadge, verTagBadge,
                ]),
                dom.el("div", "", [rollbackBtn]),
            ]),
            summaryNode,
            dom.el("div", "text-secondary small mt-2 d-flex align-items-center gap-3", [
                dom.el("span", "", [dom.icon("bi bi-calendar3 me-1"), createdAtLabel]),
            ]),
        ]);
    }

    function submitCreateVersionRequest(docId, formEl, onCreated) {
        const formData = new FormData(formEl);
        const payload = {
            version_type: formData.get("version_type") || "minor",
            version_tag: formData.get("version_tag") || "",
            change_summary: formData.get("change_summary") || "",
        };

        globalThis.AmmonlyApiClient.raw(prefixApiPath(`/api/v1/documents/${encodeURIComponent(docId)}/versions`), {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-Token": getCsrfToken(),
            },
            body: JSON.stringify(payload),
        })
            .then((r) => r.json())
            .then((res) => {
                if (!res.success) {
                    showToast(res.message || __t("Error saving version."), "danger");
                    return;
                }
                showToast(__t("New document version created!"), "success");
                const modalEl = document.getElementById(`modal-create-document-version-${docId}`);
                globalThis.bootstrap?.Modal?.getInstance(modalEl)?.hide();
                formEl.reset();
                onCreated();
            })
            .catch((err) => showToast(err.message, "danger"));
    }

    function setupDocumentVersionsTab(container) {
        if (container.dataset.initialized === "true") {
            return;
        }
        container.dataset.initialized = "true";

        const docId = container.dataset.documentId;
        const listEl = container.querySelector(".js-document-versions-list");
        const submitBtn = container.querySelector(".js-btn-submit-create-version");
        const formEl = container.querySelector(".js-form-create-version");

        function fetchVersions() {
            globalThis.AmmonlyApiClient.raw(prefixApiPath(`/api/v1/documents/${encodeURIComponent(docId)}/versions`))
                .then((r) => r.json())
                .then((res) => {
                    if (res.success && Array.isArray(res.data)) {
                        renderVersionsList(res.data);
                    }
                })
                .catch((err) => console.error("Failed to load versions:", err));
        }

        function renderVersionsList(versions) {
            const dom = globalThis.AmmonlyDom;
            if (versions.length === 0) {
                dom.setChildren(listEl, [
                    dom.el("li", "list-group-item text-center text-muted py-4", [
                        __t("No saved archive versions."),
                    ]),
                ]);
                return;
            }
            dom.setChildren(listEl, versions.map(renderVersionItemNode));
        }

        listEl.addEventListener("click", async (e) => {
            const btn = e.target.closest(".js-btn-rollback");
            if (!btn) {
                return;
            }
            const promptMsg = `${__t("Are you sure you want to restore the document to version v")}`
                + `${btn.dataset.versionNumber}?`;
            if (await askConfirm(promptMsg)) {
                rollbackVersion(btn.dataset.versionId);
            }
        });

        function rollbackVersion(versionId) {
            const url = prefixApiPath(
                `/api/v1/documents/${encodeURIComponent(docId)}/versions/${encodeURIComponent(versionId)}/rollback`
            );
            globalThis.AmmonlyApiClient.raw(url, {
                method: "POST",
                headers: { "X-CSRF-Token": getCsrfToken() },
            })
                .then((r) => r.json())
                .then((res) => {
                    if (res.success) {
                        handleRollbackSuccess();
                    } else {
                        showToast(res.message || __t("Error while restoring version."), "danger");
                    }
                })
                .catch((err) => showToast(err.message, "danger"));
        }

        if (submitBtn && formEl) {
            submitBtn.addEventListener("click", () => submitCreateVersionRequest(docId, formEl, fetchVersions));
        }

        fetchVersions();
    }

    globalThis.AmmonlyDocumentVersions = {
        setupDocumentVersionsTab,
    };
})();
