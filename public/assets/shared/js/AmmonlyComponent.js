/**
 * Ammonly Base Object-Oriented UI Component
 * Provides structured lifecycle hooks, state management, and event binding for frontend components.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

"use strict";

(function () {
    class AmmonlyComponent {
        /**
         * @param {HTMLElement|string} rootElement Target DOM node or selector.
         * @param {Record<string, any>} [options={}] Initial component configuration.
         */
        constructor(rootElement, options = {}) {
            this.element = typeof rootElement === "string"
                ? document.querySelector(rootElement)
                : rootElement;

            if (!this.element) {
                throw new Error("[AmmonlyComponent] Target root element was not found in DOM.");
            }

            this.options = Object.freeze({ ...this.getDefaultOptions(), ...options });
            this.state = structuredClone(this.getInitialState());
            this.eventListeners = [];

            this.init();
            this.bindEvents();
        }

        /**
         * Default configuration dictionary. Override in subclasses.
         * @returns {Record<string, any>}
         */
        getDefaultOptions() {
            return {};
        }

        /**
         * Initial reactive state dictionary. Override in subclasses.
         * @returns {Record<string, any>}
         */
        getInitialState() {
            return {};
        }

        /**
         * Lifecycle hook invoked immediately after constructor initialization.
         */
        init() {
            // Default lifecycle hook meant to be optionally overridden by subclasses.
        }

        /**
         * Lifecycle hook to attach DOM event listeners.
         */
        bindEvents() {
            // Default event binding hook meant to be optionally overridden by subclasses.
        }

        /**
         * Safely registers an event listener with automatic tracking for garbage collection.
         *
         * @param {EventTarget} target DOM node or window/document.
         * @param {string} eventType Event name (click, change, input, etc.).
         * @param {EventListenerOrEventListenerObject} handler Callback function.
         * @param {boolean|AddEventListenerOptions} [options=false] Listener options.
         */
        addListener(target, eventType, handler, options = false) {
            if (!target || typeof target.addEventListener !== "function") {
                return;
            }
            target.addEventListener(eventType, handler, options);
            this.eventListeners.push({ target, eventType, handler, options });
        }

        /**
         * Updates component state and triggers render hook.
         *
         * @param {Record<string, any>} partialState New properties to merge.
         */
        setState(partialState) {
            const prevState = structuredClone(this.state);
            this.state = Object.assign(this.state, partialState);
            this.onStateChanged(prevState, this.state);
        }

        /**
         * Hook executed when state changes. Override to re-render or notify listeners.
         *
         * @param {Record<string, any>} _prevState Previous state snapshot.
         * @param {Record<string, any>} _nextState Updated state snapshot.
         */
        onStateChanged(_prevState, _nextState) {
            this.render();
        }

        /**
         * Renders or updates DOM nodes. Override in subclasses.
         */
        render() {
            // Default render hook meant to be optionally overridden by subclasses.
        }

        /**
         * Dispatches a custom DOM event on the component root element.
         *
         * @param {string} eventName Name of the event.
         * @param {any} [detail=null] Payload payload.
         * @returns {boolean} Whether event was not cancelled.
         */
        emit(eventName, detail = null) {
            const event = new CustomEvent(eventName, {
                bubbles: true,
                cancelable: true,
                detail: detail,
            });
            return this.element.dispatchEvent(event);
        }

        /**
         * Teardown hook: cleans up registered event listeners and DOM references.
         */
        destroy() {
            for (const { target, eventType, handler, options } of this.eventListeners) {
                target.removeEventListener(eventType, handler, options);
            }
            this.eventListeners = [];
            this.element = null;
        }
    }

    /**
     * Automatically disposes Bootstrap 5.3.8 Tooltip and Popover instances inside
     * DOM subtrees before HTMX 2.0.11 swaps or removes elements, preventing stuck overlays.
     *
     * @param {Element|null} rootNode Element being cleaned up by HTMX.
     */
    function disposeBootstrapOverlays(rootNode) {
        if (!rootNode || typeof rootNode.querySelectorAll !== "function" || !globalThis.bootstrap) {
            return;
        }
        const selector = '[data-bs-toggle="tooltip"], [data-bs-toggle="popover"], [data-bs-original-title]';
        const candidates = [rootNode, ...rootNode.querySelectorAll(selector)];
        for (const el of candidates) {
            try {
                globalThis.bootstrap.Tooltip?.getInstance?.(el)?.dispose();
                globalThis.bootstrap.Popover?.getInstance?.(el)?.dispose();
            } catch (err) {
                console.warn("[AmmonlyComponent] Overlay disposal warning:", err);
            }
        }
    }

    if (typeof document !== "undefined") {
        document.addEventListener("htmx:beforeCleanupElement", (event) => {
            disposeBootstrapOverlays(event.detail?.elt || event.target);
        });
    }

    globalThis.AmmonlyComponent = AmmonlyComponent;
    globalThis.disposeBootstrapOverlays = disposeBootstrapOverlays;
})();
