/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/email-composer-window.js
 * @description Window state, drag, popout, and maximize controller for Ammonly Email Composer.
 */

(function (root) {
    "use strict";

    function clearDomNode(n) {
        if (!n) return;
        if (globalThis.AmmonlyDom?.clear) globalThis.AmmonlyDom.clear(n);
        else if (n.replaceChildren) n.replaceChildren();
        else n.textContent = "";
    }
    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    /**
     * Resolves the primary DOM container for the compose drawer.
     *
     * @return {HTMLElement} Container element.
     */
    function resolveComposeContainer() {
        let container = document.getElementById("global-mail-compose-container")
            || document.getElementById("webmail-compose-container");
        if (!container) {
            container = document.createElement("div");
            container.id = "global-mail-compose-container";
            document.body.appendChild(container);
        }
        return container;
    }

    /**
     * Resets popout state if drawer is currently floating.
     *
     * @param {HTMLElement} drawer Drawer element.
     */
    function resetPopoutState(drawer) {
        if (!drawer.classList.contains("is-popout")) {
            return;
        }
        drawer.classList.remove("is-popout");
        const popBtn = document.getElementById("btn-compose-popout");
        if (popBtn) {
            const popIcon = popBtn.querySelector("i");
            if (popIcon) {
                popIcon.className = "bi bi-window fs-4";
            }
            popBtn.setAttribute("title", __t("Floating window mode"));
            popBtn.setAttribute("aria-label", __t("Floating window mode"));
        }
    }

    /**
     * Resets maximized state if drawer is currently fullscreen.
     *
     * @param {HTMLElement} drawer Drawer element.
     */
    function resetMaximizeState(drawer) {
        if (!drawer.classList.contains("is-maximized")) {
            return;
        }
        drawer.classList.remove("is-maximized");
        const maxBtn = document.getElementById("btn-compose-maximize");
        if (maxBtn) {
            const maxIcon = maxBtn.querySelector("i");
            if (maxIcon) {
                maxIcon.className = "bi bi-arrows-angle-expand fs-4";
            }
            maxBtn.setAttribute("title", __t("Expand to fullscreen"));
            maxBtn.setAttribute("aria-label", __t("Expand to fullscreen"));
        }
    }

    /**
     * Clears floating positional styles and dragging classes.
     *
     * @param {HTMLElement} drawer Drawer element.
     */
    function resetDrawerPosition(drawer) {
        drawer.classList.remove("is-moved", "is-dragging");
        drawer.style.left = "";
        drawer.style.top = "";
        drawer.style.right = "";
        drawer.style.bottom = "";
    }

    function resetCenteredModalState(drawer) {
        if (!drawer.classList.contains("is-centered-modal")) return;
        drawer.classList.remove("is-centered-modal");
        document.querySelector(".webmail-compose-modal-backdrop")?.remove();
    }

    /**
     * Closes the active compose drawer.
     */
    function closeMailComposer() {
        const container = resolveComposeContainer();
        const drawer = document.getElementById("webmail-compose-drawer");
        if (drawer) {
            drawer.classList.remove(
                "show",
                "is-maximized",
                "is-popout",
                "is-centered-modal",
                "is-moved",
                "is-dragging"
            );
            drawer.style.left = "";
            drawer.style.top = "";
            drawer.style.right = "";
            drawer.style.bottom = "";
        }
        clearDomNode(container);
    }

    /**
     * Toggles fullscreen maximize mode for the compose drawer with mutual exclusion.
     */
    function toggleComposeMaximize() {
        const drawer = document.getElementById("webmail-compose-drawer");
        if (!drawer) {
            return;
        }

        resetCenteredModalState(drawer);
        resetPopoutState(drawer);
        resetDrawerPosition(drawer);

        const isMax = drawer.classList.toggle("is-maximized");
        const maxBtn = document.getElementById("btn-compose-maximize");
        if (maxBtn) {
            const icon = maxBtn.querySelector("i");
            if (icon) {
                icon.className = isMax
                    ? "bi bi-arrows-angle-contract fs-4"
                    : "bi bi-arrows-angle-expand fs-4";
            }
            maxBtn.setAttribute("title", isMax ? __t("Restore default size") : __t("Expand to fullscreen"));
            maxBtn.setAttribute("aria-label", isMax ? __t("Restore default size") : __t("Expand to fullscreen"));
        }
    }

    /**
     * Toggles floating popout window mode for the compose drawer with mutual exclusion.
     */
    function toggleComposePopout() {
        const drawer = document.getElementById("webmail-compose-drawer");
        if (!drawer) {
            return;
        }

        resetCenteredModalState(drawer);
        resetMaximizeState(drawer);
        resetDrawerPosition(drawer);

        const isPop = drawer.classList.toggle("is-popout");
        const popBtn = document.getElementById("btn-compose-popout");
        if (popBtn) {
            const icon = popBtn.querySelector("i");
            if (icon) {
                icon.className = isPop
                    ? "bi bi-layout-sidebar-reverse fs-4"
                    : "bi bi-window fs-4";
            }
            popBtn.setAttribute("title", isPop ? __t("Dock to right side") : __t("Floating window mode"));
            popBtn.setAttribute("aria-label", isPop ? __t("Dock to right side") : __t("Floating window mode"));
        }
    }

    /**
     * Initializes draggable movement behavior for the floating compose window.
     */
    function initDraggableComposer() {
        let isDragging = false;
        let startX = 0;
        let startY = 0;
        let startLeft = 0;
        let startTop = 0;
        let activeDrawer = null;

        document.addEventListener("mousedown", function (e) {
            if (e.button !== 0) {
                return;
            }

            const handle = e.target.closest("#webmail-compose-drag-handle, .webmail-compose-header");
            if (!handle) {
                return;
            }

            if (e.target.closest("button, a, input, select, textarea, [role='button']")) {
                return;
            }

            const drawer = handle.closest("#webmail-compose-drawer");
            if (!drawer?.classList.contains("is-popout") || drawer.classList.contains("is-maximized")) {
                return;
            }

            isDragging = true;
            activeDrawer = drawer;
            startX = e.clientX;
            startY = e.clientY;

            const rect = drawer.getBoundingClientRect();
            startLeft = rect.left;
            startTop = rect.top;

            drawer.style.left = startLeft + "px";
            drawer.style.top = startTop + "px";
            drawer.style.right = "auto";
            drawer.style.bottom = "auto";
            drawer.classList.add("is-moved", "is-dragging");
            document.body.classList.add("is-dragging-compose");

            e.preventDefault();
        });

        document.addEventListener("mousemove", function (e) {
            if (!isDragging || !activeDrawer) {
                return;
            }

            const deltaX = e.clientX - startX;
            const deltaY = e.clientY - startY;

            const drawerWidth = activeDrawer.offsetWidth;
            const maxLeft = Math.max(0, globalThis.innerWidth - drawerWidth);
            const maxTop = Math.max(0, globalThis.innerHeight - 50);

            const newLeft = Math.max(0, Math.min(maxLeft, startLeft + deltaX));
            const newTop = Math.max(0, Math.min(maxTop, startTop + deltaY));

            activeDrawer.style.left = newLeft + "px";
            activeDrawer.style.top = newTop + "px";
        });

        function stopDrag() {
            if (isDragging && activeDrawer) {
                activeDrawer.classList.remove("is-dragging");
                document.body.classList.remove("is-dragging-compose");
            }
            isDragging = false;
            activeDrawer = null;
        }

        document.addEventListener("mouseup", stopDrag);
    }

    /**
     * Handles preloaded attachment chip removal.
     *
     * @param {HTMLElement} target Target element.
     * @return {boolean} True if handled.
     */
    function handleRemovePreloadedChip(target) {
        const removeChipBtn = target.closest("[data-action='remove-preloaded-chip']");
        if (!removeChipBtn) {
            return false;
        }
        const chip = removeChipBtn.closest(".js-preloaded-att-chip");
        if (chip) {
            chip.remove();
            const list = document.getElementById("compose-attachments-list");
            const countEl = document.getElementById("compose-att-count");
            const shelf = document.getElementById("compose-attachments-shelf");
            const chips = list ? list.querySelectorAll(".badge") : [];
            if (countEl) {
                countEl.textContent = String(chips.length);
            }
            if (shelf && chips.length === 0) {
                shelf.classList.add("d-none");
            }
        }
        return true;
    }

    /**
     * Handles window action buttons: maximize, popout, close.
     *
     * @param {HTMLElement} target Target element.
     * @param {MouseEvent} event Click event.
     * @return {boolean} True if action matched.
     */
    function handleWindowStateAction(target, event) {
        const maxBtn = target.closest("#btn-compose-maximize");
        if (maxBtn) {
            event.stopImmediatePropagation();
            toggleComposeMaximize();
            return true;
        }

        const popoutBtn = target.closest("#btn-compose-popout");
        if (popoutBtn) {
            event.stopImmediatePropagation();
            toggleComposePopout();
            return true;
        }

        const closeBtn = target.closest("[data-action='close-compose']");
        if (closeBtn) {
            closeMailComposer();
            return true;
        }

        return false;
    }

    /**
     * Handles composer form submission and file upload buttons.
     *
     * @param {HTMLElement} target Target element.
     * @return {boolean} True if action matched.
     */
    function handleComposerFormAction(target) {
        const submitAction = target.closest("[data-action='submit-compose']");
        if (submitAction) {
            const submitBtn = document.getElementById("webmail-compose-submit-btn");
            submitBtn?.click();
            return true;
        }

        const uploadBtn = target.closest("[data-action='trigger-file-upload']");
        if (uploadBtn) {
            const fileInput = document.getElementById("compose-file-input");
            fileInput?.click();
            return true;
        }

        return false;
    }

    /**
     * Handles composer UI button actions (maximize, popout, close, formatting).
     *
     * @param {MouseEvent} event Click event.
     */
    function handleComposerUiActions(event) {
        const target = event.target;
        if (!target) {
            return;
        }

        if (handleWindowStateAction(target, event)
            || handleComposerFormAction(target)
            || handleRemovePreloadedChip(target)) {
            event.preventDefault();
        }
    }

    root.AmmonlyEmailComposerWindow = {
        resolveComposeContainer,
        closeMailComposer,
        resetPopoutState,
        resetMaximizeState,
        resetDrawerPosition,
        toggleComposeMaximize,
        toggleComposePopout,
        initDraggableComposer,
        handleComposerUiActions,
        handleRemovePreloadedChip,
    };
})(globalThis);
