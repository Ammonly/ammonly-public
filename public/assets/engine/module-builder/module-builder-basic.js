/**
 * Module Builder Basic Info, Modes, Presets, and Icons Controller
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
    function state() {
        return root.AmmonlyModuleBuilderState?.STATE;
    }

    function stateModule() {
        return root.AmmonlyModuleBuilderState;
    }

    function setModuleIcon(iconClass) {
        const s = state();
        if (s) {
            s.basic.iconClass = iconClass;
        }
        const iconInput = document.getElementById("module-icon-input");
        const iconPreviewI = document.getElementById("module-icon-preview-i");
        const iconNameText = document.getElementById("module-icon-name-text");

        if (iconInput) {
            iconInput.value = iconClass;
        }
        if (iconPreviewI) {
            iconPreviewI.className = `${iconClass} fs-2`;
        }
        if (iconNameText) {
            iconNameText.textContent = iconClass;
        }

        document.querySelectorAll(".icon-tile").forEach((tile) => {
            if (tile.dataset.icon === iconClass) {
                tile.classList.add("active");
            } else {
                tile.classList.remove("active");
            }
        });
    }

    function syncBasicDataFromInputs() {
        const s = state();
        if (!s) {
            return;
        }
        const labelInput = document.getElementById("module-label-input");
        const nameInput = document.getElementById("module-name-input");
        const routeInput = document.getElementById("module-route-input");
        const tableInput = document.getElementById("module-table-input");
        const iconInput = document.getElementById("module-icon-input");
        const descInput = document.getElementById("module-desc-input");
        const presSelect = document.getElementById("module-presentation-select");

        if (labelInput) {
            s.basic.label = labelInput.value.trim();
        }
        if (nameInput) {
            s.basic.name = nameInput.value.trim();
        }
        if (routeInput) {
            let r = routeInput.value.trim();
            if (r && !r.startsWith("/")) {
                r = `/${r}`;
            }
            s.basic.routeUrl = r || `/${s.basic.name.replaceAll("_", "-")}`;
        }
        if (tableInput) {
            const fallbackPrefix = s.basic.tablePrefix || "p_mod_";
            s.basic.tableName = tableInput.value.trim() || `${fallbackPrefix}${s.basic.name}_records`;
        }
        if (iconInput) {
            s.basic.iconClass = iconInput.value.trim() || "bi bi-box-seam";
        }
        if (descInput) {
            s.basic.description = descInput.value.trim();
        }
        if (presSelect) {
            s.basic.createPresentationMode = presSelect.value;
        }

        const views = ["list"];
        document.querySelectorAll(".view-toggle:checked").forEach((chk) => {
            views.push(chk.value);
        });
        s.basic.supportedViews = views;
    }

    function switchToAdvancedMode(btnAdv, btnExp, app, s) {
        if (s) {
            s.wizardMode = "advanced";
        }
        btnAdv.classList.remove("btn-outline-secondary");
        btnAdv.classList.add("btn-primary");
        btnExp.classList.remove("btn-primary");
        btnExp.classList.add("btn-outline-secondary");
        app?.classList.remove("express-mode");
        root.AmmonlyModuleBuilderNav?.goToStep(s ? s.currentStep : 1);
    }

    function resolveExpressTargetStep(currentStep) {
        if (currentStep === 2) {
            return 3;
        }
        if (currentStep === 4 || currentStep === 5) {
            return 6;
        }
        return currentStep || 1;
    }

    function switchToExpressMode(btnAdv, btnExp, app, s) {
        if (s) {
            s.wizardMode = "express";
        }
        btnExp.classList.remove("btn-outline-secondary");
        btnExp.classList.add("btn-primary");
        btnAdv.classList.remove("btn-primary");
        btnAdv.classList.add("btn-outline-secondary");
        app?.classList.add("express-mode");
        root.AmmonlyModuleBuilderNav?.goToStep(resolveExpressTargetStep(s?.currentStep));
    }

    function bindModeSwitchEvents() {
        const btnAdv = document.getElementById("btn-mode-advanced");
        const btnExp = document.getElementById("btn-mode-express");
        const app = document.getElementById("module-builder-app");
        const s = state();

        if (btnAdv && btnExp) {
            btnAdv.addEventListener("click", () => switchToAdvancedMode(btnAdv, btnExp, app, s));
            btnExp.addEventListener("click", () => switchToExpressMode(btnAdv, btnExp, app, s));
        }
    }

    function bindPresetsEvents() {
        document.querySelectorAll(".preset-btn").forEach((btn) => {
            btn.addEventListener("click", () => {
                const label = btn.dataset.label || "";
                const name = btn.dataset.name || "";
                const icon = btn.dataset.icon || "bi bi-box-seam";
                const desc = btn.dataset.desc || "";
                const sm = stateModule();

                const labelInput = document.getElementById("module-label-input");
                const nameInput = document.getElementById("module-name-input");
                const routeInput = document.getElementById("module-route-input");
                const tableInput = document.getElementById("module-table-input");
                const descInput = document.getElementById("module-desc-input");

                if (labelInput) {
                    labelInput.value = label;
                    sm?.setLabelManuallyEdited(true);
                }
                if (nameInput) {
                    nameInput.value = name;
                    sm?.setNameManuallyEdited(true);
                }
                if (routeInput) {
                    routeInput.value = name.replaceAll("_", "-");
                }
                const prefixSelect = document.getElementById("module-table-prefix-select");
                const prefix = prefixSelect ? prefixSelect.value : (state()?.basic?.tablePrefix || "p_mod_");
                if (tableInput) {
                    tableInput.value = `${prefix}${name}_records`;
                }
                if (descInput) {
                    descInput.value = desc;
                }

                setModuleIcon(icon);
                syncBasicDataFromInputs();

                const s = state();
                if (s && s.fields.length > 0 && s.fields[0].isCoreField) {
                    s.fields[0].label = `${__t("Name (")}${label})`;
                    const mainDisplay = document.getElementById("main-field-label-display");
                    if (mainDisplay) {
                        mainDisplay.textContent = s.fields[0].label;
                    }
                }
            });
        });
    }

    function bindIconPickerEvents() {
        document.querySelectorAll(".icon-tile").forEach((tile) => {
            tile.addEventListener("click", () => {
                const icon = tile.dataset.icon || "bi bi-box-seam";
                setModuleIcon(icon);
            });
        });

        const btnOpenCatalog = document.getElementById("btn-open-icon-catalog");
        const modalEl = document.getElementById("modal-module-icon-picker");
        const grid = document.getElementById("builder-icon-picker-grid");
        const searchInput = document.getElementById("builder-icon-search-input");
        const countLabel = document.getElementById("builder-icon-picker-count");
        const iconsList = globalThis.AMMONLY_BOOTSTRAP_ICONS || [];
        const sm = stateModule();

        function renderModalIcons(filterText) {
            if (!grid) {
                return;
            }
            clearDomNode(grid);
            const q = (filterText || "").toLowerCase().trim();
            const filtered = q === ""
                ? iconsList.slice(0, 120)
                : iconsList.filter((i) => i.value.toLowerCase().includes(q) || i.text.toLowerCase().includes(q));

            if (countLabel) {
                countLabel.textContent = `${__t("Displayed")} ${filtered.length}` +
                    ` ${__t("of")} ${iconsList.length} ${__t("icons")}`;
            }

            filtered.forEach((icon) => {
                const col = document.createElement("div");
                col.className = "col-3 col-sm-2 text-center";
                const escapeFn = sm?.escapeHtml || globalThis.AmmonlyUtils?.escapeHtml;
                const safeVal = escapeFn
                    ? escapeFn(icon.value)
                    : String(icon.value ?? "").replace(/[&<>"']/g, "");
                const safeText = escapeFn
                    ? escapeFn(icon.text)
                    : String(icon.text ?? "").replace(/[&<>"']/g, "");
                col.innerHTML = `
                    <div class="modal-icon-item" data-icon="${safeVal}" title="${safeVal}">
                        <i class="${safeVal} fs-3 d-block text-primary mb-1"></i>
                        <span class="small text-truncate d-block" style="font-size: 0.65rem;">
                            ${safeText}
                        </span>
                    </div>
                `;
                grid.appendChild(col);
            });
        }

        grid?.addEventListener("click", (evt) => {
            const item = evt.target.closest(".modal-icon-item");
            if (!item) {
                return;
            }
            const iconVal = item.dataset.icon;
            if (iconVal) {
                setModuleIcon(iconVal);
                if (modalEl && globalThis.bootstrap?.Modal) {
                    globalThis.bootstrap.Modal.getInstance(modalEl)?.hide();
                }
            }
        });

        if (btnOpenCatalog && modalEl) {
            btnOpenCatalog.addEventListener("click", () => {
                if (searchInput) {
                    searchInput.value = "";
                }
                renderModalIcons("");
                if (globalThis.bootstrap?.Modal) {
                    const inst = globalThis.bootstrap.Modal.getOrCreateInstance(modalEl);
                    inst.show();
                }
            });
        }

        if (searchInput) {
            searchInput.addEventListener("input", () => {
                renderModalIcons(searchInput.value);
            });
        }
    }

    function updateBasicTableName(tableInput, prefixSelect, nameInput, s) {
        if (!tableInput || !s) {
            return;
        }
        const prefix = prefixSelect ? prefixSelect.value : (s.basic?.tablePrefix || "p_mod_");
        const slug = nameInput ? nameInput.value.trim() : "";
        tableInput.value = slug ? `${prefix}${slug}_records` : "";
        s.basic.tableName = tableInput.value;
    }

    function syncBasicRouteAndTable(slug, els, s) {
        if (els.routeInput && s) {
            const dashed = slug.replaceAll("_", "-");
            els.routeInput.value = slug ? dashed : "";
            s.basic.routeUrl = slug ? `/${dashed}` : "";
        }
        updateBasicTableName(els.tableInput, els.prefixSelect, els.nameInput, s);
    }

    function updateCoreFieldLabel(val, s) {
        if (s && s.fields.length > 0 && s.fields[0].isCoreField) {
            s.fields[0].label = val ? `${__t("Name (")}${val})` : __t("Name");
            const mainDisplay = document.getElementById("main-field-label-display");
            if (mainDisplay) {
                mainDisplay.textContent = s.fields[0].label;
            }
        }
    }

    function handleBasicNameInput(els, s, sm) {
        sm?.setNameManuallyEdited(true);
        const slug = sm ? sm.slugify(els.nameInput.value) : els.nameInput.value;
        els.nameInput.value = slug;
        if (s) {
            s.basic.name = slug;
        }
        syncBasicRouteAndTable(slug, els, s);

        if (!sm?.isLabelManuallyEdited() && els.labelInput) {
            const suggested = slug
                .split("_")
                .filter(Boolean)
                .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
                .join(" ");
            els.labelInput.value = suggested;
            if (s) {
                s.basic.label = suggested;
            }
            updateCoreFieldLabel(suggested, s);
        }
    }

    function handleBasicLabelInput(els, s, sm) {
        sm?.setLabelManuallyEdited(true);
        const val = els.labelInput.value.trim();
        if (s) {
            s.basic.label = val;
        }
        updateCoreFieldLabel(val, s);

        if (!sm?.isNameManuallyEdited() && els.nameInput) {
            const slug = sm ? sm.slugify(val) : val;
            els.nameInput.value = slug;
            if (s) {
                s.basic.name = slug;
            }
            syncBasicRouteAndTable(slug, els, s);
        }
    }

    function bindBasicInfoEvents() {
        const els = {
            labelInput: document.getElementById("module-label-input"),
            nameInput: document.getElementById("module-name-input"),
            routeInput: document.getElementById("module-route-input"),
            tableInput: document.getElementById("module-table-input"),
            prefixSelect: document.getElementById("module-table-prefix-select")
        };
        const s = state();
        const sm = stateModule();

        els.nameInput?.addEventListener("input", () => handleBasicNameInput(els, s, sm));
        els.labelInput?.addEventListener("input", () => handleBasicLabelInput(els, s, sm));
        els.prefixSelect?.addEventListener("change", () => {
            updateBasicTableName(els.tableInput, els.prefixSelect, els.nameInput, s);
        });
    }

    root.AmmonlyModuleBuilderBasic = {
        setModuleIcon,
        syncBasicDataFromInputs,
        bindModeSwitchEvents,
        bindPresetsEvents,
        bindIconPickerEvents,
        bindBasicInfoEvents
    };
})(globalThis);
