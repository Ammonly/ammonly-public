/**
 * Ammonly Avatar & Photo Picker Interactive Controller.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function (root) {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const escapeHtml = (v) => String(v ?? "")
        .replaceAll("&", "&amp;")
        .replaceAll("<", "&lt;")
        .replaceAll(">", "&gt;")
        .replaceAll('"', "&quot;")
        .replaceAll("'", "&#39;");
    let activeFieldKey = null;
    let activeModuleId = null;
    let activeRecordId = null;
    let selectedAvatarUrl = null;
    let catalogCache = null;

    function resolveTierApiPrefix() {
        const base = globalThis.AmmonlyUtils?.resolveBasePath?.() || "";
        if (base.length > 1) return `/api/v1/${base.slice(1)}`;
        const m = /^\/(panel|crm|helpdesk|shop)(\/|$)/.exec(globalThis.location?.pathname || "");
        return m ? `/api/v1/${m[1]}` : "/api/v1";
    }

    function initAvatarPicker() {
        setupClearButtons();
        const modalEl = document.getElementById("modal-avatar-photo-picker");
        if (!modalEl) return;

        setupModalTriggers();
        setupCatalogFilters();
        setupGenerateButton();
        setupApplyButton(modalEl);

        if (root.AmmonlyAvatarPhotoUpload?.init) {
            root.AmmonlyAvatarPhotoUpload.init((uploadedUrl) => {
                selectedAvatarUrl = uploadedUrl;
                updateModalSelectionUI(selectedAvatarUrl);
                applySelectionToField(selectedAvatarUrl);
                hideModal(modalEl);
            });
        }
    }

    function setupModalTriggers() {
        document.addEventListener("click", (e) => {
            if (e.target.closest(".btn-clear-avatar-picker, .btn-zoom-avatar")) return;
            const btn = e.target.closest(".btn-open-avatar-picker-modal, .engine-avatar-picker-control");
            if (!btn) return;

            activeFieldKey = btn.dataset.fieldKey || null;
            activeModuleId = btn.dataset.moduleId || null;
            activeRecordId = btn.dataset.recordId || null;
            if (!activeFieldKey) return;

            const inputEl = document.getElementById("field-" + activeFieldKey);
            const currentVal = inputEl ? inputEl.value : "";
            selectedAvatarUrl = currentVal;
            updateModalSelectionUI(selectedAvatarUrl);

            const isPhoto = currentVal !== "" && !currentVal.includes("/assets/images/avatars/");
            const tabId = isPhoto ? "tab-photo-upload-btn" : "tab-avatar-library-btn";
            const tabEl = document.getElementById(tabId);
            if (tabEl && root.bootstrap) {
                root.bootstrap.Tab.getOrCreateInstance(tabEl).show();
            }

            ensureCatalogLoaded(true);
        });
    }

    function ensureCatalogLoaded(forceReload = false) {
        const grid = document.getElementById("avatar-catalog-grid");
        if (!grid) return;
        if (catalogCache !== null && !forceReload) {
            renderCatalog(catalogCache.catalog, catalogCache.taken_avatars);
            return;
        }

        const params = new URLSearchParams();
        if (activeModuleId) params.set("module_id", activeModuleId);
        if (activeRecordId) params.set("record_id", activeRecordId);
        const queryStr = params.toString() ? `?${params.toString()}` : "";

        fetch(`${resolveTierApiPrefix()}/engine/avatar/catalog${queryStr}`, { credentials: "same-origin" })
            .then((res) => res.json())
            .then((data) => {
                const payload = data?.data || data;
                const catalog = payload?.catalog;
                const taken = Array.isArray(payload?.taken_avatars) ? payload.taken_avatars : [];
                if (catalog && typeof catalog === "object") {
                    catalogCache = { catalog, taken_avatars: taken };
                    renderCatalog(catalog, taken);
                } else {
                    grid.innerHTML = '<div class="p-3 text-warning text-center">' +
                        __t("No avatars in the library.") + '</div>';
                }
            })
            .catch(() => {
                grid.innerHTML = '<div class="p-3 text-danger text-center">' + __t("Error loading avatar library.") +
                    '</div>';
            });
    }

    function renderCatalog(catalog, takenAvatars = []) {
        const grid = document.getElementById("avatar-catalog-grid");
        if (!grid) return;
        const inputEl = activeFieldKey ? document.getElementById("field-" + activeFieldKey) : null;
        const currentVal = inputEl ? inputEl.value : "";
        const fragment = document.createDocumentFragment();

        Object.keys(catalog).forEach((catKey) => {
            const cat = catalog[catKey];
            (cat.avatars || []).forEach((url) => {
                fragment.appendChild(createAvatarCard(url, catKey, takenAvatars, currentVal));
            });
        });

        grid.innerHTML = "";
        grid.appendChild(fragment);
        applyGridFilter();
    }

    function sanitizeAvatarUrl(rawUrl) {
        const str = String(rawUrl || "").trim();
        if (!str || /[\u0000-\u001F\u007F"'<>\\]/.test(str)) {
            return "";
        }
        if ((str.startsWith("/") && !str.startsWith("//")) || /^https?:\/\/[^\s]+$/i.test(str)) {
            return str;
        }
        return "";
    }

    function createAvatarCard(url, catKey, takenAvatars, currentVal) {
        const safeUrl = sanitizeAvatarUrl(url);
        const item = document.createElement("div");
        item.className = "avatar-card-item";
        item.dataset.avatarUrl = safeUrl;
        item.dataset.category = catKey;

        const isTaken = Array.isArray(takenAvatars) && takenAvatars.includes(url) && url !== currentVal;
        if (isTaken) {
            item.classList.add("is-taken");
            item.title = __t("Avatar already used by another user");
            const badge = document.createElement("span");
            badge.className = "avatar-taken-badge";
            badge.innerHTML = '<i class="bi bi-lock-fill" aria-hidden="true"></i> ' + __t("In use");
            item.appendChild(badge);
        } else {
            item.setAttribute("role", "button");
            item.tabIndex = 0;
            item.setAttribute("aria-label", __t("Select avatar"));
            if (selectedAvatarUrl === url) item.classList.add("is-selected");
            item.addEventListener("click", () => handleAvatarSelect(safeUrl, item));
            item.addEventListener("keydown", (e) => {
                if (e.key === "Enter" || e.key === " ") {
                    e.preventDefault();
                    handleAvatarSelect(safeUrl, item);
                }
            });
        }

        const img = document.createElement("img");
        img.src = safeUrl;
        img.alt = "Avatar";
        img.loading = "lazy";
        item.appendChild(img);
        return item;
    }

    function handleAvatarSelect(url, itemEl) {
        if (itemEl?.classList.contains("is-taken")) return;
        selectedAvatarUrl = url;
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
            label.textContent = safeUrl
                ? (safeUrl.split("/").pop() || __t("Selected avatar"))
                : __t("No avatar selected");
        }
        if (applyBtn) applyBtn.disabled = !safeUrl;
    }

    function setupCatalogFilters() {
        const catButtons = document.querySelectorAll(".avatar-cat-btn");
        const searchInput = document.getElementById("avatar-search-filter");

        catButtons.forEach((btn) => {
            btn.addEventListener("click", (e) => {
                catButtons.forEach((b) => b.classList.remove("active"));
                e.currentTarget.classList.add("active");
                applyGridFilter();
            });
        });

        if (searchInput) searchInput.addEventListener("input", applyGridFilter);
    }

    function getRandomStyleIndex(length) {
        if (length <= 1) return 0;
        if (globalThis.crypto?.getRandomValues) {
            const arr = new Uint32Array(1);
            globalThis.crypto.getRandomValues(arr);
            return arr[0] % length;
        }
        return (Date.now() & 0x7fffffff) % length;
    }

    function setupGenerateButton() {
        const genBtn = document.getElementById("btn-generate-avatar");
        if (!genBtn) return;

        genBtn.addEventListener("click", () => {
            const activeCatBtn = document.querySelector(".avatar-cat-btn.active");
            const cat = activeCatBtn ? activeCatBtn.dataset.category : "all";
            const styles = ["animals", "wildlife", "mascots", "bottts", "logos"];
            const targetStyle = cat !== "all" && styles.includes(cat)
                ? cat
                : styles[getRandomStyleIndex(styles.length)];

            const origHtml = genBtn.innerHTML;
            genBtn.disabled = true;
            genBtn.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span>${__t("Generating...")}`;
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content
                || document.querySelector('input[name="_csrf"]')?.value || "";

            fetch(`${resolveTierApiPrefix()}/engine/avatar/generate`, {
                method: "POST",
                headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken },
                credentials: "same-origin",
                body: JSON.stringify({
                    style: targetStyle,
                    module_id: activeModuleId,
                    record_id: activeRecordId,
                }),
            })
                .then((res) => res.json())
                .then((data) => {
                    genBtn.disabled = false;
                    genBtn.innerHTML = origHtml;
                    const newUrl = data?.data?.avatar_url || data?.avatar_url;
                    if (newUrl) {
                        const grid = document.getElementById("avatar-catalog-grid");
                        if (grid) {
                            const newCard = createAvatarCard(newUrl, targetStyle, [], "");
                            grid.prepend(newCard);
                            handleAvatarSelect(newUrl, newCard);
                            grid.scrollTop = 0;
                            applyGridFilter();
                        }
                    }
                })
                .catch(() => {
                    genBtn.disabled = false;
                    genBtn.innerHTML = origHtml;
                });
        });
    }

    function applyGridFilter() {
        const activeCatBtn = document.querySelector(".avatar-cat-btn.active");
        const cat = activeCatBtn ? activeCatBtn.dataset.category : "all";
        const search = (document.getElementById("avatar-search-filter")?.value || "").toLowerCase().trim();
        const countBadge = document.getElementById("avatar-catalog-count-badge");
        const items = document.querySelectorAll(".avatar-card-item");
        let visibleCount = 0;

        items.forEach((it) => {
            const itCat = it.dataset.category || "";
            const itUrl = (it.dataset.avatarUrl || "").toLowerCase();
            const matchesCat = cat === "all" || itCat === cat;
            const matchesSearch = search === "" || itUrl.includes(search) || itCat.includes(search);
            const isVisible = matchesCat && matchesSearch;

            it.style.display = isVisible ? "flex" : "none";
            if (isVisible) visibleCount++;
        });

        if (countBadge) countBadge.textContent = visibleCount + (" " + __t("avatars"));
    }

    function setupApplyButton(modalEl) {
        const applyBtn = document.getElementById("btn-apply-avatar-selection");
        if (applyBtn) {
            applyBtn.addEventListener("click", () => {
                if (activeFieldKey && selectedAvatarUrl) {
                    applySelectionToField(selectedAvatarUrl);
                    hideModal(modalEl);
                }
            });
        }
    }

    function hideModal(modalEl) {
        if (modalEl && root.bootstrap) {
            root.bootstrap.Modal.getInstance(modalEl)?.hide();
        }
    }

    function applySelectionToField(url) {
        if (!activeFieldKey) return;

        const hiddenInput = document.getElementById("field-" + activeFieldKey);
        const displayInput = document.getElementById("display-" + activeFieldKey);
        const thumbWrapper = document.getElementById("avatar-thumb-wrapper-" + activeFieldKey);
        const clearBtn = document.getElementById("btn-clear-" + activeFieldKey);

        if (hiddenInput) {
            hiddenInput.value = url;
            hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
        }

        if (displayInput) {
            const fileName = url.split("/").pop() || url;
            if ("value" in displayInput) {
                displayInput.value = fileName;
            } else {
                displayInput.textContent = fileName;
            }
        }
        if (thumbWrapper) {
            thumbWrapper.innerHTML = `<img src="${escapeHtml(url)}" `
                + `id="avatar-preview-img-${escapeHtml(activeFieldKey)}" `
                + 'class="rounded-circle w-100 h-100 object-fit-cover engine-avatar-input-img" '
                + 'alt="Avatar">';
            const zoomBtn = thumbWrapper.closest(".btn-zoom-avatar");
            if (zoomBtn) zoomBtn.dataset.avatarUrl = url;
        }
        if (clearBtn) clearBtn.classList.remove("d-none");
    }

    function setupClearButtons() {
        document.addEventListener("click", (e) => {
            const btn = e.target.closest(".btn-clear-avatar-picker");
            if (!btn) return;
            e.stopPropagation();
            const key = btn.dataset.fieldKey;
            if (!key) return;

            const hiddenInput = document.getElementById("field-" + key);
            const displayInput = document.getElementById("display-" + key);
            const thumbWrapper = document.getElementById("avatar-thumb-wrapper-" + key);

            if (hiddenInput) {
                hiddenInput.value = "";
                hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
            }
            if (displayInput) {
                if ("value" in displayInput) {
                    displayInput.value = "";
                } else {
                    displayInput.innerHTML = '<span class="text-secondary opacity-75">'
                        + __t("Select an avatar or upload a photo...") + "</span>";
                }
            }

            if (thumbWrapper) {
                thumbWrapper.innerHTML = `<span id="avatar-placeholder-${escapeHtml(key)}" `
                    + 'class="engine-avatar-input-placeholder rounded-circle d-inline-flex '
                    + 'align-items-center justify-content-center">'
                    + '<i class="bi bi-person text-secondary engine-avatar-placeholder-icon"></i></span>';
                const zoomBtn = thumbWrapper.closest(".btn-zoom-avatar");
                if (zoomBtn) zoomBtn.dataset.avatarUrl = "";
            }

            btn.classList.add("d-none");
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAvatarPicker);
    } else {
        initAvatarPicker();
    }
})(globalThis);
