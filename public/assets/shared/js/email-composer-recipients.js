/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer-recipients.js
 * @description Recipient chip rendering, removal, and input binding for Ammonly Email Composer.
 */

(function (root) {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;

    function localEscapeHtml(value) {
        if (value === null || value === undefined) {
            return "";
        }
        return String(value)
            .replaceAll("&", "&amp;")
            .replaceAll("<", "&lt;")
            .replaceAll(">", "&gt;")
            .replaceAll('"', "&quot;")
            .replaceAll("'", "&#039;");
    }

    function escapeHtmlSafe(str) {
        return (globalThis.AmmonlyUtils?.escapeHtml || parser()?.escapeHtml || localEscapeHtml)(str);
    }

    function escapeCssAttrValue(val) {
        if (typeof globalThis.CSS?.escape === "function") {
            return globalThis.CSS.escape(val);
        }
        return String(val).replaceAll("\\", "\\\\").replaceAll('"', '\\"');
    }

    /**
     * Resolves parser sub-module safely.
     */
    function parser() {
        return root.AmmonlyEmailComposerRecipientsParser;
    }

    /**
     * Creates an interactive recipient tag chip DOM element.
     *
     * @param {Object} item Recipient item object.
     * @param {Function} onRemove Callback invoked when chip is deleted.
     * @return {HTMLElement} Chip DOM node.
     */
    function createRecipientChipElement(item, onRemove) {
        const chip = document.createElement("span");
        const typeMeta = parser()
            ? parser().resolveItemTypeDisplay(item.type || "contact")
            : { chipClass: "", avatarClass: "", badgeClass: "", typeLabel: __t("Contact") };

        chip.className = "webmail-recipient-chip" + (typeMeta.chipClass || "");
        chip.dataset.email = (item.email || "").toLowerCase();
        chip.dataset.formatted = item.formatted || item.email || "";
        chip.setAttribute("tabindex", "0");
        chip.setAttribute("role", "group");

        const displayName = item.name || item.email || "";
        const tooltipText = item.formatted || item.email || "";
        chip.setAttribute("aria-label", "Recipient: " + displayName);

        const initials = escapeHtmlSafe(parser() ? parser().getInitials(displayName) : "@");
        const labelEsc = escapeHtmlSafe(displayName);
        const titleEsc = escapeHtmlSafe(tooltipText);

        chip.innerHTML = '<span class="webmail-recipient-chip-avatar">' + initials + '</span>'
            + '<span class="webmail-recipient-chip-label" title="' + titleEsc + '">' + labelEsc + '</span>'
            + '<button type="button" class="webmail-recipient-chip-remove" '
            + '        aria-label="Remove recipient ' + labelEsc + '" title="Remove">'
            + '  <i class="bi bi-x" aria-hidden="true"></i>'
            + '</button>';

        const removeBtn = chip.querySelector(".webmail-recipient-chip-remove");
        if (removeBtn) {
            removeBtn.addEventListener("click", function (e) {
                e.preventDefault();
                e.stopPropagation();
                onRemove(chip);
            });
        }

        chip.addEventListener("keydown", function (e) {
            if (e.key === "Backspace" || e.key === "Delete") {
                e.preventDefault();
                e.stopPropagation();
                onRemove(chip);
            }
        });

        return chip;
    }

    function syncRecipientHiddenInput(wrapper, hiddenInput, typeaheadInput) {
        if (!wrapper || !hiddenInput) return;
        const chips = wrapper.querySelectorAll(".webmail-recipient-chip");
        const formattedList = [];
        chips.forEach(function (chip) {
            const fmt = chip.dataset.formatted || chip.dataset.email;
            if (fmt) formattedList.push(fmt);
        });
        hiddenInput.value = formattedList.join(", ");
        if (typeaheadInput) {
            const box = typeaheadInput.closest(".webmail-recipient-box");
            if (box && formattedList.length > 0) box.classList.remove("is-invalid");
        }
        const drawer = hiddenInput.closest(".webmail-compose-drawer")
            || hiddenInput.closest("#global-mail-compose-container")
            || document;
        parser()?.updateExternalRecipientWarning(drawer);
    }

    function addRecipientChip(wrapper, rawItem, hiddenInput, typeaheadInput) {
        if (!wrapper) return false;
        const parsedItem = parser() ? parser().parseRecipientToken(rawItem) : null;
        const item = typeof rawItem === "string" ? parsedItem : rawItem;
        if (!item?.email) return false;

        const email = item.email.toLowerCase();
        const existing = wrapper.querySelector(`.webmail-recipient-chip[data-email="${escapeCssAttrValue(email)}"]`);
        if (existing) {
            existing.classList.remove("is-duplicate-pulse");
            existing.getBoundingClientRect?.();
            existing.classList.add("is-duplicate-pulse");
            if (typeaheadInput) typeaheadInput.value = "";
            return false;
        }

        const chip = createRecipientChipElement(item, function (c) {
            removeRecipientChip(c, wrapper, hiddenInput, typeaheadInput);
        });
        wrapper.appendChild(chip);
        if (typeaheadInput) typeaheadInput.value = "";
        syncRecipientHiddenInput(wrapper, hiddenInput, typeaheadInput);
        return true;
    }

    function removeRecipientChip(chipEl, wrapper, hiddenInput, typeaheadInput) {
        if (!chipEl) return;
        chipEl.remove();
        syncRecipientHiddenInput(wrapper, hiddenInput, typeaheadInput);
        if (typeaheadInput) typeaheadInput.focus();
    }

    function appendRecipientsToPlainInput(targetEl, formattedList) {
        const p = parser();
        const current = targetEl.value.trim();
        const parts = (current && p) ? p.splitRecipientString(current) : [];
        formattedList.forEach(function (fmt) {
            const email = p ? p.extractEmailAddress(fmt) : "";
            const exists = parts.some(function (part) {
                return (p ? p.extractEmailAddress(part) : "") === email;
            });
            if (!exists) {
                parts.push(fmt);
            }
        });
        targetEl.value = parts.join(", ");
        targetEl.focus();
    }

    /**
     * Appends list of formatted email addresses to target input.
     *
     * @param {string} inputId ID of the target input element.
     * @param {Array<string>} formattedList Array of formatted email strings.
     */
    function appendMultipleRecipientsToInput(inputId, formattedList) {
        if (!inputId || !formattedList?.length) {
            return;
        }
        let targetEl = document.getElementById(inputId);
        if (targetEl?.dataset.hiddenTarget) {
            targetEl = document.getElementById(targetEl.dataset.hiddenTarget);
        }
        if (!targetEl) {
            return;
        }

        const baseId = targetEl.id;
        const wrapper = document.getElementById(baseId + "-chips-wrapper");
        const typeahead = document.getElementById(baseId + "-typeahead");

        if (wrapper) {
            formattedList.forEach(function (fmt) {
                addRecipientChip(wrapper, fmt, targetEl, typeahead);
            });
            typeahead?.focus();
            return;
        }
        appendRecipientsToPlainInput(targetEl, formattedList);
    }

    /**
     * Trims trailing punctuation like commas and semicolons.
     */
    function trimTrailingPunctuation(str) {
        let result = str.trim();
        while (result.endsWith(",") || result.endsWith(";")) {
            result = result.slice(0, -1).trim();
        }
        return result;
    }

    /**
     * Clears pending delete visual state from chip elements.
     */
    function clearPendingChips(wrapper) {
        const pending = wrapper.querySelectorAll(".is-pending-delete");
        pending.forEach(function (p) {
            p.classList.remove("is-pending-delete");
        });
    }

    /**
     * Handles backspace on empty typeahead input to mark or remove last chip.
     */
    function handleTypeaheadBackspace(wrapper, hiddenInput, typeahead) {
        const chips = wrapper.querySelectorAll(".webmail-recipient-chip");
        if (chips.length > 0) {
            const lastChip = chips[chips.length - 1];
            if (lastChip.classList.contains("is-pending-delete")) {
                removeRecipientChip(lastChip, wrapper, hiddenInput, typeahead);
            } else {
                lastChip.classList.add("is-pending-delete");
            }
        }
    }

    /**
     * Binds event listeners to a recipient box instance.
     */
    function bindRecipientBox(box, container) {
        if (box.dataset.chipsBound === "1") {
            return;
        }
        box.dataset.chipsBound = "1";

        const typeahead = box.querySelector(".webmail-recipient-typeahead");
        const wrapper = box.querySelector(".webmail-recipient-chips-list");
        if (!typeahead || !wrapper) {
            return;
        }

        const hiddenId = typeahead.dataset.hiddenTarget;
        const hiddenInput = hiddenId ? container.querySelector("#" + hiddenId) : null;

        if (hiddenInput?.value.trim() && parser()) {
            const initialTokens = parser().splitRecipientString(hiddenInput.value);
            initialTokens.forEach(function (token) {
                addRecipientChip(wrapper, token, hiddenInput, typeahead);
            });
        }

        box.addEventListener("click", function (e) {
            if (!e.target.closest(".webmail-recipient-chip") && !e.target.closest("button")) {
                typeahead.focus();
            }
        });

        typeahead.addEventListener("keydown", function (e) {
            const val = typeahead.value;
            if (e.key !== "Backspace") {
                clearPendingChips(wrapper);
            }

            if (e.key === "Backspace" && val.length === 0 && typeahead.selectionStart === 0) {
                handleTypeaheadBackspace(wrapper, hiddenInput, typeahead);
            } else if (e.key === "Enter" || e.key === "," || e.key === ";") {
                const cleanVal = trimTrailingPunctuation(val);
                if (cleanVal.length > 0) {
                    e.preventDefault();
                    addRecipientChip(wrapper, cleanVal, hiddenInput, typeahead);
                }
            }
        });

        typeahead.addEventListener("blur", function () {
            const cleanVal = trimTrailingPunctuation(typeahead.value);
            if (cleanVal.length > 0 && cleanVal.includes("@")) {
                addRecipientChip(wrapper, cleanVal, hiddenInput, typeahead);
            }
        });

        typeahead.addEventListener("paste", function (e) {
            const text = (e.clipboardData || root.clipboardData)?.getData("text") || "";
            if ((text.includes(",") || text.includes(";") || text.includes("\n") || text.includes("<")) && parser()) {
                e.preventDefault();
                const tokens = parser().splitRecipientString(text);
                tokens.forEach(function (t) {
                    addRecipientChip(wrapper, t, hiddenInput, typeahead);
                });
            }
        });
    }

    /**
     * Initializes recipient chip containers and binds input, keydown, and paste listeners.
     *
     * @param {HTMLElement} container Drawer wrapper container.
     */
    function initRecipientChips(container) {
        const boxes = container.querySelectorAll(".webmail-recipient-box");
        boxes.forEach(function (box) {
            bindRecipientBox(box, container);
        });
    }

    root.AmmonlyEmailComposerRecipients = {
        escapeHtml: escapeHtmlSafe,
        getInitials: function (name) { return parser() ? parser().getInitials(name) : "@"; },
        extractEmailAddress: function (raw) { return parser() ? parser().extractEmailAddress(raw) : raw; },
        splitRecipientString: function (str) { return parser() ? parser().splitRecipientString(str) : []; },
        parseRecipientToken: function (raw) { return parser() ? parser().parseRecipientToken(raw) : null; },
        fetchOrganizationDomains: function () {
            return parser() ? parser().fetchOrganizationDomains() : Promise.resolve([]);
        },
        updateExternalRecipientWarning: function (c) {
            parser()?.updateExternalRecipientWarning(c);
        },
        resolveItemTypeDisplay: function (t) {
            return parser() ? parser().resolveItemTypeDisplay(t) : {};
        },
        createRecipientChipElement,
        syncRecipientHiddenInput,
        addRecipientChip,
        removeRecipientChip,
        appendMultipleRecipientsToInput,
        trimTrailingPunctuation,
        clearPendingChips,
        handleTypeaheadBackspace,
        bindRecipientBox,
        initRecipientChips,
    };
})(globalThis);
