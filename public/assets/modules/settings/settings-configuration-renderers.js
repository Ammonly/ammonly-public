/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file settings-configuration-renderers.js
 * @description Safe DOM component renderers for the Settings Configuration board.
 * @module Modules/Settings/Renderers
 */

(() => {
    const SAFE_ICON_RE = /^[a-zA-Z0-9\s_-]+$/;
    const SECRET_KEY_RE = /(?:secret|password|passwd|token|api_key|private_key|webhook_key|client_secret|smtp_pass)/i;

    function isSecretItem(item) {
        return Boolean(item?.is_secret) || SECRET_KEY_RE.test(String(item?.key || ""));
    }

    function sanitizeIcon(raw, fallback = "bi bi-gear") {
        const val = String(raw || "").trim();
        return val !== "" && SAFE_ICON_RE.test(val) ? val : fallback;
    }

    function el(tag, className = "", text = null) {
        const node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== null) { node.textContent = String(text); }
        return node;
    }

    function translateOrFallback(i18nKey, fallback, tr) {
        const translated = tr(i18nKey);
        return translated !== i18nKey ? translated : tr(fallback);
    }

    const resolveItemLabel = (item, tr) => translateOrFallback(`key_label_${item.key}`, item.label || item.key, tr);
    const resolveItemDescription = (item, tr) =>
        translateOrFallback(`key_desc_${item.key}`, item.description || "", tr);
    const resolveCategoryTitle = (cat, tr) => translateOrFallback(`cat_${cat.code}`, cat.label || cat.code, tr);
    const resolveCategoryDesc = (cat, tr) => translateOrFallback(`cat_${cat.code}_desc`, cat.description || "", tr);

    /** Renders the left category navigation buttons with live filtered counts. */
    function renderCategoryNav(navEl, categories, countsByCat, activeCat, totalCount, tr, onSelect) {
        if (!navEl) { return; }
        navEl.replaceChildren();

        navEl.appendChild(createNavButton({
            code: "all",
            title: tr("all_categories"),
            icon: "bi bi-grid",
            count: totalCount,
            isActive: activeCat === "all",
            onSelect,
        }));

        categories.forEach((cat) => {
            const count = countsByCat.get(cat.code) || 0;
            if (count === 0) { return; }
            navEl.appendChild(createNavButton({
                code: cat.code,
                title: resolveCategoryTitle(cat, tr),
                icon: sanitizeIcon(cat.icon),
                count,
                isActive: activeCat === cat.code,
                onSelect,
            }));
        });
    }

    function createNavButton({ code, title, icon, count, isActive, onSelect }) {
        const btn = el("button", `settings-cat-nav-btn${isActive ? " is-active" : ""}`);
        btn.type = "button";
        btn.dataset.category = code;
        btn.setAttribute("aria-pressed", isActive ? "true" : "false");

        const left = el("span", "d-inline-flex align-items-center gap-2 text-truncate");
        const iconNode = el("i", sanitizeIcon(icon));
        iconNode.setAttribute("aria-hidden", "true");
        left.append(iconNode, el("span", "text-truncate", title));

        const badge = el("span", "settings-cat-nav-count", String(count));
        btn.append(left, badge);
        btn.addEventListener("click", () => onSelect(code));
        return btn;
    }

    /** Renders a complete category card containing its matching parameter rows. */
    function createCategoryCard(cat, items, handlers, tr) {
        const section = el("section", "settings-category-card shadow-xs");
        section.dataset.categorySection = cat.code;
        section.id = `settings-cat-section-${cat.code}`;

        const header = el("header", "settings-category-header");
        const headerLeft = el("div", "d-flex align-items-center gap-2 min-w-0");
        const colorCode = /^[a-z]+$/.test(String(cat.color || "")) ? cat.color : "primary";
        const iconWrap = el("span", `settings-category-icon bg-${colorCode}-lt text-${colorCode}`);
        const iconEl = el("i", sanitizeIcon(cat.icon));
        iconEl.setAttribute("aria-hidden", "true");
        iconWrap.appendChild(iconEl);

        const titleWrap = el("div", "min-w-0");
        titleWrap.append(
            el("h3", "h4 m-0 fw-semibold text-truncate", resolveCategoryTitle(cat, tr)),
            el("div", "text-secondary small text-truncate", resolveCategoryDesc(cat, tr))
        );
        headerLeft.append(iconWrap, titleWrap);

        const countBadge = el("span", `badge bg-${colorCode}-lt text-${colorCode}`, String(items.length));
        header.append(headerLeft, countBadge);

        const list = el("div", "settings-param-list");
        items.forEach((item) => list.appendChild(createParameterRow(item, handlers, tr)));

        section.append(header, list);
        return section;
    }

    function createParameterRow(item, handlers, tr) {
        const row = el("div", "settings-param-row");
        row.dataset.settingKey = item.key;

        const metaCol = buildParameterMetaColumn(item, handlers.onCopyKey, tr);
        const ctrlCol = buildParameterControlColumn(item, row, handlers.onCommitValue, tr);

        row.append(metaCol, ctrlCol);
        return row;
    }

    function buildParameterMetaColumn(item, onCopyKey, tr) {
        const meta = el("div", "settings-param-meta");
        const titleRow = el("div", "d-flex align-items-center flex-wrap gap-2 mb-1");
        const labelEl = el("label", "fw-semibold text-body mb-0", resolveItemLabel(item, tr));
        labelEl.htmlFor = `setting-input-${item.key}`;
        titleRow.appendChild(labelEl);

        const keyBtn = el("button", "settings-key-pill", item.key);
        keyBtn.type = "button";
        keyBtn.title = tr("copy_key_hint");
        keyBtn.setAttribute("aria-label", `${tr("copy_key_hint")}: ${item.key}`);
        keyBtn.addEventListener("click", () => onCopyKey(item.key));
        titleRow.appendChild(keyBtn);

        if (item.is_readonly || item.consumer_active === false) {
            const roBadge = el("span", "badge bg-secondary-lt text-secondary d-inline-flex align-items-center gap-1");
            const lockIcon = el("i", item.consumer_active === false ? "bi bi-slash-circle" : "bi bi-lock-fill");
            lockIcon.setAttribute("aria-hidden", "true");
            const lblKey = item.consumer_active === false
                ? (item.inactive_hint || "badge_unused_tier")
                : "badge_readonly";
            roBadge.append(lockIcon, el("span", "", tr(lblKey)));
            titleRow.appendChild(roBadge);
        }
        meta.appendChild(titleRow);

        const descText = resolveItemDescription(item, tr);
        if (descText) {
            meta.appendChild(el("div", "text-secondary small", descText));
        }

        const hint = globalThis.AmmonlySettingsValidator?.formatConstraintHint(item.validation, tr) || "";
        if (hint || item.used_by) {
            const sub = el("div", "d-flex align-items-center flex-wrap gap-2 mt-1 text-muted small");
            if (hint) { sub.appendChild(el("span", "badge bg-azure-lt text-azure", hint)); }
            if (item.used_by) {
                const usedSpan = el("span", "font-monospace opacity-75", `${tr("used_by_prefix")} ${item.used_by}`);
                sub.appendChild(usedSpan);
            }
            meta.appendChild(sub);
        }
        return meta;
    }

    function buildParameterControlColumn(item, row, onCommitValue, tr) {
        const col = el("div", "settings-param-control");
        const rule = item.validation || { input_type: item.value_type || "string" };
        const feedback = el("div", "settings-param-feedback text-danger d-none");
        feedback.id = `setting-feedback-${item.key}`;

        const controlWrap = buildTypedControl(item, rule, row, feedback, onCommitValue, tr);
        col.append(controlWrap, feedback);
        return col;
    }

    function buildTypedControl(item, rule, row, feedback, onCommitValue, tr) {
        if (rule.input_type === "boolean") {
            return buildBooleanSwitch(item, row, feedback, onCommitValue, tr);
        }
        if (rule.input_type === "select") {
            return buildSelectControl(item, rule, row, feedback, onCommitValue, tr);
        }
        return buildTextOrNumberEditor(item, rule, row, feedback, onCommitValue, tr);
    }

    function buildBooleanSwitch(item, row, feedback, onCommitValue, tr) {
        const wrap = el("div", "form-check form-switch settings-switch-wrap");
        const input = el("input", "form-check-input settings-toggle-input");
        input.type = "checkbox";
        input.role = "switch";
        input.id = `setting-input-${item.key}`;
        input.checked = item.value === "1" || String(item.value).toLowerCase() === "true";
        input.disabled = !item.can_edit;
        input.dataset.locked = item.can_edit ? "0" : "1";

        const onBadgeCls = "badge bg-success-lt text-success";
        const offBadgeCls = "badge bg-secondary-lt text-secondary";
        const stateText = input.checked ? tr("state_on") : tr("state_off");
        const stateBadge = el("span", input.checked ? onBadgeCls : offBadgeCls, stateText);
        const statusIcon = el("span", "settings-save-status small ms-1");

        input.addEventListener("change", async () => {
            const prev = !input.checked;
            const candidate = input.checked ? "1" : "0";
            const ok = await onCommitValue(item, candidate, { input, row, feedback, statusIcon });
            if (!ok) { input.checked = prev; }
            stateBadge.className = input.checked ? onBadgeCls : offBadgeCls;
            stateBadge.textContent = input.checked ? tr("state_on") : tr("state_off");
        });

        wrap.append(input, stateBadge, statusIcon);
        return wrap;
    }

    function buildSelectControl(item, rule, row, feedback, onCommitValue, tr) {
        const wrap = el("div", "settings-inline-editor");
        const select = el("select", "form-select form-select-sm");
        select.id = `setting-input-${item.key}`;
        select.disabled = !item.can_edit;
        select.dataset.locked = item.can_edit ? "0" : "1";

        (rule.options || []).forEach((opt) => {
            const optionEl = el("option", "", tr(opt.label));
            optionEl.value = String(opt.value);
            if (String(opt.value) === String(item.value)) { optionEl.selected = true; }
            select.appendChild(optionEl);
        });

        const statusIcon = el("span", "settings-save-status small");
        select.addEventListener("change", async () => {
            const prevVal = String(item.value);
            const ok = await onCommitValue(item, select.value, { input: select, row, feedback, statusIcon });
            if (!ok) { select.value = prevVal; }
        });

        wrap.append(select, statusIcon);
        return wrap;
    }

    function buildTextOrNumberEditor(item, rule, row, feedback, onCommitValue, tr) {
        const wrap = el("div", "settings-inline-editor");
        const isSecret = isSecretItem(item);
        const isJson = !isSecret && rule.input_type === "json";
        const input = isJson
            ? el("textarea", "form-control form-control-sm font-monospace")
            : el("input", "form-control form-control-sm");
        input.id = `setting-input-${item.key}`;
        input.value = String(item.value ?? "");
        input.disabled = !item.can_edit;
        input.dataset.locked = item.can_edit ? "0" : "1";
        configureScalarInputAttributes(input, rule, isJson, isSecret);

        const saveBtn = createActionIconBtn("btn-primary d-none", "bi bi-check-lg", tr("save_btn"));
        const revertBtn = createActionIconBtn(
            "btn-outline-secondary d-none",
            "bi bi-arrow-counterclockwise",
            tr("cancel_btn")
        );
        const statusIcon = el("span", "settings-save-status small");
        const syncDirtyUi = () => {
            const dirty = input.value !== String(item.value ?? "");
            saveBtn.classList.toggle("d-none", !dirty);
            revertBtn.classList.toggle("d-none", !dirty);
            if (!dirty) { clearFieldError(input, feedback); }
        };
        const resetEditor = () => {
            input.value = String(item.value ?? "");
            syncDirtyUi();
        };
        const triggerSave = async () => {
            if (input.value === String(item.value ?? "")) { return; }
            if (await onCommitValue(item, input.value, { input, row, feedback, statusIcon })) { resetEditor(); }
        };

        input.addEventListener("input", syncDirtyUi);
        input.addEventListener("change", triggerSave);
        input.addEventListener("keydown", (ev) => {
            if (ev.key === "Escape") { resetEditor(); }
            if (ev.key === "Enter" && (!isJson || ev.ctrlKey || ev.metaKey)) {
                ev.preventDefault();
                return triggerSave();
            }
            return undefined;
        });
        saveBtn.addEventListener("click", triggerSave);
        revertBtn.addEventListener("click", resetEditor);

        wrap.append(input);
        if (rule.unit) { wrap.appendChild(el("span", "badge bg-secondary-lt text-secondary", rule.unit)); }
        wrap.append(saveBtn, revertBtn, statusIcon);
        return wrap;
    }

    function configureScalarInputAttributes(input, rule, isJson, isSecret = false) {
        if (isJson) {
            input.rows = 2;
            return;
        }
        if (isSecret) {
            input.type = "password";
            input.autocomplete = "new-password";
            input.setAttribute("autocomplete", "new-password");
            if (typeof rule.max_length === "number") { input.maxLength = rule.max_length; }
            return;
        }
        if (rule.input_type === "integer") {
            input.type = "number";
            input.step = "1";
            input.classList.add("settings-numeric-input");
            if (typeof rule.min === "number") { input.min = String(rule.min); }
            if (typeof rule.max === "number") { input.max = String(rule.max); }
        } else if (rule.input_type === "decimal") {
            input.type = "text";
            input.inputMode = "decimal";
            input.classList.add("settings-numeric-input");
        } else {
            input.type = rule.format === "email" ? "email" : "text";
        }
        if (typeof rule.max_length === "number") { input.maxLength = rule.max_length; }
    }

    function createActionIconBtn(variantCls, iconCls, label) {
        const btn = el("button", `btn btn-sm ${variantCls} settings-inline-action-btn`);
        btn.type = "button";
        btn.title = label;
        btn.setAttribute("aria-label", label);
        const ic = el("i", iconCls);
        ic.setAttribute("aria-hidden", "true");
        btn.appendChild(ic);
        return btn;
    }

    function setRowState(ui, state, errorMsg = "") {
        const { input, row, feedback, statusIcon } = ui;
        row?.classList.toggle("is-saving", state === "saving");
        if (input) { input.disabled = state === "saving" || input.dataset.locked === "1"; }
        if (statusIcon) {
            statusIcon.replaceChildren();
            if (state === "saving") {
                const sp = el("span", "spinner-border spinner-border-sm text-primary");
                sp.setAttribute("aria-hidden", "true");
                statusIcon.appendChild(sp);
            } else if (state === "saved") {
                const ok = el("i", "bi bi-check-circle-fill text-success");
                ok.setAttribute("aria-hidden", "true");
                statusIcon.appendChild(ok);
            }
        }
        if (state === "error") {
            input?.classList.add("is-invalid");
            if (feedback) {
                feedback.textContent = errorMsg;
                feedback.classList.remove("d-none");
            }
        } else {
            clearFieldError(input, feedback);
        }
    }

    function clearFieldError(input, feedback) {
        input?.classList.remove("is-invalid");
        if (feedback) {
            feedback.textContent = "";
            feedback.classList.add("d-none");
        }
    }

    globalThis.AmmonlySettingsRenderers = {
        resolveItemLabel,
        resolveItemDescription,
        resolveCategoryTitle,
        renderCategoryNav,
        createCategoryCard,
        setRowState,
    };
})();
