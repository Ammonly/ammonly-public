/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/search/global-search.js
 * @description Advanced Global Search coordinator wiring topbar, modal, settings, and shortcuts.
 */

(() => {
    "use strict";

    const Settings = () => globalThis.AmmonlySearchSettings;
    const Topbar = () => globalThis.AmmonlySearchTopbar;
    const Modal = () => globalThis.AmmonlySearchModal;

    class GlobalSearchController {
        constructor() {
            this.modalEl = document.getElementById("global-search-modal");
            this.input = document.getElementById("global-search-input");
            this.results = document.getElementById("global-search-results");
            this.spinner = document.getElementById("global-search-spinner");
            this.btnClear = document.getElementById("global-search-btn-clear");
            this.btnSettings = document.getElementById("btn-search-open-settings");
            this.metricsBadge = document.getElementById("global-search-metrics-badge");
            this.execTime = document.getElementById("global-search-exec-time");
            this.modeButtons = document.querySelectorAll(".global-search-mode-pill");

            this.topbarInput = document.getElementById("topbar-global-search");
            this.topbarDropdown = document.getElementById("topbar-search-dropdown");
            this.topbarModuleSelect = document.getElementById("topbar-search-module");
            this.topbarModeSelect = document.getElementById("topbar-search-mode");
            this.btnTopbarSettings = document.getElementById("btn-topbar-search-settings");
            this.btnTopbarHelp = document.getElementById("btn-topbar-search-help");
            this.topbarHelpPopover = document.getElementById("topbar-search-help-popover");
            this.btnTopbarHelpClose = document.getElementById("btn-topbar-search-help-close");
            this.topbarDebounceTimer = null;
            this.topbarController = null;
            this.topbarActiveIndex = -1;
            this.topbarItemsList = [];

            this.settingsModalEl = document.getElementById("search-settings-modal");
            this.settingsModeSelect = document.getElementById("search-setting-default-mode");
            this.settingsLimitSelect = document.getElementById("search-setting-limit");
            this.settingsModulesContainer = document.getElementById("search-settings-modules-list");
            this.btnSaveSettings = document.getElementById("btn-search-save-settings");
            this.btnResetSettings = document.getElementById("btn-search-reset-defaults");
            this.btnSelectAll = document.getElementById("btn-select-all-modules");
            this.btnDeselectAll = document.getElementById("btn-deselect-all-modules");

            this.activeMode = "smart";
            this.debounceTimer = null;
            this.currentController = null;
            this.activeIndex = -1;
            this.itemsList = [];

            this.bsModal = null;
            this.bsSettingsModal = null;
            this.modulesLoaded = false;

            this.init();
        }

        init() {
            if (globalThis.bootstrap?.Modal) {
                if (this.modalEl) {
                    this.bsModal = new globalThis.bootstrap.Modal(this.modalEl);
                    this.modalEl.addEventListener("shown.bs.modal", () => {
                        this.input?.focus();
                        this.input?.select();
                    });
                }
                if (this.settingsModalEl) {
                    this.bsSettingsModal = new globalThis.bootstrap.Modal(this.settingsModalEl);
                }
            }

            const mobileSearchBtn = document.getElementById("btn-mobile-search");
            mobileSearchBtn?.addEventListener("click", () => {
                this.open();
            });

            Topbar()?.bindTopbarSearch(this);
            Modal()?.bindInputEvents(this);
            Modal()?.bindModeButtons(this);
            this.bindGlobalShortcuts();
            this.bindSettingsEvents();
            this.initTopbarControls();
            this.ensureModulesLoaded();
        }

        bindGlobalShortcuts() {
            document.addEventListener("keydown", (e) => {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
                    e.preventDefault();
                    if (this.topbarInput) {
                        this.topbarInput.focus();
                        this.topbarInput.select();
                    } else {
                        this.open();
                    }
                }
            });
        }

        open(initialQuery = "") {
            Modal()?.open(this, initialQuery);
        }

        renderResultItem(item, term) {
            return Modal()?.renderResultItem ? Modal().renderResultItem(item, term) : "";
        }

        bindSettingsEvents() {
            this.btnSettings?.addEventListener("click", () => {
                this.bsModal?.hide();
                Settings()?.loadSettings(this);
                this.bsSettingsModal?.show();
            });

            this.btnSaveSettings?.addEventListener("click", () => Settings()?.saveSettings(this));
            this.btnResetSettings?.addEventListener("click", () => Settings()?.resetSettings(this));

            this.btnSelectAll?.addEventListener("click", () => {
                const cbs = this.settingsModulesContainer?.querySelectorAll(".module-toggle-cb");
                for (const cb of cbs || []) {
                    cb.checked = true;
                }
            });

            this.btnDeselectAll?.addEventListener("click", () => {
                const cbs = this.settingsModulesContainer?.querySelectorAll(".module-toggle-cb");
                for (const cb of cbs || []) {
                    cb.checked = false;
                }
            });
        }

        async initTopbarControls() {
            const savedMode = globalThis.AmmonlyPreferenceManager
                ? globalThis.AmmonlyPreferenceManager.get("search_mode", { defaultValue: "smart" })
                : globalThis.localStorage?.getItem("ammonly_search_mode");
            if (savedMode && this.topbarModeSelect) {
                this.topbarModeSelect.value = savedMode;
                this.activeMode = savedMode;
                this.syncModalModeButtons(savedMode);
            }

            this.topbarModeSelect?.addEventListener("change", () => {
                this.activeMode = this.topbarModeSelect.value;
                if (globalThis.AmmonlyPreferenceManager) {
                    globalThis.AmmonlyPreferenceManager.set("search_mode", this.activeMode);
                } else {
                    globalThis.localStorage?.setItem("ammonly_search_mode", this.activeMode);
                }
                this.syncModalModeButtons(this.activeMode);
                const val = this.topbarInput?.value.trim();
                if (val) {
                    Topbar()?.executeTopbarSearch(this, val);
                }
            });

            this.topbarModuleSelect?.addEventListener("change", () => {
                const val = this.topbarInput?.value.trim();
                if (val) {
                    Topbar()?.executeTopbarSearch(this, val);
                }
            });

            this.settingsModulesContainer?.addEventListener("click", (e) => {
                const card = e.target.closest(".module-setting-card");
                if (!card) {
                    return;
                }
                const cb = card.querySelector(".module-toggle-cb");
                if (cb && e.target !== cb) {
                    cb.checked = !cb.checked;
                }
            });

            this.topbarInput?.addEventListener("focus", () => this.ensureModulesLoaded());
            this.topbarModuleSelect?.addEventListener("focus", () => this.ensureModulesLoaded());
            this.topbarModuleSelect?.addEventListener("mousedown", () => this.ensureModulesLoaded());
            this.btnTopbarSettings?.addEventListener("click", () => this.ensureModulesLoaded());
            this.btnSettings?.addEventListener("click", () => this.ensureModulesLoaded());
            this.modalEl?.addEventListener("show.bs.modal", () => this.ensureModulesLoaded());
            this.settingsModalEl?.addEventListener("show.bs.modal", () => this.ensureModulesLoaded());
        }

        async ensureModulesLoaded() {
            if (this.modulesLoaded) {
                return;
            }
            this.modulesLoaded = true;
            await Settings()?.refreshModules(this);
        }

        syncModalModeButtons(mode) {
            for (const btn of this.modeButtons) {
                const isActive = btn.dataset.mode === mode;
                btn.classList.toggle("active", isActive);
                btn.setAttribute("aria-checked", isActive ? "true" : "false");
            }
        }
    }

    let globalSearchInstance = null;
    function initGlobalSearchController() {
        if (!globalSearchInstance) {
            globalSearchInstance = new GlobalSearchController();
        }
        return globalSearchInstance;
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => {
            initGlobalSearchController();
        });
    } else {
        initGlobalSearchController();
    }
})();
