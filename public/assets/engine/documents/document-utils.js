/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file document-utils.js
 * @description Utility helpers for file sizes, extension badge classes, and HTML escaping.
 * @module Engine/DocumentUtils
 */
(() => {
    function formatFileSize(bytes) {
        if (!bytes || bytes === 0) {
            return "0 B";
        }
        const k = 1024;
        const sizes = ["B", "KB", "MB", "GB"];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return Number.parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + " " + sizes[i];
    }

    function getExtensionBadgeClass(ext) {
        const e = (ext || "").toLowerCase();
        if (["pdf"].includes(e)) return "badge-ext-pdf";
        if (["doc", "docx", "odt", "rtf"].includes(e)) return "badge-ext-doc";
        if (["xls", "xlsx", "csv", "ods"].includes(e)) return "badge-ext-xls";
        if (["ppt", "pptx", "odp"].includes(e)) return "badge-ext-ppt";
        if (["zip", "7z", "tar", "gz"].includes(e)) return "badge-ext-zip";
        if (["png", "jpg", "jpeg", "webp", "gif", "svg"].includes(e)) return "badge-ext-img";
        return "badge-ext-zip";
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

    globalThis.AmmonlyDocumentUtils = {
        formatFileSize,
        getExtensionBadgeClass,
        escapeHtml,
    };
})();
