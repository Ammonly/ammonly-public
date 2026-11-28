/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file document-versions.js
 * @description Detail View: Document Versions Manager, historical revisions, and rollback client.
 * @module Engine/DocumentVersions
 */
(() => {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            return meta.getAttribute("content");
        }
        const bodyHeaders = document.body.getAttribute("hx-headers");
        if (bodyHeaders) {
            try {
                const parsed = JSON.parse(bodyHeaders);
                return parsed["X-CSRF-Token"] || "";
            } catch {
                return "";
            }
        }
        return "";
    }

    function showToast(message, type = "success") {
        if (globalThis.AmmonlyUtils?.showToast) {
            globalThis.AmmonlyUtils.showToast(type, message);
            return;
        }
        if (globalThis.AppToast && typeof globalThis.AppToast.show === "function") {
            globalThis.AppToast.show(message, type);
            return;
        }
        if (typeof globalThis.showToast === "function") {
            globalThis.showToast(type, message);
        }
    }

    function prefixApiPath(path) {
        return globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(path) : path;
    }

    function escapeHtml(str) {
        if (str === null || str === undefined) return "";
        return String(str)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function handleRollbackSuccess() {
        showToast(__t("Selected version restored successfully!"), "success");
        setTimeout(() => globalThis.location.reload(), 600);
    }

    function renderVersionItemHtml(v) {
        const safeId = escapeHtml(v.id);
        const safeVerNum = escapeHtml(v.version_number);
        const safeVerType = escapeHtml(v.version_type);
        const isCurrentBadge = v.is_current
            ? `<span class="badge bg-success-subtle text-success border border-success-subtle">` +
              `<i class="bi bi-check2 me-1"></i>${__t("Current version")}</span>`
            : "";
        const rollbackBtn = !v.is_current
            ? `<button type="button"
                       class="btn btn-sm btn-outline-warning js-btn-rollback"
                       data-version-id="${safeId}"
                       data-version-number="${safeVerNum}">
                   <i class="bi bi-arrow-counterclockwise me-1"></i> ${__t("Restore")}
               </button>`
            : "";
        const verNumBadge = `<span class="badge bg-primary-subtle text-primary border ` +
            `border-primary-subtle font-monospace fs-5 px-2.5 py-1">v${safeVerNum}</span>`;
        const verTypeBadge = `<span class="badge bg-secondary-subtle text-secondary border ` +
            `border-secondary-subtle text-uppercase">${safeVerType}</span>`;
        const verTagBadge = v.version_tag
            ? `<span class="badge bg-info-subtle text-info border border-info-subtle">` +
              `${escapeHtml(v.version_tag)}</span>`
            : "";
        const summaryHtml = v.change_summary
            ? `<p class="mt-2 mb-1 text-body small">${escapeHtml(v.change_summary)}</p>`
            : "";
        const createdAtLabel = v.created_at ? escapeHtml(String(v.created_at).slice(0, 16)) : "";

        return `
            <li class="list-group-item document-version-item p-3">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="d-flex align-items-center gap-2">
                        ${verNumBadge}
                        ${isCurrentBadge}
                        ${verTypeBadge}
                        ${verTagBadge}
                    </div>
                    <div>${rollbackBtn}</div>
                </div>
                ${summaryHtml}
                <div class="text-secondary small mt-2 d-flex align-items-center gap-3">
                    <span><i class="bi bi-calendar3 me-1"></i>${createdAtLabel}</span>
                </div>
            </li>`;
    }

    function submitCreateVersionRequest(docId, formEl, onCreated) {
        const formData = new FormData(formEl);
        const payload = {
            version_type: formData.get("version_type") || "minor",
            version_tag: formData.get("version_tag") || "",
            change_summary: formData.get("change_summary") || "",
        };

        fetch(prefixApiPath(`/api/v1/documents/${encodeURIComponent(docId)}/versions`), {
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
            fetch(prefixApiPath(`/api/v1/documents/${encodeURIComponent(docId)}/versions`))
                .then((r) => r.json())
                .then((res) => {
                    if (res.success && Array.isArray(res.data)) {
                        renderVersionsList(res.data);
                    }
                })
                .catch((err) => console.error("Failed to load versions:", err));
        }

        function renderVersionsList(versions) {
            if (versions.length === 0) {
                listEl.innerHTML = `
                    <li class="list-group-item text-center text-muted py-4">
                        ${__t("No saved archive versions.")}
                    </li>`;
                return;
            }
            listEl.innerHTML = versions.map(renderVersionItemHtml).join("");
        }

        listEl.addEventListener("click", (e) => {
            const btn = e.target.closest(".js-btn-rollback");
            if (!btn) {
                return;
            }
            const promptMsg = `${__t("Are you sure you want to restore the document to version v")}`
                + `${btn.dataset.versionNumber}?`;
            if (confirm(promptMsg)) {
                rollbackVersion(btn.dataset.versionId);
            }
        });

        function rollbackVersion(versionId) {
            const url = prefixApiPath(
                `/api/v1/documents/${encodeURIComponent(docId)}/versions/${encodeURIComponent(versionId)}/rollback`
            );
            fetch(url, {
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
