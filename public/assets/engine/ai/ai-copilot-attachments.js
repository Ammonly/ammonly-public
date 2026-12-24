/** @license For full copyright and license information, please see the LICENSE.md file. */
"use strict";

/**
 * @file ai-copilot-attachments.js
 * @description File upload, Drag-and-Drop, and Windows Screenshot (PrintScreen / Win+Shift+S / Ctrl+V / Clipboard)
 *              controller and XSS-safe user-bubble attachment renderer for the unified AI Copilot chat composer.
 */
(function (root) {
    const MAX_ATTACHMENTS = 4;
    const MAX_BINARY_BYTES = 524288;
    const MAX_TOTAL_BINARY_BYTES = 1258291;
    const MAX_TEXT_BYTES = 65536;
    const MAX_TEXT_CHARS = 16000;
    const MAX_IMAGE_DIM = 1600;
    const RESIZE_THRESHOLD_BYTES = 380000;
    const IMAGE_MIMES = new Set(["image/png", "image/jpeg", "image/webp", "image/gif"]);
    const MIME_EXT_MAP = { "image/jpeg": "jpg", "image/webp": "webp", "image/gif": "gif", "image/png": "png" };
    const EXT_IMAGE_MIMES = {
        png: "image/png", jpg: "image/jpeg", jpeg: "image/jpeg", webp: "image/webp", gif: "image/gif",
    };
    const TEXT_EXT_MIMES = {
        txt: "text/plain", log: "text/plain", md: "text/markdown", csv: "text/csv",
        tsv: "text/tab-separated-values", json: "application/json", xml: "application/xml",
        yaml: "application/yaml", yml: "application/yaml", sql: "application/sql",
    };
    const SAFE_IMAGE_DATA_URL_RE = /^data:image\/(?:png|jpeg|webp|gif);base64,[A-Za-z0-9+/=\s]+$/;

    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    };
    const formatFileSize = (bytes) => {
        const n = Math.max(1, Number(bytes) || 0);
        if (n < 1024) return `${n} B`;
        if (n < 1048576) return `${(n / 1024).toFixed(n < 10240 ? 1 : 0)} KB`;
        return `${(n / 1048576).toFixed(1)} MB`;
    };
    const extractExt = (name) => {
        const idx = String(name || "").lastIndexOf(".");
        return idx >= 0 ? String(name).slice(idx + 1).toLowerCase().trim() : "";
    };
    const buildScreenshotName = (prefix, mime) => {
        const ext = MIME_EXT_MAP[mime] || "png";
        const now = new Date();
        const pad = (v) => String(v).padStart(2, "0");
        const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-`
            + `${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;
        const safePrefix = String(prefix || "Screenshot").replace(/[^\p{L}\p{N}_\- ]/gu, "").trim() || "Screenshot";
        return `${safePrefix}-${stamp}.${ext}`;
    };
    const isGenericClipboardName = (name) => {
        const lower = String(name || "").trim().toLowerCase();
        return !lower || ["image.png", "image.jpg", "image.jpeg", "blob"].includes(lower);
    };
    const readBlobAsDataUrl = (blob) => new Promise((resolve, reject) => {
        if (typeof blob?.dataUrl === "string") return resolve(blob.dataUrl);
        if (typeof root.FileReader !== "function") return reject(new Error("FileReader unavailable"));
        const reader = new root.FileReader();
        reader.onload = () => resolve(String(reader.result || ""));
        reader.onerror = () => reject(new Error("Failed to read binary file"));
        reader.readAsDataURL(blob);
    });
    const readBlobAsText = (blob) => new Promise((resolve, reject) => {
        if (typeof blob?.text === "function") {
            blob.text().then((v) => resolve(String(v ?? ""))).catch(reject);
            return;
        }
        if (typeof root.FileReader !== "function") return reject(new Error("FileReader unavailable"));
        const reader = new root.FileReader();
        reader.onload = () => resolve(String(reader.result || ""));
        reader.onerror = () => reject(new Error("Failed to read text file"));
        reader.readAsText(blob, "UTF-8");
    });
    const estimateBase64Bytes = (dataUrl) => {
        const comma = String(dataUrl || "").indexOf(",");
        const raw = comma >= 0 ? dataUrl.slice(comma + 1) : String(dataUrl || "");
        return Math.floor((raw.replace(/\s+/g, "").length * 3) / 4);
    };
    const downscaleImageDataUrl = (dataUrl, origMime) => new Promise((resolve) => {
        if (typeof root.Image !== "function" || typeof document?.createElement !== "function") {
            return resolve({ dataUrl, mime: origMime });
        }
        const img = new root.Image();
        img.onload = () => {
            const w = Number(img.naturalWidth || img.width || 0);
            const h = Number(img.naturalHeight || img.height || 0);
            const rawBytes = estimateBase64Bytes(dataUrl);
            if (w <= 0 || h <= 0 || (w <= MAX_IMAGE_DIM && h <= MAX_IMAGE_DIM && rawBytes <= RESIZE_THRESHOLD_BYTES)) {
                return resolve({ dataUrl, mime: origMime });
            }
            const ratio = Math.min(1, MAX_IMAGE_DIM / Math.max(w, h));
            const canvas = document.createElement("canvas");
            canvas.width = Math.max(1, Math.round(w * ratio));
            canvas.height = Math.max(1, Math.round(h * ratio));
            const ctx2d = typeof canvas.getContext === "function" ? canvas.getContext("2d") : null;
            if (!ctx2d || typeof canvas.toDataURL !== "function") return resolve({ dataUrl, mime: origMime });
            ctx2d.drawImage(img, 0, 0, canvas.width, canvas.height);
            const compressed = canvas.toDataURL("image/jpeg", 0.85);
            if (typeof compressed === "string" && compressed.startsWith("data:image/")) {
                return resolve({ dataUrl: compressed, mime: "image/jpeg" });
            }
            resolve({ dataUrl, mime: origMime });
        };
        img.onerror = () => resolve({ dataUrl, mime: origMime });
        img.src = dataUrl;
    });
    const classifyFileKind = (file) => {
        const mime = String(file?.type || "").toLowerCase().split(";")[0].trim();
        const ext = extractExt(file?.name || "");
        if (IMAGE_MIMES.has(mime)) return { kind: "image", mime };
        if (EXT_IMAGE_MIMES[ext]) return { kind: "image", mime: EXT_IMAGE_MIMES[ext] };
        if (mime === "application/pdf" || ext === "pdf") return { kind: "pdf", mime: "application/pdf" };
        if (TEXT_EXT_MIMES[ext] || (mime.startsWith("text/") && mime !== "text/html")) {
            return { kind: "text", mime: TEXT_EXT_MIMES[ext] || mime || "text/plain" };
        }
        return null;
    };
    const pickFileIconClass = (att) => {
        if (att.kind === "image") return "bi bi-image";
        if (att.kind === "pdf") return "bi bi-file-earmark-pdf";
        const m = String(att.mime_type || "");
        if (m === "text/csv" || m === "text/tab-separated-values") return "bi bi-file-earmark-spreadsheet";
        if (m.includes("json") || m.includes("xml") || m.includes("sql")) return "bi bi-file-earmark-code";
        return "bi bi-file-earmark-text";
    };
    const createBubbleAttachmentNode = (att) => {
        const preview = String(att?.previewUrl || "");
        if (preview && SAFE_IMAGE_DATA_URL_RE.test(preview)) {
            return Object.assign(el("img", "ai-copilot-att-msg-thumb"), {
                src: preview, alt: String(att.name || "Screenshot"),
            });
        }
        const pill = el("span", "ai-copilot-att-msg-pill");
        pill.append(el("i", pickFileIconClass(att)), el("span", "text-truncate", String(att.name || "file")));
        return pill;
    };
    const appendUserBubble = (messagesBox, text, attachments = []) => {
        const emptyState = messagesBox.querySelector("#ai-copilot-empty-state");
        if (emptyState) emptyState.hidden = true;
        const bubble = el("div", "ai-copilot-bubble ai-copilot-bubble--user");
        const validAtts = Array.isArray(attachments) ? attachments.filter((a) => a && typeof a === "object") : [];
        if (validAtts.length > 0) {
            const strip = el("div", "ai-copilot-user-attachments");
            validAtts.forEach((att) => strip.appendChild(createBubbleAttachmentNode(att)));
            bubble.appendChild(strip);
        }
        const msg = String(text ?? "");
        if (msg !== "" || validAtts.length === 0) bubble.appendChild(el("div", "", msg));
        messagesBox.appendChild(bubble);
        messagesBox.scrollTop = messagesBox.scrollHeight;
        return bubble;
    };
    const extractImageBlobsFromClipboard = async (clipItems) => {
        const blobs = [];
        for (const ci of clipItems || []) {
            const imgType = (ci.types || []).find((t) => IMAGE_MIMES.has(String(t).toLowerCase()));
            if (imgType && typeof ci.getType === "function") {
                const blob = await ci.getType(imgType);
                if (blob) blobs.push(blob);
            }
        }
        return blobs;
    };

    function createAttachmentController(cfg) {
        const tr = cfg.tr || ((_, fb) => fb);
        const items = [];
        let seq = 0;
        let dragDepth = 0;
        const notifyStatus = (msg) => cfg.onStatus?.(msg);
        const computeTotalBinary = () => items
            .filter((it) => it.kind === "image" || it.kind === "pdf")
            .reduce((acc, it) => acc + (it.size_bytes || 0), 0);

        const renderList = () => {
            if (!cfg.listEl) return;
            cfg.listEl.replaceChildren();
            cfg.listEl.hidden = items.length === 0;
            const rmLbl = tr("remove_attachment", "Remove attachment");
            items.forEach((att) => {
                const card = el("div", "ai-copilot-att-card");
                card.setAttribute("role", "listitem");
                if (att.kind === "image" && SAFE_IMAGE_DATA_URL_RE.test(att.previewUrl || "")) {
                    card.appendChild(Object.assign(el("img", "ai-copilot-att-thumb"), {
                        src: att.previewUrl, alt: att.name,
                    }));
                } else {
                    const iconWrap = el("span", "ai-copilot-att-icon");
                    iconWrap.setAttribute("aria-hidden", "true");
                    iconWrap.appendChild(el("i", pickFileIconClass(att)));
                    card.appendChild(iconWrap);
                }
                const meta = el("div", "ai-copilot-att-meta");
                const nameEl = el("span", "ai-copilot-att-name", att.name);
                nameEl.setAttribute("title", att.name);
                meta.append(nameEl, el("span", "ai-copilot-att-size tabular-nums", formatFileSize(att.size_bytes)));
                const rmBtn = Object.assign(el("button", "ai-copilot-att-remove"), {
                    type: "button", title: `${rmLbl}: ${att.name}`,
                });
                rmBtn.setAttribute("aria-label", `${rmLbl}: ${att.name}`);
                const xIcon = el("i", "bi bi-x-lg");
                xIcon.setAttribute("aria-hidden", "true");
                rmBtn.appendChild(xIcon);
                rmBtn.addEventListener("click", () => {
                    const idx = items.findIndex((it) => it.id === att.id);
                    if (idx >= 0) { items.splice(idx, 1); renderList(); }
                });
                card.append(meta, rmBtn);
                cfg.listEl.appendChild(card);
            });
            cfg.onChange?.(items.slice());
        };

        const ingestTextFile = async (file, displayName, mime) => {
            if (Number(file?.size || 0) > MAX_TEXT_BYTES) {
                notifyStatus(tr("attachment_too_large", "File exceeds size limit."));
                return false;
            }
            const trimmed = String(await readBlobAsText(file) || "").replaceAll("\0", "").trim();
            if (!trimmed || /^\s*<(?:svg|!doctype\s+html|html|script)\b/i.test(trimmed)) {
                notifyStatus(tr("attachment_unsupported", "Unsupported file format."));
                return false;
            }
            seq += 1;
            items.push({
                id: `att-${seq}`, name: displayName, mime_type: mime, kind: "text",
                size_bytes: Math.max(1, Number(file.size) || trimmed.length),
                text_content: trimmed.slice(0, MAX_TEXT_CHARS), data_base64: "", previewUrl: "",
            });
            return true;
        };

        const ingestBinaryFile = async (file, displayName, spec) => {
            let dataUrl = await readBlobAsDataUrl(file);
            let finalMime = spec.mime;
            if (spec.kind === "image") {
                const scaled = await downscaleImageDataUrl(dataUrl, spec.mime);
                dataUrl = scaled.dataUrl;
                finalMime = scaled.mime;
            }
            const bytes = estimateBase64Bytes(dataUrl) || Number(file?.size || 0);
            if (bytes > MAX_BINARY_BYTES || computeTotalBinary() + bytes > MAX_TOTAL_BINARY_BYTES) {
                notifyStatus(tr("attachment_too_large", "File exceeds size limit."));
                return false;
            }
            const sig = `${bytes}:${dataUrl.slice(-48)}`;
            if (items.some((it) => it._sig === sig)) return false;
            seq += 1;
            items.push({
                id: `att-${seq}`, name: displayName, mime_type: finalMime, kind: spec.kind,
                size_bytes: Math.max(24, bytes), data_base64: dataUrl, text_content: "",
                previewUrl: spec.kind === "image" && SAFE_IMAGE_DATA_URL_RE.test(dataUrl) ? dataUrl : "", _sig: sig,
            });
            return true;
        };

        const ingestSingleFile = async (file, fromClipboard = false) => {
            if (items.length >= MAX_ATTACHMENTS) {
                notifyStatus(tr("attachment_limit_reached", "Maximum 4 files can be attached to a single message."));
                return false;
            }
            const spec = classifyFileKind(file);
            if (!spec) {
                notifyStatus(tr("attachment_unsupported", "Unsupported file format."));
                return false;
            }
            const rawName = String(file?.name || "").trim();
            const isClipShot = fromClipboard && spec.kind === "image" && isGenericClipboardName(rawName);
            const displayName = isClipShot
                ? buildScreenshotName(tr("screenshot_name_prefix", "Screenshot"), spec.mime)
                : (rawName || `attachment-${seq + 1}`).slice(0, 120);
            return spec.kind === "text"
                ? ingestTextFile(file, displayName, spec.mime)
                : ingestBinaryFile(file, displayName, spec);
        };

        const addFiles = async (fileList, fromClipboard = false) => {
            const arr = Array.from(fileList || []).filter(Boolean);
            let added = 0;
            for (const f of arr) {
                try {
                    if (await ingestSingleFile(f, fromClipboard)) added += 1;
                } catch { notifyStatus(tr("attachment_unsupported", "Unsupported file format.")); }
            }
            if (added > 0) {
                renderList();
                if (fromClipboard) notifyStatus(tr("screenshot_attached", "Screenshot attached."));
                cfg.promptInput?.focus?.();
            }
            return added;
        };

        const readClipboardImages = async (explicitClick = false) => {
            const clip = root.navigator?.clipboard;
            if (typeof clip?.read !== "function") {
                if (explicitClick) {
                    cfg.promptInput?.focus?.();
                    notifyStatus(tr("clipboard_permission_hint", "Press Ctrl+V to paste screenshot from clipboard."));
                }
                return 0;
            }
            try {
                const blobs = await extractImageBlobsFromClipboard(await clip.read());
                if (blobs.length === 0) {
                    if (explicitClick) notifyStatus(tr("clipboard_no_image", "No screenshot in clipboard."));
                    return 0;
                }
                return await addFiles(blobs, true);
            } catch {
                cfg.promptInput?.focus?.();
                const key = explicitClick ? "clipboard_permission_hint" : "printscreen_paste_hint";
                notifyStatus(tr(key, "Press Ctrl+V to paste the screenshot from clipboard."));
                return 0;
            }
        };

        const extractPasteFiles = (cb) => {
            const fromItems = Array.from(cb?.items || [])
                .filter((it) => it?.kind === "file" && typeof it.getAsFile === "function")
                .map((it) => it.getAsFile())
                .filter(Boolean);
            return fromItems.length > 0 ? fromItems : Array.from(cb?.files || []);
        };

        const bindDomEvents = () => {
            const { drawer, composerBox, dropOverlay, fileInput, btnAttach, btnPasteClip } = cfg;
            btnAttach?.addEventListener("click", () => fileInput?.click?.());
            fileInput?.addEventListener("change", async () => {
                await addFiles(fileInput.files, false);
                fileInput.value = "";
            });
            btnPasteClip?.addEventListener("click", () => readClipboardImages(true));
            drawer?.addEventListener("paste", async (ev) => {
                const pasted = extractPasteFiles(ev.clipboardData);
                if (pasted.length === 0) return;
                ev.preventDefault();
                await addFiles(pasted, true);
            });
            const setDragActive = (on) => {
                composerBox?.classList?.toggle("is-dragover", on);
                if (dropOverlay) dropOverlay.hidden = !on;
            };
            const hasFiles = (ev) => Array.from(ev?.dataTransfer?.types || []).includes("Files");
            composerBox?.addEventListener("dragenter", (ev) => {
                if (hasFiles(ev)) { ev.preventDefault(); dragDepth += 1; setDragActive(true); }
            });
            composerBox?.addEventListener("dragover", (ev) => {
                if (hasFiles(ev)) { ev.preventDefault(); setDragActive(true); }
            });
            composerBox?.addEventListener("dragleave", () => {
                dragDepth = Math.max(0, dragDepth - 1);
                if (dragDepth === 0) setDragActive(false);
            });
            composerBox?.addEventListener("drop", async (ev) => {
                dragDepth = 0;
                setDragActive(false);
                if (ev?.dataTransfer?.files?.length) { ev.preventDefault(); await addFiles(ev.dataTransfer.files); }
            });
            document?.addEventListener?.("keyup", (ev) => {
                const open = drawer?.classList?.contains?.("show") || drawer?.attributes?.class?.includes?.("show");
                if (!open || (ev?.key !== "PrintScreen" && ev?.code !== "PrintScreen")) return;
                (root.setTimeout || ((fn) => fn()))(() => readClipboardImages(false), 120);
            });
        };
        bindDomEvents();

        return {
            addFiles, readClipboardImages,
            hasAttachments: () => items.length > 0,
            getAttachments: () => items.map((it) => ({ ...it })),
            buildApiAttachments: () => items.map((it) => ({
                name: it.name, mime_type: it.mime_type, kind: it.kind, size_bytes: it.size_bytes,
                ...(it.data_base64 ? { data_base64: it.data_base64 } : {}),
                ...(it.text_content ? { text_content: it.text_content } : {}),
            })),
            clear: () => { items.length = 0; renderList(); },
        };
    }

    root.AmmonlyAiAttachments = Object.freeze({
        createAttachmentController, appendUserBubble, formatFileSize, SAFE_IMAGE_DATA_URL_RE,
    });
})(globalThis);
