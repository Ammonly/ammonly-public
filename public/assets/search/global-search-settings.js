/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file global-search-settings.js
 * @description Settings controller, persistence, and module selector population for global search.
 * @module GlobalSearch/Settings
 */

(function () {
    const I18n = () => globalThis.AmmonlySearchI18n;

    function stripTierBaseSegments(segments) {
        const ds = document.body?.dataset;
        const rawBase = String(ds?.basePath || ds?.tierPrefix || globalThis.AMMONLY_TIER_PREFIX || "")
            .replaceAll("/", "")
            .trim();
        if (rawBase && segments[0] === rawBase) {
            return segments.slice(1);
        }
        return segments;
    }

    function matchUrlModuleCandidate(segments, availableNames) {
        if (segments.length === 0) {
            return "";
        }
        const trimmed = segments[0] === "modules" ? segments.slice(1) : segments;
        const candidates = [trimmed[0], trimmed.slice(0, 2).join("_")].filter(Boolean);
        return candidates.find((c) => availableNames.includes(c)) || "";
    }

    function detectCurrentPageModule(availableNames) {
        const rawSegments = (globalThis.location?.pathname || "").split("/").filter(Boolean);
        const fromUrl = matchUrlModuleCandidate(stripTierBaseSegments(rawSegments), availableNames);
        if (fromUrl) {
            return fromUrl;
        }

        const mainContainer = document.querySelector(
            ".engine-grid[data-module-name], .engine-grid[data-module], " +
            ".engine-detail[data-module-name], .engine-detail[data-module], " +
            ".engine-form[data-module-name], .engine-form[data-module]"
        );
        const domMod = mainContainer?.dataset?.moduleName || mainContainer?.dataset?.module;
        return domMod && availableNames.includes(domMod) ? domMod : "";
    }

    function populateTopbarModules(ctx, modules) {
        if (!ctx.topbarModuleSelect) {
            return;
        }

        const prevSelected = ctx.topbarModuleSelect.value;

        while (ctx.topbarModuleSelect.options.length > 1) {
            ctx.topbarModuleSelect.remove(1);
        }

        if (ctx.topbarModuleSelect.options.length > 0) {
            ctx.topbarModuleSelect.options[0].textContent = I18n()?.t?.("allModules") || "All";
        }

        const availableNames = [];
        const enabledModulesList = [];
        for (const mod of modules) {
            if (mod.is_enabled === false) {
                continue;
            }
            availableNames.push(mod.module_name);
            enabledModulesList.push(mod);
            const opt = document.createElement("option");
            opt.value = mod.module_name;
            opt.textContent = I18n()?.getModuleLabel?.(mod.module_name, mod.label) || mod.module_name;
            ctx.topbarModuleSelect.appendChild(opt);
        }

        ctx.availableModules = enabledModulesList;
        ctx.detectedPageModule = detectCurrentPageModule(availableNames);
        ctx.topbarModuleSelect.value = prevSelected && availableNames.includes(prevSelected) ? prevSelected : "";
        globalThis.AmmonlySearchModal?.syncScopeButtons?.(ctx);
    }

    function getSettingsUrl() {
        const ep = "/api/v1/search/settings";
        return globalThis.AmmonlyUtils?.prefixPath?.(ep) || ep;
    }

    async function refreshModules(ctx) {
        try {
            const res = await fetch(getSettingsUrl(), {
                headers: { Accept: "application/json" }
            });
            if (!res.ok) {
                return;
            }
            const json = await res.json();
            const modules = json.data?.modules || [];
            populateTopbarModules(ctx, modules);
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function renderSettingsModules(ctx, modules, settings) {
        const enabledMods = settings.enabled_modules || [];
        const esc = I18n()?.escapeHtml || ((s) => s);
        const getLabel = I18n()?.getModuleLabel || ((m, l) => l || m);

        let html = "";
        for (const mod of modules) {
            const isEnabled = enabledMods.length === 0 || enabledMods.includes(mod.module_name);
            const label = getLabel(mod.module_name, mod.label);
            html += `
                <div class="col-md-6 col-lg-4">
                    <div class="card h-100 border shadow-none bg-body-tertiary module-setting-card"
                         data-module="${esc(mod.module_name)}">
                        <div class="card-body p-3 d-flex align-items-center justify-content-between">
                            <div class="d-flex align-items-center me-3 overflow-hidden flex-grow-1">
                                <i class="${esc(mod.icon_class || 'bi bi-box')}
                                          module-setting-card__icon text-primary flex-shrink-0"
                                   aria-hidden="true"></i>
                                <span class="module-setting-card__title text-truncate">
                                    ${esc(label)}
                                </span>
                            </div>
                            <div class="form-check form-switch m-0 p-0 flex-shrink-0">
                                <input type="checkbox"
                                       class="form-check-input module-toggle-cb"
                                       role="switch"
                                       data-module="${esc(mod.module_name)}"
                                       id="module-toggle-${esc(mod.module_name)}"
                                       aria-label="${esc(label)}"
                                       ${isEnabled ? "checked" : ""}>
                            </div>
                        </div>
                    </div>
                </div>`;
        }

        ctx.settingsModulesContainer.innerHTML = html;
    }

    async function loadSettings(ctx) {
        if (!ctx.settingsModulesContainer) {
            return;
        }
        const esc = I18n()?.escapeHtml || ((s) => s);
        const t = I18n()?.t || ((k) => k);

        ctx.settingsModulesContainer.innerHTML = `
            <div class="text-center py-4 text-secondary">
                <div class="spinner-border spinner-border-sm text-primary me-2"></div>
                ${esc(t("loadingModules"))}
            </div>`;

        try {
            const res = await fetch(getSettingsUrl(), {
                headers: { Accept: "application/json" }
            });
            const json = await res.json();
            const data = json.data || {};
            const settings = data.settings || {};
            const modules = data.modules || [];

            if (ctx.settingsModeSelect) {
                ctx.settingsModeSelect.value = settings.default_mode || "smart";
            }
            if (ctx.settingsLimitSelect) {
                ctx.settingsLimitSelect.value = String(settings.limit_per_module || 5);
            }

            renderSettingsModules(ctx, modules, settings);
        } catch (err) {
            ctx.settingsModulesContainer.innerHTML = `
                <div class="text-danger py-3 text-center">
                    ${esc(t("loadingSettingsError", { msg: err.message }))}
                </div>`;
        }
    }

    async function processSaveSettings(ctx, payload) {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
        const response = await fetch(getSettingsUrl(), {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "X-CSRF-Token": csrfToken
            },
            body: JSON.stringify(payload)
        });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        ctx.bsSettingsModal?.hide();
        await refreshModules(ctx);
    }

    function saveSettings(ctx) {
        const enabledModules = [];
        const moduleCbs = ctx.settingsModulesContainer?.querySelectorAll(".module-toggle-cb:checked");
        for (const cb of moduleCbs || []) {
            enabledModules.push(cb.dataset.module);
        }

        const defaultMode = ctx.settingsModeSelect?.value || "smart";
        const limit = Number.parseInt(ctx.settingsLimitSelect?.value || "5", 10);

        const payload = {
            enabled_modules: enabledModules,
            searchable_fields: {},
            default_mode: defaultMode,
            limit_per_module: limit
        };

        processSaveSettings(ctx, payload).catch((err) => {
            console.error("Error saving settings:", err);
        });
    }

    function resetSettings(ctx) {
        if (ctx.settingsModeSelect) {
            ctx.settingsModeSelect.value = "smart";
        }
        if (ctx.settingsLimitSelect) {
            ctx.settingsLimitSelect.value = "5";
        }

        const moduleCbs = ctx.settingsModulesContainer?.querySelectorAll(".module-toggle-cb");
        for (const cb of moduleCbs || []) {
            cb.checked = true;
        }
    }

    globalThis.AmmonlySearchSettings = {
        loadSettings,
        renderSettingsModules,
        processSaveSettings,
        saveSettings,
        resetSettings,
        refreshModules,
        populateTopbarModules,
        detectCurrentPageModule,
    };
})();
