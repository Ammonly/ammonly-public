/** @license For full copyright and license information, please see the LICENSE.md file. */

"use strict";

/**
 * @file public/assets/shared/js/ammonly-tour.js
 * @description Accessible interactive onboarding tour manager powered by driver.js 1.14+
 *   with HTMX DOM-swap resilience, interactive popup allowlists, and action-driven steps.
 * @package Ammonly\Assets\Shared
 */

(function (root) {
    "use strict";

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const STORAGE_KEY_ONBOARDING = "ammonly_tour_completed";
    const DEFAULT_ALLOWED_ELEMENTS = [
        ".ts-dropdown",
        ".treeselect-list",
        ".dropdown-menu.show",
        ".modal.show",
        ".offcanvas.show",
    ];

    let activeDriver = null;

    function resolveDriverFactory() {
        if (typeof globalThis.driver?.js?.driver === "function") {
            return globalThis.driver.js.driver;
        }
        if (typeof globalThis.driver?.driver === "function") {
            return globalThis.driver.driver;
        }
        return null;
    }

    function isTourCompleted(tourName) {
        try {
            if (globalThis.AmmonlyPreferenceManager) {
                return globalThis.AmmonlyPreferenceManager.get("tour_" + tourName, { module: "system" }) === "1";
            }
            return globalThis.localStorage?.getItem(STORAGE_KEY_ONBOARDING + "_" + tourName) === "1";
        } catch {
            return false;
        }
    }

    function markTourCompleted(tourName) {
        try {
            if (globalThis.AmmonlyPreferenceManager) {
                globalThis.AmmonlyPreferenceManager.set("tour_" + tourName, "1", { module: "system" });
            } else {
                globalThis.localStorage?.setItem(STORAGE_KEY_ONBOARDING + "_" + tourName, "1");
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
    }

    function getStepsForTour(tourName) {
        if (tourName === "datagrid") {
            return [
                {
                    element: "#main-content",
                    popover: {
                        title: __t("Data View (DataGrid)"),
                        description: __t("Browse, filter, and sort records with instant HTMX responsiveness."),
                        side: "bottom",
                        align: "start",
                    },
                },
                {
                    element: ".card-header",
                    popover: {
                        title: __t("Filters & Views"),
                        description: __t("Quickly switch filter tabs as well as table and card views."),
                        instruction: __t("Click any filter tab or view switcher to explore."),
                        side: "bottom",
                    },
                    advanceOn: { event: "click" },
                    advanceDelay: 250,
                },
            ];
        }

        if (tourName === "webmail") {
            return [
                {
                    element: "#webmail-folders-pane, [data-webmail-pane='folders']",
                    popover: {
                        title: __t("Mailboxes & Folders"),
                        description: __t("Switch between accounts, IMAP folders, and ManageSieve server filters."),
                        instruction: __t("Select a folder or mailbox account to refresh the message list."),
                        side: "right",
                        align: "start",
                    },
                    advanceOn: { event: "click" },
                    advanceDelay: 250,
                },
                {
                    element: "#webmail-messages-pane, [data-webmail-pane='messages']",
                    popover: {
                        title: __t("Messages & Sender Reputation"),
                        description: __t("Inspect SPF, RBL, CERT.pl warnings, and S/MIME signatures in real time."),
                        side: "bottom",
                    },
                },
            ];
        }

        if (tourName === "workflows") {
            return [
                {
                    element: "#workflows-canvas, [data-workflow-canvas]",
                    popover: {
                        title: __t("Automation Canvas"),
                        description: __t("Connect triggers, conditions, and domain actions with keyboard or mouse."),
                        instruction: __t("Click a workflow node on the canvas to inspect its configuration."),
                        side: "bottom",
                        align: "start",
                    },
                    advanceOn: { event: "click" },
                    advanceDelay: 250,
                },
            ];
        }

        return [
            {
                element: "#sidebar-menu",
                popover: {
                    title: __t("Navigation Menu"),
                    description: __t("Quick access to CRM, Helpdesk, webmail, and platform configuration modules."),
                    side: "right",
                    align: "start",
                },
            },
            {
                element: "#global-search-container",
                popover: {
                    title: __t("Global Search"),
                    description:
                        __t("Search records, contacts, and documents across the system (shortcut: / or Ctrl+K)."),
                    side: "bottom",
                },
            },
        ];
    }

    function startTour(tourName, force, customSteps) {
        const createDriver = resolveDriverFactory();
        if (!createDriver) {
            return null;
        }

        const name = tourName || "dashboard";
        if (!force && isTourCompleted(name)) {
            return null;
        }

        if (activeDriver && typeof activeDriver.destroy === "function") {
            activeDriver.destroy();
        }

        const reducedMotion = Boolean(globalThis.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches);
        const steps = Array.isArray(customSteps) && customSteps.length > 0
            ? customSteps
            : getStepsForTour(name);

        const driverObj = createDriver({
            showProgress: true,
            animate: !reducedMotion,
            allowedElements: DEFAULT_ALLOWED_ELEMENTS,
            scrollIntoView: { block: "nearest", inline: "nearest" },
            onElementMissing: "stay",
            waitForRemovedElement: 4000,
            nextBtnText: __t("Next →"),
            prevBtnText: __t("← Back"),
            doneBtnText: __t("Finish"),
            onElementReplaced: function (_oldEl, newEl) {
                globalThis.AmmonlyDebug?.("[AmmonlyTour] Step target swapped by HTMX:", newEl);
            },
            onDestroyStarted: function () {
                markTourCompleted(name);
                activeDriver = null;
                driverObj.destroy();
            },
            steps,
        });

        activeDriver = driverObj;
        driverObj.drive();
        return driverObj;
    }

    function nudgeActiveTour(message) {
        if (!activeDriver || typeof activeDriver.nudge !== "function") {
            return false;
        }
        activeDriver.nudge(message || "");
        return true;
    }

    function advanceActiveTour() {
        if (!activeDriver || typeof activeDriver.advance !== "function") {
            return false;
        }
        activeDriver.advance();
        return true;
    }

    root.AmmonlyTour = {
        start: startTour,
        isCompleted: isTourCompleted,
        getStepsForTour,
        nudge: nudgeActiveTour,
        advance: advanceActiveTour,
        getActiveDriver: () => activeDriver,
    };
})(globalThis);
