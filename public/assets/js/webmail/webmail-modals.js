/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/js/webmail/webmail-modals.js
 * @description Modals, standalone window launcher, message printing, reader view toggles, and source viewer helpers.
 */

(function (root) {
    const DIR_ORDER = ["auto", "ltr", "rtl"];
    const BAD_STYLE_RE = /<\s*\/?\s*style|@import|expression\s*\(|javascript\s*:/i;
    const escapeHtml = (str) => (globalThis.AmmonlyUtils?.escapeHtml
        ? globalThis.AmmonlyUtils.escapeHtml(str)
        : String(str ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#039;"));
    const translate = (key, fallback) => (
        globalThis.AmmonlyI18n?.t?.(key, fallback) || globalThis.__t?.(key, fallback) || fallback
    );

    function sanitizePrintHtml(rawHtml, allowRemoteMedia) {
        if (!rawHtml || typeof rawHtml !== "string") return "";
        return globalThis.AmmonlyHtmlSanitizer?.sanitizePrintHtml
            ? globalThis.AmmonlyHtmlSanitizer.sanitizePrintHtml(rawHtml, { blockRemoteMedia: !allowRemoteMedia })
            : escapeHtml(rawHtml);
    }

    function decodeReaderCssTag(cssB64) {
        if (!cssB64 || typeof root.atob !== "function") return "";
        try {
            const css = root.atob(cssB64);
            return BAD_STYLE_RE.test(css) ? "" : '<style id="ammonly-reader-styles">' + css + "</style>";
        } catch (err) {
            root.AmmonlyDebug?.(err);
            return "";
        }
    }

    function readIframeSrcdoc(iframe) {
        if (!iframe) return "";
        return (typeof iframe.srcdoc === "string" && iframe.srcdoc) || iframe.getAttribute?.("srcdoc") || "";
    }
    function writeIframeSrcdoc(iframe, nextSrcdoc) {
        if (!iframe) return;
        if ("srcdoc" in iframe) iframe.srcdoc = nextSrcdoc;
        iframe.setAttribute?.("srcdoc", nextSrcdoc);
    }
    function readStorageSafe(key) {
        try { return (key && localStorage.getItem(key)) || ""; } catch (err) { root.AmmonlyDebug?.(err); return ""; }
    }
    function writeStorageSafe(key, val) {
        if (!key) return;
        try { localStorage.setItem(key, val); } catch (err) { root.AmmonlyDebug?.(err); }
    }

    function buildPrintDocumentHtml(iframe, plainEl) {
        const srcdoc = readIframeSrcdoc(iframe);
        const readerCssTag = decodeReaderCssTag(iframe?.getAttribute?.("data-iframe-css-b64") || "");
        const imagesUnlocked = /\bimg-src(?:\s|&#x20;)+https(?::|&#x3a;)/i.test(srcdoc);
        const mailStyleMatch = srcdoc.match(/<style\s+id="ammonly-mail-styles">([\s\S]*?)<\/style>/i);
        const mailCssTag = (!mailStyleMatch || BAD_STYLE_RE.test(mailStyleMatch[1]))
            ? ""
            : '<style id="ammonly-mail-styles">' + mailStyleMatch[1] + "</style>";
        const iframeCssHref = globalThis.AmmonlyUtils?.prefixPath?.("/assets/css/webmail-iframe.css")
            || "/assets/css/webmail-iframe.css";
        const subject = document.querySelector(".webmail-preview-meta h3")?.textContent?.trim()
            || translate("mail.no_subject", "(No subject)");
        const sender = document.querySelector(".webmail-preview-meta .fw-semibold.small")?.textContent?.trim() || "";
        const date = document.querySelector(".webmail-preview-meta .text-nowrap")?.textContent?.trim() || "";
        const to = document.querySelector(".webmail-preview-meta .extra-small")?.textContent?.trim() || "";
        const toLine = to ? "<div><strong>" + escapeHtml(to) + "</strong></div>" : "";
        const headerHtml = '<div style="border-bottom: 2px solid #ccc; padding-bottom: 12px; margin-bottom: 20px;">'
            + '<h2 style="margin: 0 0 8px 0; font-size: 20px;">' + escapeHtml(subject) + "</h2>"
            + '<div style="font-size: 13px; color: #555; line-height: 1.5;">'
            + "<div><strong>" + escapeHtml(translate("mail.from", "From:")) + "</strong> "
            + escapeHtml(sender) + "</div>"
            + toLine + "<div><strong>" + escapeHtml(translate("mail.date", "Date:")) + "</strong> "
            + escapeHtml(date) + "</div></div></div>";
        const rawPlain = plainEl?.getAttribute?.("data-raw-text") || plainEl?.textContent || "";
        const bodyMatch = /<body[^>]*>([\s\S]*?)<\/body>/i.exec(srcdoc);
        const rawHtmlSource = bodyMatch ? bodyMatch[1] : srcdoc;
        const cleanBody = iframe
            ? sanitizePrintHtml(rawHtmlSource, imagesUnlocked)
            : "<pre>" + escapeHtml(rawPlain) + "</pre>";
        const imgSrcPolicy = imagesUnlocked ? "https: http: data: cid:" : "data: cid:";
        const cspMeta = '<meta http-equiv="Content-Security-Policy" '
            + "content=\"default-src 'none'; style-src 'self' 'unsafe-inline'; img-src " + imgSrcPolicy + ";\">"
            + '<meta name="referrer" content="no-referrer">'
            + '<link rel="stylesheet" href="' + escapeHtml(iframeCssHref) + '">';
        return '<!DOCTYPE html><html><head><meta charset="utf-8">' + cspMeta + readerCssTag + mailCssTag
            + "<title>" + escapeHtml(subject) + "</title></head><body>" + headerHtml + cleanBody + "</body></html>";
    }

    root.webmailPrintMessage = function () {
        const iframe = document.getElementById("webmail-message-body-iframe");
        const plainEl = document.querySelector(".webmail-plain-text-reader");
        const printFrame = document.createElement("iframe");
        printFrame.setAttribute("sandbox", "allow-same-origin allow-modals");
        printFrame.setAttribute("referrerpolicy", "no-referrer");
        printFrame.style.cssText = "position:fixed;inset-inline-end:0;bottom:0;width:0;height:0;border:0;opacity:0;";
        try {
            let printed = false;
            const runPrint = () => {
                if (printed) return;
                printed = true;
                try {
                    printFrame.contentWindow?.focus?.();
                    printFrame.contentWindow?.print?.();
                } finally {
                    setTimeout(() => printFrame.remove(), 1000);
                }
            };
            printFrame.addEventListener?.("load", runPrint, { once: true });
            printFrame.srcdoc = buildPrintDocumentHtml(iframe, plainEl);
            document.body.appendChild(printFrame);
            setTimeout(runPrint, 300);
        } catch (err) {
            root.AmmonlyDebug?.(err);
            printFrame.remove();
            root.print();
        }
    };

    root.webmailCloseSourceModal = function () {
        document.getElementById("webmail-message-source-modal")?.remove();
        document.getElementById("webmail-attachment-preview-modal")?.remove();
        (document.getElementById("webmail-source-backdrop")
            || document.getElementById("webmail-attachment-backdrop")
            || document.querySelector(".modal-backdrop"))?.remove();
    };

    root.webmailTransformPreviewImage = function (deltaZoom, deltaRotate, reset) {
        const img = document.getElementById("webmail-preview-image-el");
        if (!img) return;
        let zoom = reset ? 100 : Number.parseInt(img.getAttribute("data-zoom") || "100", 10) + deltaZoom;
        const rot = reset ? 0 : (Number.parseInt(img.getAttribute("data-rotate") || "0", 10) + deltaRotate) % 360;
        zoom = Math.max(25, Math.min(400, zoom));
        img.setAttribute("data-zoom", String(zoom));
        img.setAttribute("data-rotate", String(rot));
        img.style.transform = "scale(" + (zoom / 100) + ") rotate(" + rot + "deg)";
        img.style.transition = "transform 150ms ease";
        const label = document.getElementById("webmail-preview-zoom-label");
        if (label) label.textContent = zoom + "%";
    };

    function syncQuoteDetailsState(srcdoc, collapsed) {
        return collapsed
            ? srcdoc.replace(
                /<details\s+open(?:\s*="")?\s+class="mail-quote-details"/gi,
                '<details class="mail-quote-details"'
            )
            : srcdoc.replace(/<details\s+class="mail-quote-details"/gi, '<details open class="mail-quote-details"');
    }

    function setToggleButtonActiveState(selector, isActive) {
        const btn = document.querySelector?.(selector);
        if (!btn) return;
        btn.classList?.toggle("btn-primary", isActive);
        btn.classList?.toggle("btn-ghost-secondary", !isActive);
        btn.setAttribute?.("aria-pressed", isActive ? "true" : "false");
    }

    function applyPlainTextQuotesState(plainReader, collapsed) {
        if (!plainReader) return;
        let rawText = plainReader.getAttribute?.("data-raw-text");
        if (rawText === null || rawText === undefined) {
            rawText = plainReader.textContent || "";
            plainReader.setAttribute?.("data-raw-text", rawText);
        }
        if (!collapsed) {
            plainReader.textContent = rawText;
            plainReader.setAttribute?.("data-collapse-quotes", "0");
            return;
        }
        const out = [];
        let inQuote = false;
        for (const line of String(rawText).split(/\r?\n/)) {
            if (/^\s*>/.test(line)) {
                if (!inQuote) out.push("[...]");
                inQuote = true;
            } else {
                inQuote = false;
                out.push(line);
            }
        }
        plainReader.textContent = out.join("\n");
        plainReader.setAttribute?.("data-collapse-quotes", "1");
    }

    function applyPlainTextThemeState(nextTheme) {
        document.querySelector?.(".webmail-preview-body-container")?.setAttribute?.("data-reader-theme", nextTheme);
    }

    function applyReaderIframeAttr(iframe, attrName, value) {
        const srcdoc = readIframeSrcdoc(iframe);
        const htmlTagMatch = srcdoc.match(/<html[^>]*>/i);
        if (!htmlTagMatch) return;
        const oldTag = htmlTagMatch[0];
        const attrRegex = new RegExp(attrName + '="([^"]*)"', "i");
        const newTag = attrRegex.test(oldTag)
            ? oldTag.replace(attrRegex, attrName + '="' + value + '"')
            : oldTag.slice(0, -1) + " " + attrName + '="' + value + '">';
        let nextSrcdoc = newTag !== oldTag ? srcdoc.replace(oldTag, newTag) : srcdoc;
        if (attrName === "data-collapse-quotes") nextSrcdoc = syncQuoteDetailsState(nextSrcdoc, value === "1");
        if (nextSrcdoc !== srcdoc) writeIframeSrcdoc(iframe, nextSrcdoc);
    }

    function readCurrentReaderAttrState(attrName, iframe, plainReader, storageKey) {
        if (iframe) {
            const m = readIframeSrcdoc(iframe).match(/<html[^>]*>/i);
            const attrMatch = m ? m[0].match(new RegExp(attrName + '="([^"]*)"', "i")) : null;
            if (attrMatch) return attrMatch[1];
        }
        if (attrName === "data-collapse-quotes" && plainReader) {
            const pVal = plainReader.getAttribute?.("data-collapse-quotes");
            if (pVal) return pVal;
        }
        if (attrName === "data-theme") {
            const bodyBox = document.querySelector?.(".webmail-preview-body-container");
            const cVal = bodyBox?.getAttribute?.("data-reader-theme");
            if (cVal) return cVal;
        }
        return readStorageSafe(storageKey);
    }

    root.webmailToggleReaderAttr = function (attrName, toggleValue, storageKey) {
        const iframe = document.getElementById("webmail-message-body-iframe");
        const plainReader = document.querySelector?.(".webmail-plain-text-reader") || null;
        const curVal = readCurrentReaderAttrState(attrName, iframe, plainReader, storageKey);
        let nextVal = curVal === toggleValue ? "0" : toggleValue;
        if (attrName === "data-theme") nextVal = curVal === "dark" ? "light" : "dark";

        if (iframe) applyReaderIframeAttr(iframe, attrName, nextVal);
        if (attrName === "data-collapse-quotes") {
            applyPlainTextQuotesState(plainReader, nextVal === "1");
            setToggleButtonActiveState("[data-action='toggle-reader-quotes']", nextVal === "1");
        } else if (attrName === "data-theme") {
            applyPlainTextThemeState(nextVal);
            setToggleButtonActiveState("[data-action='toggle-reader-theme']", nextVal === "dark");
        }
        writeStorageSafe(storageKey, nextVal);
    };

    root.webmailCopySourceToClipboard = function (btn) {
        const pre = document.getElementById("webmail-raw-source-text");
        if (!pre || !navigator.clipboard?.writeText) return;
        navigator.clipboard.writeText(pre.textContent || "").then(function () {
            const label = btn?.querySelector(".btn-copy-label");
            if (!label) return;
            const orig = label.textContent;
            label.textContent = globalThis.__t ? globalThis.__t("common.copied", "Copied!") : "Copied!";
            btn.classList.add("text-success");
            setTimeout(function () {
                label.textContent = orig;
                btn.classList.remove("text-success");
            }, 2000);
        });
    };

    function closeModalById(modalId) {
        const modal = document.getElementById(modalId);
        if (!modal) return;
        if (modal.nextElementSibling?.classList?.contains("modal-backdrop")) modal.nextElementSibling.remove();
        modal.remove();
    }

    root.webmailCloseFolderModal = () => closeModalById("webmail-folder-modal");
    root.webmailCloseFolderDeleteModal = () => closeModalById("webmail-folder-delete-modal");
    root.webmailCloseMailboxInfoModal = () => closeModalById("webmail-mailbox-info-modal");
    root.webmailCloseMailboxUnassignModal = () => closeModalById("webmail-mailbox-unassign-modal");

    function resolveCurrentReaderDirection(iframe, plainReader, dirBadge) {
        const candidates = [
            dirBadge?.getAttribute?.("data-reader-dir"),
            iframe ? readIframeSrcdoc(iframe).match(/<html[^>]*\bdir="([^"]*)"/i)?.[1] : "",
            plainReader?.getAttribute?.("dir"),
            dirBadge?.textContent?.trim(),
            readStorageSafe("ammonly_webmail_reader_dir"),
        ];
        for (const raw of candidates) {
            const norm = String(raw || "").toLowerCase();
            if (DIR_ORDER.includes(norm)) return norm;
        }
        return "auto";
    }

    function syncDirectionBadgeAndButton(dirBadge, dir) {
        if (dirBadge) {
            dirBadge.setAttribute?.("data-reader-dir", dir);
            dirBadge.textContent = dir === "auto" ? "Auto" : dir.toUpperCase();
        }
        setToggleButtonActiveState("[data-action='toggle-reader-dir']", dir !== "auto");
    }

    root.webmailCycleReaderDirection = function () {
        const plainReader = document.querySelector?.(".webmail-plain-text-reader") || null;
        const iframe = document.getElementById("webmail-message-body-iframe");
        const dirBadge = document.getElementById("webmail-reader-dir-badge");
        const current = resolveCurrentReaderDirection(iframe, plainReader, dirBadge);
        const nextDir = DIR_ORDER[(DIR_ORDER.indexOf(current) + 1) % DIR_ORDER.length];
        if (iframe) applyReaderIframeAttr(iframe, "dir", nextDir);
        plainReader?.setAttribute?.("dir", nextDir);
        syncDirectionBadgeAndButton(dirBadge, nextDir);
        writeStorageSafe("ammonly_webmail_reader_dir", nextDir);
    };

    function syncSavedReaderPreferences() {
        const iframe = document.getElementById("webmail-message-body-iframe");
        const plainReader = document.querySelector?.(".webmail-plain-text-reader") || null;
        const dirBadge = document.getElementById("webmail-reader-dir-badge");
        const hostTheme = document.documentElement?.getAttribute?.("data-theme") || "";
        let savedTheme = readStorageSafe("ammonly_webmail_reader_theme") === "dark" ? "dark" : "light";
        if (hostTheme === "wcag") savedTheme = "wcag";
        const collapseQuotes = readStorageSafe("ammonly_webmail_collapse_quotes") === "1";

        if (iframe) {
            applyReaderIframeAttr(iframe, "data-theme", savedTheme);
            if (collapseQuotes) applyReaderIframeAttr(iframe, "data-collapse-quotes", "1");
        }
        applyPlainTextThemeState(savedTheme);
        setToggleButtonActiveState("[data-action='toggle-reader-theme']", savedTheme === "dark");
        if (collapseQuotes) applyPlainTextQuotesState(plainReader, true);
        setToggleButtonActiveState("[data-action='toggle-reader-quotes']", collapseQuotes);

        const savedDir = readStorageSafe("ammonly_webmail_reader_dir");
        if (savedDir && DIR_ORDER.includes(savedDir)) {
            if (iframe) applyReaderIframeAttr(iframe, "dir", savedDir);
            plainReader?.setAttribute?.("dir", savedDir);
            syncDirectionBadgeAndButton(dirBadge, savedDir);
        }
    }

    if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
        document.addEventListener("htmx:afterSwap", function (evt) {
            if ((evt.detail?.target?.id || "") === "webmail-preview-container") syncSavedReaderPreferences();
        });
        document.addEventListener("click", function (evt) {
            const id = evt.target instanceof Element ? evt.target.id : "";
            if (
                id === "webmail-attachment-backdrop" || id === "webmail-source-backdrop"
                || id === "webmail-attachment-preview-modal" || id === "webmail-message-source-modal"
            ) {
                root.webmailCloseSourceModal?.();
            }
        });
    }

    root.webmailOpenStandalone = function () {
        const currentUrl = new URL(root.location.href);
        currentUrl.pathname = globalThis.AmmonlyUtils?.prefixPath?.("/mail") || "/mail";
        currentUrl.searchParams.set("mode", "standalone");
        const activeLink = document.querySelector(".webmail-folder-link.active");
        const mboxId = activeLink?.getAttribute("data-mailbox-id");
        const folderPath = activeLink?.getAttribute("data-folder-path");
        if (mboxId) currentUrl.searchParams.set("mailbox_id", mboxId);
        if (folderPath) currentUrl.searchParams.set("folder", folderPath);
        const availW = root.screen?.availWidth || 1280;
        const availH = root.screen?.availHeight || 800;
        const w = Math.min(1400, availW);
        const h = Math.min(900, availH);
        const feat = `width=${w},height=${h},left=${Math.max(0, Math.round((availW - w) / 2))},`
            + `top=${Math.max(0, Math.round((availH - h) / 2))},resizable=yes,scrollbars=yes,status=no,toolbar=no`;
        root.open(currentUrl.toString(), "ammonly_webmail_standalone", feat)?.focus?.();
    };

    const prevFetch = typeof root.webmailFetchNewMail === "function" ? root.webmailFetchNewMail : null;
    root.webmailRefreshActiveWorkspace = function () {
        const icon = document.getElementById("btn-webmail-fetch-mail")?.querySelector("i") || null;
        icon?.classList.add("spin-animation");
        if (prevFetch && prevFetch !== root.webmailFetchNewMail) {
            try { prevFetch(); } catch (err) { root.AmmonlyDebug?.(err); }
        }
        const btn = document.getElementById("btn-webmail-refresh-messages")
            || document.querySelector('.webmail-list-pane [hx-get*="refresh=1"]');
        if (btn && root.htmx) root.htmx.trigger(btn, "click");
        root.webmailRefreshFolderTree?.();
        setTimeout(() => icon?.classList.remove("spin-animation"), 1500);
    };

    root.webmailFetchNewMail = root.webmailRefreshActiveWorkspace;
    root.AmmonlyWebmailModals = { escapeHtml, sanitizePrintHtml };
})(globalThis);
