/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-modals.js
 * @description Modals, standalone window launcher, message printing, and source viewer helpers.
 */

(function (root) {
    const escapeHtml = (str) => (globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(str)
        : String(str ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#039;"));
    const translate = (key, fallback) => (
        globalThis.AmmonlyI18n?.t?.(key, fallback) || globalThis.__t?.(key, fallback) || fallback
    );

    function sanitizePrintHtml(rawHtml, allowRemoteMedia) {
        if (!rawHtml || typeof rawHtml !== "string") return "";
        if (globalThis.AmmonlyHtmlSanitizer?.sanitizePrintHtml) {
            return globalThis.AmmonlyHtmlSanitizer.sanitizePrintHtml(rawHtml, { blockRemoteMedia: !allowRemoteMedia });
        }
        return escapeHtml(rawHtml);
    }

    function extractSanitizedMailStylesForPrint(srcdoc) {
        const match = String(srcdoc || "").match(/<style\s+id="ammonly-mail-styles">([\s\S]*?)<\/style>/i);
        if (!match) return "";
        const css = match[1];
        if (/<\s*\/?\s*style|@import|expression\s*\(|javascript\s*:/i.test(css)) return "";
        return '<style id="ammonly-mail-styles">' + css + "</style>";
    }

    function extractBodyFromSrcdoc(srcdoc) {
        const bodyMatch = /<body[^>]*>([\s\S]*?)<\/body>/i.exec(srcdoc);
        return bodyMatch ? bodyMatch[1] : srcdoc;
    }

    function decodeReaderCssTag(cssB64) {
        if (!cssB64 || typeof root.atob !== "function") return "";
        try {
            const css = root.atob(cssB64);
            if (/<\s*\/?\s*style|@import|expression\s*\(|javascript\s*:/i.test(css)) return "";
            return '<style id="ammonly-reader-styles">' + css + "</style>";
        } catch {
            return "";
        }
    }

    root.webmailPrintMessage = function () {
        const iframe = document.getElementById("webmail-message-body-iframe");
        const plainReader = document.querySelector(".webmail-plain-text-reader");
        const srcdoc = iframe ? (iframe.getAttribute("srcdoc") || "") : "";
        const readerCssTag = decodeReaderCssTag(iframe ? (iframe.getAttribute("data-iframe-css-b64") || "") : "");
        const imagesUnlocked = /\bimg-src\s+https:/i.test(srcdoc);
        const extractedCssTag = readerCssTag + extractSanitizedMailStylesForPrint(srcdoc);
        const iframeCssHref = (globalThis.AmmonlyUtils?.prefixPath?.("/assets/css/webmail-iframe.css"))
            || "/assets/css/webmail-iframe.css";

        const subjectEl = document.querySelector(".webmail-preview-meta h3");
        const subject = subjectEl ? subjectEl.textContent.trim() : translate("mail.no_subject", "(No subject)");
        const sender = document.querySelector(".webmail-preview-meta .fw-semibold.small")?.textContent?.trim() || "";
        const date = document.querySelector(".webmail-preview-meta .text-nowrap")?.textContent?.trim() || "";
        const to = document.querySelector(".webmail-preview-meta .extra-small")?.textContent?.trim() || "";

        const headerHtml = '<div style="border-bottom: 2px solid #ccc; padding-bottom: 12px; margin-bottom: 20px;">'
            + '<h2 style="margin: 0 0 8px 0; font-size: 20px;">' + escapeHtml(subject) + "</h2>"
            + '<div style="font-size: 13px; color: #555; line-height: 1.5;">'
            + "<div><strong>" + escapeHtml(translate("mail.from", "From:")) + "</strong> "
            + escapeHtml(sender) + "</div>"
            + (to ? "<div><strong>" + escapeHtml(to) + "</strong></div>" : "")
            + "<div><strong>" + escapeHtml(translate("mail.date", "Date:")) + "</strong> "
            + escapeHtml(date) + "</div>"
            + "</div></div>";

        const printFrame = document.createElement("iframe");
        printFrame.setAttribute("sandbox", "allow-same-origin allow-modals");
        printFrame.setAttribute("referrerpolicy", "no-referrer");
        printFrame.style.cssText = "position:fixed;inset-inline-end:0;bottom:0;width:0;height:0;border:0;opacity:0;";

        try {
            const rawPlain = plainReader ? plainReader.textContent : "";
            const cleanBody = iframe
                ? sanitizePrintHtml(extractBodyFromSrcdoc(srcdoc), imagesUnlocked)
                : "<pre>" + escapeHtml(rawPlain) + "</pre>";
            const imgSrcPolicy = imagesUnlocked ? "https: http: data: cid:" : "data: cid:";
            const cspMeta = '<meta http-equiv="Content-Security-Policy" '
                + "content=\"default-src 'none'; style-src 'self' 'unsafe-inline'; img-src " + imgSrcPolicy + ";\">"
                + '<meta name="referrer" content="no-referrer">'
                + '<link rel="stylesheet" href="' + escapeHtml(iframeCssHref) + '">';
            const printContent = '<!DOCTYPE html><html><head><meta charset="utf-8">' + cspMeta + extractedCssTag
                + "<title>" + escapeHtml(subject) + "</title></head><body>"
                + headerHtml + cleanBody + "</body></html>";

            let printed = false;
            const runPrint = () => {
                if (printed) {
                    return;
                }
                printed = true;
                try {
                    printFrame.contentWindow?.focus?.();
                    printFrame.contentWindow?.print?.();
                } finally {
                    setTimeout(() => printFrame.remove(), 1000);
                }
            };

            printFrame.addEventListener?.("load", runPrint, { once: true });
            printFrame.srcdoc = printContent;
            document.body.appendChild(printFrame);
            setTimeout(runPrint, 300);
        } catch {
            printFrame.remove();
            root.print();
        }
    };

    root.webmailCloseSourceModal = function () {
        document.getElementById("webmail-message-source-modal")?.remove();
        document.getElementById("webmail-attachment-preview-modal")?.remove();
        const backdrop = document.getElementById("webmail-source-backdrop")
            || document.getElementById("webmail-attachment-backdrop")
            || document.querySelector(".modal-backdrop");
        backdrop?.remove();
    };

    root.webmailTransformPreviewImage = function (deltaZoom, deltaRotate, reset) {
        const img = document.getElementById("webmail-preview-image-el");
        if (!img) {
            return;
        }
        let zoom = reset ? 100 : Number.parseInt(img.getAttribute("data-zoom") || "100", 10) + deltaZoom;
        let rot = reset ? 0 : (Number.parseInt(img.getAttribute("data-rotate") || "0", 10) + deltaRotate) % 360;
        zoom = Math.max(25, Math.min(400, zoom));
        img.setAttribute("data-zoom", String(zoom));
        img.setAttribute("data-rotate", String(rot));
        img.style.transform = "scale(" + (zoom / 100) + ") rotate(" + rot + "deg)";
        img.style.transition = "transform 150ms ease";
        const label = document.getElementById("webmail-preview-zoom-label");
        if (label) {
            label.textContent = zoom + "%";
        }
    };

    function syncQuoteDetailsState(srcdoc, collapsed) {
        if (collapsed) {
            return srcdoc.replace(
                /<details\s+open(?:\s*="")?\s+class="mail-quote-details"/gi,
                '<details class="mail-quote-details"'
            );
        }
        return srcdoc.replace(/<details\s+class="mail-quote-details"/gi, '<details open class="mail-quote-details"');
    }

    function computeToggledAttrValue(attrName, existingMatch, toggleValue) {
        if (attrName === "data-theme") {
            return existingMatch && existingMatch[1] === "dark" ? "light" : "dark";
        }
        return existingMatch && existingMatch[1] === toggleValue ? "0" : toggleValue;
    }

    root.webmailToggleReaderAttr = function (attrName, toggleValue, storageKey) {
        const iframe = document.getElementById("webmail-message-body-iframe");
        const srcdoc = iframe ? (iframe.getAttribute("srcdoc") || "") : "";
        const htmlTagMatch = srcdoc.match(/<html[^>]*>/i);
        if (!iframe || !htmlTagMatch) {
            return;
        }
        const oldTag = htmlTagMatch[0];
        const attrRegex = new RegExp(attrName + '="([^"]*)"', "i");
        const existing = oldTag.match(attrRegex);
        const nextVal = computeToggledAttrValue(attrName, existing, toggleValue);
        const newTag = existing
            ? oldTag.replace(attrRegex, attrName + '="' + nextVal + '"')
            : oldTag.slice(0, -1) + " " + attrName + '="' + nextVal + '">';
        let nextSrcdoc = srcdoc.replace(oldTag, newTag);
        if (attrName === "data-collapse-quotes") {
            nextSrcdoc = syncQuoteDetailsState(nextSrcdoc, nextVal === "1");
        }
        iframe.setAttribute("srcdoc", nextSrcdoc);
        if (storageKey) {
            try {
                localStorage.setItem(storageKey, nextVal);
            } catch (err) {
                root.AmmonlyDebug?.(err);
            }
        }
    };

    function flashCopiedButtonLabel(btn) {
        const label = btn?.querySelector(".btn-copy-label");
        if (!label) {
            return;
        }
        const orig = label.textContent;
        label.textContent = globalThis.__t ? globalThis.__t("common.copied", "Copied!") : "Copied!";
        btn.classList.add("text-success");
        setTimeout(function () {
            label.textContent = orig;
            btn.classList.remove("text-success");
        }, 2000);
    }

    root.webmailCopySourceToClipboard = function (btn) {
        const pre = document.getElementById("webmail-raw-source-text");
        if (!pre || !navigator.clipboard?.writeText) {
            return;
        }
        const text = pre.textContent || "";
        navigator.clipboard.writeText(text).then(function () {
            flashCopiedButtonLabel(btn);
        });
    };

    function closeModalById(modalId) {
        const modal = document.getElementById(modalId);
        if (!modal) {
            return;
        }
        const nextBackdrop = modal.nextElementSibling;
        if (nextBackdrop?.classList?.contains("modal-backdrop")) {
            nextBackdrop.remove();
        }
        modal.remove();
    }

    root.webmailCloseFolderModal = () => closeModalById("webmail-folder-modal");
    root.webmailCloseFolderDeleteModal = () => closeModalById("webmail-folder-delete-modal");
    root.webmailCloseMailboxInfoModal = () => closeModalById("webmail-mailbox-info-modal");
    root.webmailCloseMailboxUnassignModal = () => closeModalById("webmail-mailbox-unassign-modal");

    function applyReaderIframeAttr(iframe, attrName, value) {
        const srcdoc = iframe.getAttribute("srcdoc") || "";
        const htmlTagMatch = srcdoc.match(/<html[^>]*>/i);
        if (!htmlTagMatch) {
            return;
        }
        const oldTag = htmlTagMatch[0];
        const attrRegex = new RegExp(attrName + '="([^"]*)"', "i");
        const newTag = attrRegex.test(oldTag)
            ? oldTag.replace(attrRegex, attrName + '="' + value + '"')
            : oldTag.slice(0, -1) + " " + attrName + '="' + value + '">';
        if (newTag !== oldTag) {
            iframe.setAttribute("srcdoc", srcdoc.replace(oldTag, newTag));
        }
    }

    root.webmailCycleReaderDirection = function () {
        const order = ["auto", "ltr", "rtl"];
        const plainReader = document.querySelector(".webmail-plain-text-reader");
        const iframe = document.getElementById("webmail-message-body-iframe");
        let current = "auto";
        if (iframe) {
            const srcdoc = iframe.getAttribute("srcdoc") || "";
            const m = srcdoc.match(/<html[^>]*\bdir="([^"]*)"/i);
            if (m && order.includes(m[1])) {
                current = m[1];
            }
        } else if (plainReader) {
            const d = plainReader.getAttribute("dir") || "auto";
            if (order.includes(d)) {
                current = d;
            }
        }
        const nextDir = order[(order.indexOf(current) + 1) % order.length];
        if (iframe) {
            applyReaderIframeAttr(iframe, "dir", nextDir);
        }
        if (plainReader) {
            plainReader.setAttribute("dir", nextDir);
        }
        const dirBadge = document.getElementById("webmail-reader-dir-badge");
        if (dirBadge) {
            dirBadge.textContent = nextDir.toUpperCase();
        }
        try {
            localStorage.setItem("ammonly_webmail_reader_dir", nextDir);
        } catch (err) {
            root.AmmonlyDebug?.(err);
        }
    };

    function resolveSavedIframeTheme(hostTheme) {
        if (hostTheme === "wcag") {
            return "wcag";
        }
        return localStorage.getItem("ammonly_webmail_reader_theme") === "dark" ? "dark" : "light";
    }

    function applySavedDirectionPreference(iframe, plainReader) {
        const savedDir = localStorage.getItem("ammonly_webmail_reader_dir");
        if (savedDir !== "ltr" && savedDir !== "rtl" && savedDir !== "auto") {
            return;
        }
        if (iframe) {
            applyReaderIframeAttr(iframe, "dir", savedDir);
        }
        plainReader?.setAttribute("dir", savedDir);
        const dirBadge = document.getElementById("webmail-reader-dir-badge");
        if (dirBadge) {
            dirBadge.textContent = savedDir === "auto" ? "Auto" : savedDir.toUpperCase();
        }
    }

    function syncSavedReaderPreferences() {
        const iframe = document.getElementById("webmail-message-body-iframe");
        const plainReader = document.querySelector(".webmail-plain-text-reader");
        const hostTheme = document.documentElement.getAttribute("data-theme") || "";
        try {
            if (iframe) {
                applyReaderIframeAttr(iframe, "data-theme", resolveSavedIframeTheme(hostTheme));
                if (localStorage.getItem("ammonly_webmail_collapse_quotes") === "1") {
                    applyReaderIframeAttr(iframe, "data-collapse-quotes", "1");
                }
            }
            applySavedDirectionPreference(iframe, plainReader);
        } catch (err) {
            root.AmmonlyDebug?.(err);
        }
    }

    if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
        document.addEventListener("htmx:afterSwap", function (evt) {
            const tId = evt.detail?.target?.id || "";
            if (tId === "webmail-preview-container") {
                syncSavedReaderPreferences();
            }
        });
        document.addEventListener("click", function (evt) {
            const target = evt.target;
            if (!(target instanceof Element)) {
                return;
            }
            if (
                target.id === "webmail-attachment-backdrop"
                || target.id === "webmail-source-backdrop"
                || target.id === "webmail-attachment-preview-modal"
                || target.id === "webmail-message-source-modal"
            ) {
                root.webmailCloseSourceModal?.();
            }
        });
    }

    root.webmailOpenStandalone = function () {
        const currentUrl = new URL(root.location.href);
        currentUrl.pathname = globalThis.AmmonlyUtils?.prefixPath?.("/mail") || "/mail";
        currentUrl.searchParams.set("mode", "standalone");

        const activeFolderLink = document.querySelector(".webmail-folder-link.active");
        const mboxId = activeFolderLink?.getAttribute("data-mailbox-id");
        const folderPath = activeFolderLink?.getAttribute("data-folder-path");
        if (mboxId) {
            currentUrl.searchParams.set("mailbox_id", mboxId);
        }
        if (folderPath) {
            currentUrl.searchParams.set("folder", folderPath);
        }

        const availW = root.screen?.availWidth || 1280;
        const availH = root.screen?.availHeight || 800;
        const width = Math.min(1400, availW);
        const height = Math.min(900, availH);
        const left = Math.max(0, Math.round((availW - width) / 2));
        const top = Math.max(0, Math.round((availH - height) / 2));
        const windowFeatures = "width=" + width + ",height=" + height + ",left=" + left + ",top=" + top
            + ",resizable=yes,scrollbars=yes,status=no,toolbar=no,menubar=no,location=no";

        root.open(currentUrl.toString(), "ammonly_webmail_standalone", windowFeatures)?.focus?.();
    };

    const previousFetchNewMail = typeof root.webmailFetchNewMail === "function" ? root.webmailFetchNewMail : null;

    root.webmailRefreshActiveWorkspace = function () {
        const icon = document.getElementById("btn-webmail-fetch-mail")?.querySelector("i") || null;
        icon?.classList.add("spin-animation");

        if (previousFetchNewMail && previousFetchNewMail !== root.webmailFetchNewMail) {
            try {
                previousFetchNewMail();
            } catch (err) {
                root.AmmonlyDebug?.(err);
            }
        }

        const msgRefresh = document.getElementById("btn-webmail-refresh-messages")
            || document.querySelector('.webmail-list-pane [hx-get*="refresh=1"]');
        if (msgRefresh && root.htmx) {
            root.htmx.trigger(msgRefresh, "click");
        }
        root.webmailRefreshFolderTree?.();
        setTimeout(() => icon?.classList.remove("spin-animation"), 1500);
    };

    root.webmailFetchNewMail = root.webmailRefreshActiveWorkspace;
    root.AmmonlyWebmailModals = { escapeHtml, sanitizePrintHtml };
})(globalThis);
