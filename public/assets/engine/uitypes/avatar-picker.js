/**
 * Ammonly Avatar & Photo Picker Interactive Controller.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? "")
        .replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;").replaceAll("'", "&#39;");

    const SQL_PREFIX_RE = /^[a-z]+_$/i;
    const boundStackedModals = new WeakSet();
    const state = {
        bound: false, fieldKey: null, moduleId: null, module: null,
        recordId: null, scope: null, selectedUrl: null, cache: null, cacheKey: "",
    };

    function resolveTierApiPrefix() {
        const raw = typeof globalThis.AmmonlyUtils?.resolveBasePath === "function"
            ? globalThis.AmmonlyUtils.resolveBasePath()
            : (document.body?.dataset?.basePath ?? "");
        const trimmed = String(raw ?? "").trim();
        const slug = (SQL_PREFIX_RE.test(trimmed) ? "" : trimmed).split("/").filter(Boolean).join("/");
        return slug ? `/api/v1/${slug}` : "/api/v1";
    }

    function parsePositiveInt(raw) {
        const num = Number.parseInt(String(raw ?? "").trim(), 10);
        return Number.isInteger(num) && num > 0 ? num : null;
    }
    const getActiveContext = () => ({
        fieldKey: state.fieldKey, moduleId: state.moduleId, module: state.module, recordId: state.recordId,
    });
    function findScopedElement(id, scope = state.scope) {
        if (scope?.isConnected && typeof scope.querySelector === "function") {
            const hit = scope.querySelector(`#${globalThis.CSS?.escape ? globalThis.CSS.escape(id) : id}`);
            if (hit) return hit;
        }
        return document.getElementById(id);
    }

    function activateStackedModalState(modalEl) {
        const openParents = Array.from(document.querySelectorAll?.(".modal.show") || [])
            .filter((el) => el !== modalEl);
        if (openParents.length === 0) {
            modalEl.classList?.remove("ammonly-modal-stacked");
            return;
        }
        modalEl.classList?.add("ammonly-modal-stacked");
        if (document.body && modalEl.parentElement !== document.body) document.body.appendChild(modalEl);
        openParents.forEach((p) => root.bootstrap?.Modal?.getInstance?.(p)?._focustrap?.deactivate?.());
        modalEl.addEventListener?.("shown.bs.modal", () => {
            const backdrops = Array.from(document.querySelectorAll?.(".modal-backdrop") || []);
            if (backdrops.length > 1) backdrops.at(-1)?.classList?.add("ammonly-backdrop-stacked");
        }, { once: true });
        modalEl.addEventListener?.("hidden.bs.modal", () => {
            modalEl.classList?.remove("ammonly-modal-stacked");
            const topParent = openParents.at(-1);
            if (topParent?.classList?.contains("show")) {
                document.body?.classList?.add("modal-open");
                root.bootstrap?.Modal?.getInstance?.(topParent)?._focustrap?.activate?.();
            }
        }, { once: true });
    }

    function portalAndBindModal(modalEl) {
        if (!modalEl) return null;
        if (document.body && modalEl.parentElement !== document.body && modalEl.closest?.("form, .modal")) {
            Array.from(document.querySelectorAll?.("#modal-avatar-photo-picker") || []).forEach((dup) => {
                if (dup !== modalEl && dup.parentElement === document.body) dup.remove?.();
            });
            document.body.appendChild(modalEl);
        }
        if (!boundStackedModals.has(modalEl)) {
            boundStackedModals.add(modalEl);
            modalEl.addEventListener?.("show.bs.modal", () => activateStackedModalState(modalEl));
            modalEl.querySelector?.("#avatar-search-filter")?.addEventListener?.("keydown", (e) => {
                if (e.key === "Enter") e.preventDefault();
            });
        }
        root.AmmonlyAvatarPhotoUpload?.init?.((uploadedUrl) => {
            state.selectedUrl = uploadedUrl;
            updateModalSelectionUI(state.selectedUrl);
            applySelectionToField(state.selectedUrl);
            hideModal(document.getElementById("modal-avatar-photo-picker") || modalEl);
        }, getActiveContext);
        return modalEl;
    }

    function initAvatarPicker(scope = document) {
        if (!state.bound) {
            state.bound = true;
            setupModalTriggers();
            setupDelegatedModalControls();
            setupClearButtons();
        }
        const modalEl = scope?.querySelector?.("#modal-avatar-photo-picker")
            || document.getElementById("modal-avatar-photo-picker");
        if (modalEl) portalAndBindModal(modalEl);
    }

    function setupModalTriggers() {
        document.addEventListener("click", (e) => {
            if (e.target.closest?.(".btn-clear-avatar-picker, .btn-zoom-avatar")) return;
            const btn = e.target.closest?.(".btn-open-avatar-picker-modal, .engine-avatar-picker-control");
            if (!btn?.dataset?.fieldKey) return;

            state.fieldKey = btn.dataset.fieldKey;
            state.moduleId = parsePositiveInt(btn.dataset.moduleId);
            const modHost = btn.closest?.("form[data-module], [data-module-name], [data-module]");
            state.module = String(
                btn.dataset.module || modHost?.dataset?.module || modHost?.dataset?.moduleName || ""
            ).trim() || null;
            const recHost = btn.closest?.("form[data-record-id], [data-record-id]");
            state.recordId = parsePositiveInt(btn.dataset.recordId || recHost?.dataset?.recordId);
            state.scope = btn.closest?.(".js-engine-field-row") || btn.closest?.("form") || btn.parentElement || null;

            const modalEl = portalAndBindModal(document.getElementById("modal-avatar-photo-picker"));
            const currentVal = findScopedElement("field-" + state.fieldKey)?.value || "";
            state.selectedUrl = currentVal;
            updateModalSelectionUI(state.selectedUrl);

            const isPhoto = currentVal !== "" && !currentVal.includes("/assets/images/avatars/");
            const tabEl = document.getElementById(isPhoto ? "tab-photo-upload-btn" : "tab-avatar-library-btn");
            if (tabEl && root.bootstrap?.Tab) root.bootstrap.Tab.getOrCreateInstance(tabEl).show();
            if (modalEl) activateStackedModalState(modalEl);
            ensureCatalogLoaded(true);
        });
    }

    function renderCatalogStatus(grid, colorClass, message) {
        clearDomNode(grid);
        grid.appendChild(Object.assign(document.createElement("div"), {
            className: `avatar-catalog-status p-3 ${colorClass} text-center`, textContent: message,
        }));
    }
    function ensureCatalogLoaded(forceReload = false) {
        const grid = document.getElementById("avatar-catalog-grid");
        if (!grid) return;
        const params = new URLSearchParams();
        if (state.moduleId) params.set("module_id", String(state.moduleId));
        if (state.module) params.set("module", state.module);
        if (state.recordId) params.set("record_id", String(state.recordId));
        const nextKey = params.toString();
        if (state.cache !== null && !forceReload && state.cacheKey === nextKey) {
            renderCatalog(state.cache.catalog, state.cache.taken_avatars);
            return;
        }
        const url = `${resolveTierApiPrefix()}/engine/avatar/catalog${nextKey ? "?" + nextKey : ""}`;
        globalThis.AmmonlyApiClient.raw(url, { credentials: "same-origin" })
            .then((res) => res.json())
            .then((data) => {
                const payload = data?.data || data;
                const catalog = payload?.catalog;
                const taken = Array.isArray(payload?.taken_avatars) ? payload.taken_avatars : [];
                if (catalog && typeof catalog === "object") {
                    state.cache = { catalog, taken_avatars: taken };
                    state.cacheKey = nextKey;
                    renderCatalog(catalog, taken);
                } else renderCatalogStatus(grid, "text-warning", __t("No avatars in the library."));
            })
            .catch(() => renderCatalogStatus(grid, "text-danger", __t("Error loading avatar library.")));
    }

    function renderCatalog(catalog, takenAvatars = []) {
        const grid = document.getElementById("avatar-catalog-grid");
        if (!grid) return;
        const currentVal = (state.fieldKey ? findScopedElement("field-" + state.fieldKey)?.value : "") || "";
        const fragment = document.createDocumentFragment();
        Object.keys(catalog).forEach((catKey) => {
            (catalog[catKey]?.avatars || []).forEach((url) => {
                fragment.appendChild(createAvatarCard(url, catKey, takenAvatars, currentVal));
            });
        });
        clearDomNode(grid);
        grid.appendChild(fragment);
        applyGridFilter();
    }

    function sanitizeAvatarUrl(rawUrl) {
        const str = String(rawUrl || "").trim();
        if (!str || /[\u0000-\u001F\u007F"'<>\\]/.test(str)) return "";
        return (str.startsWith("/") && !str.startsWith("//")) || /^https?:\/\/[^\s]+$/i.test(str) ? str : "";
    }
    function createAvatarCard(url, catKey, takenAvatars, currentVal) {
        const safeUrl = sanitizeAvatarUrl(url);
        const item = Object.assign(document.createElement("div"), { className: "avatar-card-item" });
        item.dataset.avatarUrl = safeUrl;
        item.dataset.category = catKey;
        if (Array.isArray(takenAvatars) && takenAvatars.includes(url) && url !== currentVal) {
            item.classList.add("is-taken");
            item.title = __t("Avatar already used by another user");
            const badge = Object.assign(document.createElement("span"), { className: "avatar-taken-badge" });
            badge.innerHTML = `<i class="bi bi-lock-fill" aria-hidden="true"></i> ${escapeHtml(__t("In use"))}`;
            item.appendChild(badge);
        } else {
            item.setAttribute("role", "button");
            item.tabIndex = 0;
            item.setAttribute("aria-label", __t("Select avatar"));
            if (state.selectedUrl === url) item.classList.add("is-selected");
            item.addEventListener("click", () => handleAvatarSelect(safeUrl, item));
            item.addEventListener("keydown", (e) => {
                if (e.key === "Enter" || e.key === " ") { e.preventDefault(); handleAvatarSelect(safeUrl, item); }
            });
        }
        item.appendChild(Object.assign(document.createElement("img"), {
            src: safeUrl, alt: "Avatar", loading: "lazy",
        }));
        return item;
    }
    function handleAvatarSelect(url, itemEl) {
        if (itemEl?.classList?.contains("is-taken")) return;
        state.selectedUrl = url;
        document.querySelectorAll(".avatar-card-item").forEach((el) => el.classList.remove("is-selected"));
        if (itemEl) itemEl.classList.add("is-selected");
        updateModalSelectionUI(url);
    }

    function updateModalSelectionUI(url) {
        const safeUrl = sanitizeAvatarUrl(url);
        const thumb = document.getElementById("modal-active-selection-thumb");
        const label = document.getElementById("modal-active-selection-label");
        const applyBtn = document.getElementById("btn-apply-avatar-selection");
        if (thumb) {
            thumb.innerHTML = safeUrl
                ? `<img src="${escapeHtml(safeUrl)}" class="rounded-circle w-100 h-100 object-fit-cover" alt="">`
                : '<i class="bi bi-person text-secondary"></i>';
        }
        if (label) {
            const fileName = safeUrl ? (safeUrl.split("/").pop() || __t("Selected avatar")) : "";
            label.textContent = safeUrl ? fileName : __t("No avatar selected");
        }
        if (applyBtn) applyBtn.disabled = !safeUrl;
    }

    function pickRandomStyle(styles) {
        if (globalThis.crypto?.getRandomValues) {
            const arr = new Uint32Array(1);
            globalThis.crypto.getRandomValues(arr);
            return styles[arr[0] % styles.length];
        }
        return styles[(Date.now() & 0x7fffffff) % styles.length];
    }

    function triggerGenerateAvatar(genBtn) {
        const cat = document.querySelector(".avatar-cat-btn.active")?.dataset?.category || "all";
        const styles = ["animals", "wildlife", "mascots", "bottts", "logos"];
        const targetStyle = cat !== "all" && styles.includes(cat) ? cat : pickRandomStyle(styles);
        const origHtml = genBtn.innerHTML;
        genBtn.disabled = true;
        const labelHtml = escapeHtml(__t("Generating..."));
        genBtn.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span>${labelHtml}`;
        const csrfToken = globalThis.AmmonlyApiClient?.getCsrfToken?.()
            || document.querySelector('meta[name="csrf-token"]')?.content
            || document.querySelector('input[name="_csrf"]')?.value || "";

        const body = { style: targetStyle };
        if (state.moduleId) body.module_id = state.moduleId;
        if (state.module) body.module = state.module;
        if (state.recordId) body.record_id = state.recordId;

        globalThis.AmmonlyApiClient.raw(`${resolveTierApiPrefix()}/engine/avatar/generate`, {
            method: "POST",
            headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken },
            credentials: "same-origin",
            body: JSON.stringify(body),
        })
            .then((res) => res.json())
            .then((data) => {
                genBtn.disabled = false;
                genBtn.innerHTML = origHtml;
                const newUrl = sanitizeAvatarUrl(data?.data?.avatar_url || data?.avatar_url);
                const grid = newUrl ? document.getElementById("avatar-catalog-grid") : null;
                if (grid) {
                    const newCard = createAvatarCard(newUrl, targetStyle, [], "");
                    grid.prepend(newCard);
                    handleAvatarSelect(newUrl, newCard);
                    grid.scrollTop = 0;
                    applyGridFilter();
                }
            })
            .catch(() => { genBtn.disabled = false; genBtn.innerHTML = origHtml; });
    }

    function setupDelegatedModalControls() {
        document.addEventListener("click", (e) => {
            const catBtn = e.target.closest?.(".avatar-cat-btn");
            if (catBtn) {
                document.querySelectorAll(".avatar-cat-btn").forEach((b) => b.classList.remove("active"));
                catBtn.classList.add("active");
                applyGridFilter();
                return;
            }
            const genBtn = e.target.closest?.("#btn-generate-avatar");
            if (genBtn && !genBtn.disabled) { triggerGenerateAvatar(genBtn); return; }
            const applyBtn = e.target.closest?.("#btn-apply-avatar-selection");
            if (applyBtn && !applyBtn.disabled && state.fieldKey && state.selectedUrl) {
                applySelectionToField(state.selectedUrl);
                hideModal(document.getElementById("modal-avatar-photo-picker"));
            }
        });
        document.addEventListener("input", (e) => { if (e.target?.id === "avatar-search-filter") applyGridFilter(); });
    }

    function applyGridFilter() {
        const cat = document.querySelector(".avatar-cat-btn.active")?.dataset?.category || "all";
        const search = (document.getElementById("avatar-search-filter")?.value || "").toLowerCase().trim();
        let visibleCount = 0;
        document.querySelectorAll(".avatar-card-item").forEach((it) => {
            const itCat = it.dataset.category || "";
            const itUrl = (it.dataset.avatarUrl || "").toLowerCase();
            const isVisible = (cat === "all" || itCat === cat)
                && (search === "" || itUrl.includes(search) || itCat.includes(search));
            it.style.display = isVisible ? "flex" : "none";
            if (isVisible) visibleCount++;
        });
        const badge = document.getElementById("avatar-catalog-count-badge");
        if (badge) badge.textContent = `${visibleCount} ${__t("avatars")}`;
    }

    function hideModal(modalEl) {
        if (modalEl && root.bootstrap?.Modal) root.bootstrap.Modal.getInstance(modalEl)?.hide();
    }
    function applySelectionToField(url) {
        const safeUrl = sanitizeAvatarUrl(url);
        if (!state.fieldKey || !safeUrl) return;
        const hiddenInput = findScopedElement("field-" + state.fieldKey);
        const displayInput = findScopedElement("display-" + state.fieldKey);
        const thumbWrapper = findScopedElement("avatar-thumb-wrapper-" + state.fieldKey);
        const clearBtn = findScopedElement("btn-clear-" + state.fieldKey);
        if (hiddenInput) {
            hiddenInput.value = safeUrl;
            hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
        }
        if (displayInput) {
            const fileName = safeUrl.split("/").pop() || safeUrl;
            if ("value" in displayInput) displayInput.value = fileName;
            else displayInput.textContent = fileName;
        }
        if (thumbWrapper) {
            thumbWrapper.innerHTML = `<img src="${escapeHtml(safeUrl)}" `
                + `id="avatar-preview-img-${escapeHtml(state.fieldKey)}" `
                + 'class="rounded-circle w-100 h-100 object-fit-cover engine-avatar-input-img" alt="Avatar">';
            const zoomBtn = thumbWrapper.closest?.(".btn-zoom-avatar");
            if (zoomBtn) zoomBtn.dataset.avatarUrl = safeUrl;
        }
        if (clearBtn) clearBtn.classList.remove("d-none");
    }
    function setupClearButtons() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest?.(".btn-clear-avatar-picker");
            if (!btn?.dataset?.fieldKey) return;
            e.stopPropagation();
            const key = btn.dataset.fieldKey;
            const scope = btn.closest?.(".js-engine-field-row") || btn.closest?.("form") || btn.parentElement;
            const hiddenInput = findScopedElement("field-" + key, scope);
            const displayInput = findScopedElement("display-" + key, scope);
            const thumbWrapper = findScopedElement("avatar-thumb-wrapper-" + key, scope);
            if (hiddenInput) {
                hiddenInput.value = "";
                hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
            }
            if (displayInput) {
                const ph = escapeHtml(__t("Select avatar or upload photo..."));
                if ("value" in displayInput) displayInput.value = "";
                else displayInput.innerHTML = `<span class="text-secondary opacity-75">${ph}</span>`;
            }
            if (thumbWrapper) {
                thumbWrapper.innerHTML = `<span id="avatar-placeholder-${escapeHtml(key)}" `
                    + 'class="engine-avatar-input-placeholder rounded-circle d-inline-flex '
                    + 'align-items-center justify-content-center">'
                    + '<i class="bi bi-person text-secondary engine-avatar-placeholder-icon"></i></span>';
                const zoomBtn = thumbWrapper.closest?.(".btn-zoom-avatar");
                if (zoomBtn) zoomBtn.dataset.avatarUrl = "";
            }
            btn.classList.add("d-none");
        });
    }
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => initAvatarPicker(document));
    } else initAvatarPicker(document);
    root.AmmonlyAvatarPicker = { init: initAvatarPicker, resolveTierApiPrefix, sanitizeAvatarUrl, getActiveContext };
})(globalThis);
