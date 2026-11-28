/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/modules/comments/comments-autocomplete.js
 * @description Autocomplete controller for @mentions and #records in comments timeline.
 */
(function () {
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const Editor = () => globalThis.AmmonlyCommentsEditor;
    const Caret = () => globalThis.AmmonlyCommentsCaret;
    /**
     * Initializes debounced autocomplete controller for @mentions and #records.
     * @param {HTMLTextAreaElement} textarea
     * @param {HTMLElement|null} dropdown
     * @returns {{
     *   checkCursorToken: function(): void,
     *   handleKeydown: function(KeyboardEvent): boolean,
     *   openTrigger: function(string): void,
     *   close: function(): void
     * }}
     */
    function initAutocomplete(textarea, dropdown) {
        if (!textarea || !dropdown) {
            return {
                checkCursorToken: function () {},
                handleKeydown: function () { return false; },
                openTrigger: function () {},
                close: function () {}
            };
        }
        let isOpen = false;
        let activeType = "mention";
        let activeQuery = "";
        let tokenStartIndex = 0;
        let tokenEndIndex = 0;
        let items = [];
        let selectedIndex = 0;
        let debounceTimer = null;
        let abortController = null;
        function close() {
            if (debounceTimer) {
                clearTimeout(debounceTimer);
                debounceTimer = null;
            }
            if (abortController) {
                abortController.abort();
                abortController = null;
            }
            isOpen = false;
            items = [];
            selectedIndex = 0;
            dropdown.innerHTML = "";
            dropdown.classList.add("d-none");
        }
        function updatePosition() {
            if (!isOpen || !textarea || !dropdown) return;
            const form = textarea.closest(".comments-composer-form");
            if (!form) return;
            const caret = Caret()?.getCaretCoordinates
                ? Caret().getCaretCoordinates(textarea, tokenStartIndex)
                : { top: 0, left: 0, lineHeight: 20 };
            const formRect = form.getBoundingClientRect();
            const textareaRect = textarea.getBoundingClientRect();
            const textareaOffsetX = textareaRect.left - formRect.left;
            const textareaOffsetY = textareaRect.top - formRect.top;
            const caretVisualY = caret.top - textarea.scrollTop;
            const caretVisualX = caret.left - textarea.scrollLeft;
            const dropdownWidth = 360;
            const formWidth = formRect.width;
            let targetLeft = textareaOffsetX + caretVisualX;
            if (targetLeft + dropdownWidth > formWidth - 12) {
                targetLeft = Math.max(12, formWidth - dropdownWidth - 12);
            }
            if (targetLeft < 12) targetLeft = 12;
            const targetTop = textareaOffsetY + caretVisualY + caret.lineHeight + 6;
            dropdown.style.left = Math.round(targetLeft) + "px";
            dropdown.style.top = Math.round(targetTop) + "px";
        }

        function checkCursorToken() {
            const pos = textarea.selectionStart;
            const val = textarea.value;
            const textBefore = val.substring(0, pos);
            const match = /(?:^|\s)([@#])([^\s@#]*)$/.exec(textBefore);
            if (!match) {
                close();
                return;
            }

            const trigger = match[1];
            const query = match[2] || "";
            tokenStartIndex = pos - query.length - 1;
            tokenEndIndex = pos;
            activeType = trigger === "@" ? "mention" : "record";
            activeQuery = query;

            scheduleFetch(activeType, activeQuery);
        }

        function scheduleFetch(type, query) {
            if (debounceTimer) clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function () {
                executeFetch(type, query);
            }, 220);
        }

        async function executeFetch(type, query) {
            if (abortController) abortController.abort();
            abortController = new AbortController();

            renderLoading(type);

            try {
                let url = "/htmx/comments/autocomplete?type="
                    + encodeURIComponent(type)
                    + "&q=" + encodeURIComponent(query);

                let response = await fetch(url, {
                    signal: abortController.signal,
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest"
                    },
                    credentials: "same-origin"
                });

                if (!response.ok) {
                    const fallbackUrl = "/api/v1/comments/autocomplete?type="
                        + encodeURIComponent(type)
                        + "&q=" + encodeURIComponent(query);
                    response = await fetch(fallbackUrl, {
                        signal: abortController.signal,
                        headers: { Accept: "application/json" },
                        credentials: "same-origin"
                    });
                }

                if (!response.ok) throw new Error("HTTP " + response.status);

                const json = await response.json();
                const data = Array.isArray(json?.data) ? json.data : [];
                renderResults(type, data);
            } catch (err) {
                if (err.name === "AbortError") return;
                renderError(type);
            }
        }

        const safeEsc = (val) => (Editor()?.escapeHtml || globalThis.AmmonlyUtils?.escapeHtml)?.(val)
            ?? String(val ?? "").replaceAll("&", "&amp;").replaceAll("<", "&lt;")
                .replaceAll(">", "&gt;").replaceAll('"', "&quot;").replaceAll("'", "&#039;");
        const safeIconClass = (raw) => (/^[a-zA-Z0-9 _-]+$/.test(String(raw || "").trim())
            ? String(raw).trim() : "bi bi-file-earmark-text");

        function renderLoading(type) {
            isOpen = true;
            dropdown.classList.remove("d-none");
            const isMention = type === "mention";
            const icon = isMention ? "bi-people-fill text-primary" : "bi-hash text-info";
            const title = isMention ? __t("Users") : __t("System records");
            const badge = isMention ? "@mention" : "#link";

            dropdown.innerHTML = '<div class="comments-autocomplete-header">'
                + '<span class="comments-autocomplete-header-title">'
                + '<i class="bi ' + icon + '"></i> ' + safeEsc(title) + '</span>'
                + '<span class="comments-autocomplete-header-badge">' + safeEsc(badge) + '</span>'
                + '</div>'
                + '<div class="comments-autocomplete-loading">'
                + '<div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>'
                + safeEsc(__t("Searching...")) + '</div>';

            updatePosition();
        }

        function renderResults(type, data) {
            items = data;
            selectedIndex = 0;
            const isMention = type === "mention";
            const icon = isMention ? "bi-people-fill text-primary" : "bi-hash text-info";
            const title = isMention ? __t("Team members") : __t("System records");
            const badge = isMention ? "@mention" : "#link";

            if (items.length === 0) {
                let emptyMsg = isMention ? __t("No matching users") : __t("No matching records");
                if (!isMention && activeQuery === "") {
                    emptyMsg = __t("Enter record name or ID after #...");
                }
                dropdown.innerHTML = '<div class="comments-autocomplete-header">'
                    + '<span class="comments-autocomplete-header-title">'
                    + '<i class="bi ' + icon + '"></i> ' + safeEsc(title) + '</span>'
                    + '<span class="comments-autocomplete-header-badge">' + safeEsc(badge) + '</span>'
                    + '</div>'
                    + '<div class="comments-autocomplete-empty">'
                    + safeEsc(emptyMsg) + '</div>';
                isOpen = true;
                dropdown.classList.remove("d-none");
                updatePosition();
                return;
            }

            let html = '<div class="comments-autocomplete-header">'
                + '<span class="comments-autocomplete-header-title">'
                + '<i class="bi ' + icon + '"></i> ' + safeEsc(title) + '</span>'
                + '<span class="comments-autocomplete-header-badge">' + safeEsc(badge) + '</span>'
                + '</div><ul class="comments-autocomplete-list" role="listbox">';

            items.forEach(function (item, idx) {
                const isSel = idx === 0 ? " is-selected" : "";
                if (isMention) {
                    const initials = safeEsc(item.initials || "U");
                    const name = safeEsc(item.name || item.username);
                    const sub = safeEsc(item.email ? item.email : item.tag);
                    const tag = safeEsc(item.tag);
                    html += '<li class="comments-autocomplete-item' + isSel + '" data-index="' + idx
                        + '" role="option">'
                        + '<span class="comments-autocomplete-avatar">' + initials + '</span>'
                        + '<div class="comments-autocomplete-info">'
                        + '<span class="comments-autocomplete-name">' + name + '</span>'
                        + '<span class="comments-autocomplete-sub">' + sub + '</span>'
                        + '</div>'
                        + '<span class="comments-autocomplete-tag">' + tag + '</span></li>';
                } else {
                    const iconClass = safeIconClass(item.icon_class);
                    const titleText = safeEsc(item.title || "Record");
                    const moduleLabel = safeEsc(item.module_label || item.module_name || "");
                    const tag = safeEsc(item.tag);
                    html += '<li class="comments-autocomplete-item' + isSel + '" data-index="' + idx
                        + '" role="option">'
                        + '<span class="comments-autocomplete-record-icon"><i class="' + iconClass + '"></i></span>'
                        + '<div class="comments-autocomplete-info">'
                        + '<span class="comments-autocomplete-name">' + titleText + '</span>'
                        + '<span class="comments-autocomplete-sub">' + moduleLabel + '</span>'
                        + '</div>'
                        + '<span class="comments-autocomplete-tag">' + tag + '</span></li>';
                }
            });

            html += '</ul><div class="comments-autocomplete-footer">'
                + '<span><kbd>↑</kbd><kbd>↓</kbd> ' + safeEsc(__t("navigate")) + '</span>'
                + '<span><kbd>↵</kbd> ' + safeEsc(__t("select")) + '</span>'
                + '<span><kbd>esc</kbd> ' + safeEsc(__t("cancel")) + '</span></div>';

            dropdown.innerHTML = html;
            isOpen = true;
            dropdown.classList.remove("d-none");
            updatePosition();

            dropdown.querySelectorAll(".comments-autocomplete-item").forEach(function (el) {
                el.addEventListener("mouseenter", function (e) {
                    const idx = Number.parseInt(e.currentTarget.dataset.index, 10);
                    setSelectedIndex(idx);
                });
                el.addEventListener("mousedown", function (e) {
                    e.preventDefault();
                    const idx = Number.parseInt(e.currentTarget.dataset.index, 10);
                    selectItem(idx);
                });
            });
        }

        function renderError(type) {
            const isMention = type === "mention";
            const icon = isMention ? "bi-people-fill text-primary" : "bi-hash text-info";
            const title = isMention ? __t("Users") : __t("System records");
            dropdown.innerHTML = '<div class="comments-autocomplete-header">'
                + '<span class="comments-autocomplete-header-title">'
                + '<i class="bi ' + icon + '"></i> ' + safeEsc(title) + '</span></div>'
                + '<div class="comments-autocomplete-empty text-danger">'
                + safeEsc(__t("Error while fetching suggestions.")) + '</div>';
            isOpen = true;
            dropdown.classList.remove("d-none");
            updatePosition();
        }

        function setSelectedIndex(idx) {
            if (items.length === 0) return;
            selectedIndex = Math.max(0, Math.min(idx, items.length - 1));
            const listItems = dropdown.querySelectorAll(".comments-autocomplete-item");
            listItems.forEach(function (el, i) {
                const isCurrent = i === selectedIndex;
                el.classList.toggle("is-selected", isCurrent);
                if (isCurrent) el.scrollIntoView({ block: "nearest" });
            });
        }

        function selectItem(idx) {
            const item = items[idx];
            if (!item) {
                close();
                return;
            }

            const tag = item.tag || "";
            const val = textarea.value;
            const replacement = tag + " ";
            const before = val.substring(0, tokenStartIndex);
            const after = val.substring(tokenEndIndex);

            textarea.value = before + replacement + after;
            const newPos = before.length + replacement.length;
            textarea.setSelectionRange(newPos, newPos);
            textarea.focus();
            Editor()?.autoResizeTextarea?.(textarea);

            textarea.dispatchEvent(new Event("input", { bubbles: true }));
            close();
        }

        function handleKeydown(e) {
            if (!isOpen) return false;

            if (e.key === "ArrowDown") {
                e.preventDefault();
                e.stopPropagation();
                setSelectedIndex((selectedIndex + 1) % items.length);
                return true;
            }

            if (e.key === "ArrowUp") {
                e.preventDefault();
                e.stopPropagation();
                setSelectedIndex((selectedIndex - 1 + items.length) % items.length);
                return true;
            }

            if ((e.key === "Enter" || e.key === "Tab") && !e.ctrlKey && !e.metaKey) {
                if (items.length > 0 && selectedIndex >= 0 && selectedIndex < items.length) {
                    e.preventDefault();
                    e.stopPropagation();
                    selectItem(selectedIndex);
                    return true;
                }
            }

            if (e.key === "Escape") {
                e.preventDefault();
                e.stopPropagation();
                close();
                return true;
            }

            return false;
        }

        function openTrigger(triggerChar) {
            const pos = textarea.selectionStart;
            const val = textarea.value;
            const needsPrefixSpace = pos > 0 && !/\s$/.test(val.substring(0, pos));
            const insertion = (needsPrefixSpace ? " " : "") + triggerChar;
            Editor()?.insertAtCursor?.(textarea, insertion);
            textarea.focus();
            checkCursorToken();
        }

        textarea.addEventListener("blur", function () {
            setTimeout(function () {
                const active = document.activeElement;
                if (active && (dropdown.contains(active) || textarea.closest("form")?.contains(active))) {
                    return;
                }
                close();
            }, 250);
        });

        textarea.addEventListener("scroll", updatePosition);
        globalThis.addEventListener("resize", updatePosition);

        document.addEventListener("click", function (e) {
            if (isOpen && !dropdown.contains(e.target) && e.target !== textarea) {
                close();
            }
        });

        return {
            checkCursorToken,
            handleKeydown,
            openTrigger,
            close
        };
    }

    globalThis.AmmonlyCommentsAutocomplete = {
        initAutocomplete
    };
})();
