/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file engine-autofill.js
 * @description Automatic field mapping, relation autofill, and Star Rating component handler.
 * @module Engine/Form/Autofill
 */
"use strict";

(function () {
    /**
     * Updates star icons display, badges, labels, and ARIA attributes according to rating value.
     *
     * @param {HTMLElement} container Star rating widget container.
     * @param {string|number} val Rating value.
     */
    function updateStarDisplay(container, val) {
        const numericVal = Number.parseInt(String(val), 10) || 0;
        const stars = container.querySelectorAll(".star-rating__star");
        const clearBtn = container.querySelector(".star-rating__clear");
        const scoreBadge = container.querySelector(".star-rating__score-badge");
        const textLabel = container.querySelector(".star-rating__text");

        stars.forEach((btn) => {
            const rating = Number.parseInt(btn.dataset.rating || "0", 10) || 0;
            const icon = btn.querySelector("i");
            const isActive = rating <= numericVal && numericVal > 0;

            if (isActive) {
                btn.classList.add("text-warning", "star-rating__star--active");
                btn.classList.remove("text-muted", "opacity-50");
                if (icon) {
                    icon.className = "bi bi-star-fill fs-4";
                }
            } else {
                btn.classList.remove("text-warning", "star-rating__star--active");
                btn.classList.add("text-muted", "opacity-50");
                if (icon) {
                    icon.className = "bi bi-star fs-4";
                }
            }

            btn.setAttribute("aria-checked", rating === numericVal ? "true" : "false");
            const targetFocus = numericVal > 0 ? numericVal : 1;
            btn.setAttribute("tabindex", rating === targetFocus ? "0" : "-1");
        });

        if (scoreBadge) {
            if (numericVal > 0) {
                scoreBadge.textContent = numericVal + " / 5";
                scoreBadge.classList.remove("d-none");
            } else {
                scoreBadge.classList.add("d-none");
            }
        }

        if (textLabel) {
            const labelKey = "label" + numericVal;
            const labelText = numericVal > 0 ? (textLabel.dataset[labelKey] || "") : "";
            textLabel.textContent = labelText;
        }

        if (clearBtn && !container.classList.contains("star-rating--readonly")) {
            if (numericVal > 0) {
                clearBtn.classList.remove("d-none");
            } else {
                clearBtn.classList.add("d-none");
            }
        }
    }

    /**
     * Applies value selection and triggers animations and form events.
     *
     * @param {HTMLElement} container Star rating widget container.
     * @param {HTMLInputElement|null} hiddenInput Form hidden input.
     * @param {number|string} rating Selected rating.
     * @param {HTMLElement|null} [clickedBtn] Star button that triggered selection.
     */
    function setRatingValue(container, hiddenInput, rating, clickedBtn) {
        const ratingStr = Number(rating) > 0 ? String(rating) : "";
        if (hiddenInput) {
            hiddenInput.value = ratingStr;
            hiddenInput.dispatchEvent(new Event("input", { bubbles: true }));
            hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
        }

        if (clickedBtn) {
            clickedBtn.classList.remove("star-rating__star--pop");
            clickedBtn.getBoundingClientRect();
            clickedBtn.classList.add("star-rating__star--pop");
            setTimeout(() => {
                clickedBtn.classList.remove("star-rating__star--pop");
            }, 350);
        }

        updateStarDisplay(container, ratingStr);
    }

    /**
     * Binds keyboard navigation and ARIA roving focus for star buttons.
     *
     * @param {HTMLElement} container Star rating widget wrapper.
     * @param {HTMLInputElement|null} hiddenInput Hidden input element.
     */
    function bindKeyboardNav(container, hiddenInput) {
        container.addEventListener("keydown", (e) => {
            if (container.classList.contains("star-rating--readonly")) {
                return;
            }

            const current = Number.parseInt(hiddenInput?.value || "0", 10) || 0;
            let next = null;

            if (e.key === "ArrowRight" || e.key === "ArrowUp") {
                e.preventDefault();
                next = Math.min(5, current + 1);
            } else if (e.key === "ArrowLeft" || e.key === "ArrowDown") {
                e.preventDefault();
                next = Math.max(1, current > 0 ? current - 1 : 1);
            } else if (e.key === "Home") {
                e.preventDefault();
                next = 1;
            } else if (e.key === "End") {
                e.preventDefault();
                next = 5;
            } else if (e.key === "Delete" || e.key === "Backspace") {
                e.preventDefault();
                next = 0;
            }

            if (next !== null) {
                const targetBtn = container.querySelector(
                    `.star-rating__star[data-rating="${next > 0 ? next : 1}"]`
                );
                setRatingValue(container, hiddenInput, next, targetBtn);
                targetBtn?.focus();
            }
        });
    }

    /**
     * Binds events for a single star rating container.
     *
     * @param {HTMLElement} container Star rating widget wrapper.
     */
    function bindStarContainer(container) {
        if (container.dataset.initialized === "true") {
            return;
        }
        container.dataset.initialized = "true";

        const hiddenInput = container.querySelector("input[type=\"hidden\"]");
        const stars = container.querySelectorAll(".star-rating__star");
        const clearBtn = container.querySelector(".star-rating__clear");

        stars.forEach((btn) => {
            btn.addEventListener("click", (e) => {
                e.preventDefault();
                if (btn.disabled || container.classList.contains("star-rating--readonly")) {
                    return;
                }
                const rating = btn.dataset.rating || "";
                setRatingValue(container, hiddenInput, rating, btn);
            });

            btn.addEventListener("mouseenter", () => {
                if (!btn.disabled && !container.classList.contains("star-rating--readonly")) {
                    updateStarDisplay(container, btn.dataset.rating || "0");
                }
            });
        });

        container.addEventListener("mouseleave", () => {
            if (!container.classList.contains("star-rating--readonly")) {
                updateStarDisplay(container, hiddenInput?.value || "0");
            }
        });

        if (clearBtn) {
            clearBtn.addEventListener("click", (e) => {
                e.preventDefault();
                setRatingValue(container, hiddenInput, 0, null);
                const firstStar = container.querySelector(".star-rating__star");
                firstStar?.focus();
            });
        }

        bindKeyboardNav(container, hiddenInput);
    }

    /**
     * Initializes Star Rating interactive controls.
     *
     * @param {HTMLElement|Document} root Root DOM element to search for star rating widgets.
     */
    function initStarRating(root) {
        const containers = (root || document).querySelectorAll(".star-rating");
        containers.forEach(bindStarContainer);
    }

    /**
     * Applies highlight effect on modified input element.
     *
     * @param {HTMLElement} input Target input element.
     */
    function highlightAutofillInput(input) {
        input.classList.add("bg-warning-subtle");
        setTimeout(() => {
            input.classList.remove("bg-warning-subtle");
        }, 1500);
    }

    /**
     * Applies autofilled contract data to form inputs.
     *
     * @param {HTMLFormElement} form Parent form element.
     * @param {object} data Record data returned from API.
     */
    function applyAutofillFields(form, data) {
        const autofillFields = [
            "sla_level",
            "support_hours",
            "response_time_p1",
            "resolution_time_p1",
            "response_time_std",
            "resolution_time_std",
        ];

        autofillFields.forEach((fieldKey) => {
            if (data[fieldKey] !== undefined && data[fieldKey] !== null) {
                const input = form.querySelector("[name=\"" + fieldKey + "\"]");
                if (input && input.value !== String(data[fieldKey])) {
                    input.value = data[fieldKey];
                    input.dispatchEvent(new Event("change", { bubbles: true }));
                    highlightAutofillInput(input);
                }
            }
        });
    }

    /**
     * Handles contract change event to fetch and populate contract fields.
     *
     * @param {HTMLSelectElement} contractSelect Contract select dropdown.
     * @param {HTMLFormElement} form Target form element.
     */
    async function handleContractChange(contractSelect, form) {
        const contractId = Number.parseInt(contractSelect.value, 10);
        if (!contractId || Number.isNaN(contractId)) {
            return;
        }

        try {
            const rawUrl = "/api/v1/engine/contracts/" + encodeURIComponent(contractId);
            const url = globalThis.AmmonlyUtils?.prefixPath ? globalThis.AmmonlyUtils.prefixPath(rawUrl) : rawUrl;
            const res = await globalThis.AmmonlyApiClient.raw(url, {
                headers: {
                    "Accept": "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            });

            if (!res.ok) {
                return;
            }

            const json = await res.json();
            const data = json.data || json;
            applyAutofillFields(form, data);
        } catch (err) {
            console.warn("Relation autofill failed:", err);
        }
    }

    /**
     * Initializes Automatic Field Mapping on relation select change.
     *
     * @param {HTMLElement|Document} root Root DOM element.
     */
    function initRelationAutofill(root) {
        const form = (root || document).querySelector("form[data-engine-form]");
        if (!form) {
            return;
        }

        const contractSelect = form.querySelector("[name=\"contract_id\"]");
        if (contractSelect && contractSelect.dataset.autofillBound !== "true") {
            contractSelect.dataset.autofillBound = "true";
            contractSelect.addEventListener("change", () => {
                handleContractChange(contractSelect, form);
            });
        }
    }

    function initAll() {
        initStarRating(document);
        initRelationAutofill(document);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initAll);
    } else {
        initAll();
    }

    // HTMX after-swap listener
    document.addEventListener("htmx:afterSwap", function (event) {
        if (event.detail?.target) {
            initStarRating(event.detail.target);
            initRelationAutofill(event.detail.target);
        }
    });

    globalThis.EngineAutofill = {
        initStarRating: initStarRating,
        initRelationAutofill: initRelationAutofill,
    };
})();
