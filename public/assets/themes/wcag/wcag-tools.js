/** @license For full copyright and license information, please see the LICENSE.md file. */

/**
 * @file Ammonly WCAG 2 Accessibility Tools Controller
 * @description Provides high-contrast toggle, font scaling, focus trapping, and skip-link handling
 *              with OWASP ASVS 5.0 tier-isolated client storage and cookies.
 */
(() => {
    'use strict';

    const __t = (s) => (globalThis.AmmonlyUtils?.t || globalThis.t)?.(s) ?? s;
    const BASELINE_TIERS = Object.freeze(['panel', 'helpdesk', 'crm', 'shop']);
    const ALLOWED_FONTS = Object.freeze(['small', 'normal', 'large']);
    const ALLOWED_MODES = Object.freeze(['light', 'dark']);

    function isAcceptedTier(slug) {
        if (!/^[a-z][a-z0-9_-]{1,31}$/.test(slug)) return false;
        if (BASELINE_TIERS.includes(slug)) return true;
        const rootEl = document.documentElement;
        const isRegistered = rootEl?.dataset?.registeredTier === '1'
            || rootEl?.getAttribute?.('data-registered-tier') === '1';
        const bodyTier = (document.body?.dataset?.appTier || '').toLowerCase();
        return isRegistered || (bodyTier !== '' && bodyTier === slug);
    }

    function resolveTierKey(shortKey) {
        if (globalThis.AmmonlyUiPrefs?.key) {
            return globalThis.AmmonlyUiPrefs.key(shortKey);
        }
        const attrTier = (document.documentElement.dataset.tier || '').toLowerCase();
        const tier = isAcceptedTier(attrTier) ? attrTier : 'panel';
        return `ammonly_${tier}_${shortKey}`;
    }

    /**
     * Updates visual state and ARIA attributes of font scaling buttons.
     * @param {string} size
     */
    function updateFontButtonStates(size) {
        const decBtn = document.getElementById('wcag-font-dec');
        const resetBtn = document.getElementById('wcag-font-reset');
        const incBtn = document.getElementById('wcag-font-inc');

        [decBtn, resetBtn, incBtn].forEach((btn) => {
            if (btn) {
                btn.classList.remove('is-active');
                btn.removeAttribute('aria-current');
            }
        });

        let activeTarget = resetBtn;
        if (size === 'small') {
            activeTarget = decBtn;
        } else if (size === 'large') {
            activeTarget = incBtn;
        }

        if (activeTarget) {
            activeTarget.classList.add('is-active');
            activeTarget.setAttribute('aria-current', 'true');
        }
    }

    /**
     * Updates visual state and ARIA attributes of contrast button.
     * @param {boolean} isHighContrast
     */
    function updateContrastButtonState(isHighContrast) {
        const contrastBtn = document.getElementById('wcag-contrast-toggle');
        if (!contrastBtn) {
            return;
        }
        contrastBtn.setAttribute('aria-pressed', isHighContrast ? 'true' : 'false');
    }

    /**
     * Applies stored font size setting across all themes.
     * @param {string} size - 'small', 'normal', or 'large'.
     */
    function applyFontSize(size) {
        const root = document.documentElement;
        const validSize = ALLOWED_FONTS.includes(size) ? size : 'normal';
        const keyFont = resolveTierKey('font_size');
        const secureAttr = globalThis.location?.protocol === 'https:' ? '; Secure' : '';

        root.dataset.wcagFont = validSize;
        root.dataset.fontSize = validSize;
        updateFontButtonStates(validSize);
        try {
            localStorage.setItem(keyFont, validSize);
            document.cookie = `${keyFont}=${validSize}; path=/; max-age=31536000; SameSite=Lax${secureAttr}`;
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        const hiddenFontInput = document.getElementById('input-font-size');
        if (hiddenFontInput instanceof HTMLInputElement) {
            hiddenFontInput.value = validSize;
        }
    }

    /**
     * Applies stored high-contrast / dark mode setting.
     * @param {boolean} isHighContrast
     */
    function applyContrast(isHighContrast) {
        const root = document.documentElement;
        const modeVal = isHighContrast ? 'dark' : 'light';
        const keyMode = resolveTierKey('theme_mode');
        const secureAttr = globalThis.location?.protocol === 'https:' ? '; Secure' : '';

        if (isHighContrast) {
            root.dataset.wcagContrast = 'high';
            root.dataset.bsTheme = 'dark';
        } else {
            delete root.dataset.wcagContrast;
            root.dataset.bsTheme = 'light';
        }
        updateContrastButtonState(isHighContrast);
        try {
            localStorage.setItem(keyMode, modeVal);
            document.cookie = `${keyMode}=${modeVal}; path=/; max-age=31536000; SameSite=Lax${secureAttr}`;
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }

        const hiddenModeInput = document.getElementById('input-theme-mode');
        if (hiddenModeInput instanceof HTMLInputElement) {
            hiddenModeInput.value = modeVal;
        }
    }

    function readInitialFont() {
        const keyFont = resolveTierKey('font_size');
        try {
            const unified = localStorage.getItem(keyFont);
            if (unified !== null) {
                if (ALLOWED_FONTS.includes(unified)) {
                    return unified;
                }
                localStorage.removeItem(keyFont);
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        const ssrFont = document.documentElement.dataset.fontSize || document.documentElement.dataset.wcagFont;
        return ssrFont && ALLOWED_FONTS.includes(ssrFont) ? ssrFont : 'normal';
    }

    function readSavedContrastPreference() {
        let savedContrast = document.documentElement.dataset.bsTheme === 'dark';
        const keyMode = resolveTierKey('theme_mode');
        try {
            const storedMode = localStorage.getItem(keyMode);
            if (storedMode !== null) {
                if (ALLOWED_MODES.includes(storedMode)) {
                    savedContrast = storedMode === 'dark';
                } else {
                    localStorage.removeItem(keyMode);
                }
            }
        } catch (err) {
            globalThis.AmmonlyDebug?.(err);
        }
        return savedContrast;
    }

    function bindFontSizeButton(btnId, size, announcementKey) {
        const btn = document.getElementById(btnId);
        if (!btn) return;
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            applyFontSize(size);
            announceLive(__t(announcementKey));
        });
    }

    /**
     * Initializes tools on DOM ready.
     */
    function initA11yTools() {
        const savedContrast = readSavedContrastPreference();
        const contrastBtn = document.getElementById('wcag-contrast-toggle');
        if (contrastBtn || document.documentElement.dataset.theme === 'wcag') {
            applyContrast(savedContrast);
        }
        applyFontSize(readInitialFont());

        contrastBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            const isCurrentlyHigh = document.documentElement.dataset.wcagContrast === 'high'
                || document.documentElement.dataset.bsTheme === 'dark';
            applyContrast(!isCurrentlyHigh);
            announceLive(!isCurrentlyHigh ? __t('High contrast enabled') : __t('Default contrast enabled'));
        });

        bindFontSizeButton('wcag-font-dec', 'small', 'Decreased font size (A-)');
        bindFontSizeButton('wcag-font-reset', 'normal', 'Default font size (A)');
        bindFontSizeButton('wcag-font-inc', 'large', 'Increased font size (A+)');

        document.getElementById('skip-to-content-link')?.addEventListener('click', () => {
            const target = document.getElementById('main-content');
            if (target) {
                target.setAttribute('tabindex', '-1');
                target.focus();
            }
        });
    }

    /**
     * Speaks status updates to assistive devices via aria-live region.
     * @param {string} message
     */
    function announceLive(message) {
        let liveRegion = document.getElementById('wcag-live-announcer');
        if (!liveRegion) {
            liveRegion = document.createElement('div');
            liveRegion.id = 'wcag-live-announcer';
            liveRegion.setAttribute('role', 'status');
            liveRegion.setAttribute('aria-live', 'polite');
            liveRegion.className = 'visually-hidden';
            document.body.appendChild(liveRegion);
        }
        liveRegion.textContent = '';
        setTimeout(() => {
            liveRegion.textContent = message;
        }, 50);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initA11yTools);
    } else {
        initA11yTools();
    }
})();
