<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Central capability-driven frontend script manifest & 1:1 path deduplicator (`ADR-0037`).
 *
 * Enforces the constitutional boundary (`ammonly-core.min.js` bundles `public/assets/shared/js/*.js`,
 * while `public/assets/engine/**` and `public/assets/modules/**` load directly only when the active
 * `AppTier` / `TierDescriptor` capabilities, theme, and CBAC flags require them).
 */
final class ViewAssetCapabilities
{
    private const array VENDOR_AND_CORE_SCRIPTS = [
        '/assets/vendor/htmx/htmx.min.js',
        '/assets/vendor/driverjs/driver.js.iife.js',
        '/assets/vendor/canvas-confetti/confetti.browser.min.js',
        '/assets/vendor/floating-ui/floating-ui.core.umd.min.js',
        '/assets/vendor/floating-ui/floating-ui.dom.umd.min.js',
        '/assets/vendor/ammonly/ammonly-core.min.js',
        '/assets/engine/value-presenter.js',
        '/assets/engine/pdf/pdf-record-print.js',
        '/assets/engine/record/entity-relation-modal.js',
        '/assets/engine/record/entity-relation-polymorphic.js',
        '/assets/engine/record/entity-relation-picker.js',
        '/assets/engine/record/entity-relation-omnibox.js',
        '/assets/engine/record/record-relations-customizer.js',
        '/assets/engine/record/record-fields-customizer.js',
        '/assets/engine/record/record-relation-block-settings.js',
        '/assets/engine/calendar/calendar-create-split-preview.js',
    ];

    private const array WEBMAIL_EXCLUDED_CORE_VENDORS = [
        '/assets/vendor/driverjs/driver.js.iife.js',
        '/assets/vendor/canvas-confetti/confetti.browser.min.js',
    ];

    private const array WEBMAIL_USER_PROFILE_SCRIPTS = [
        '/assets/js/user-password-change.js',
        '/assets/js/user-avatar-selector.js',
        '/assets/js/user-profile.js',
        '/assets/js/user-mfa-enroll.js',
        '/assets/js/user-mfa.js',
    ];

    private const array CMS_AND_TEMPLATE_SCRIPTS = [
        '/assets/engine/record/cms-form-helper.js',
        '/assets/engine/record/template-style-helper.js',
        '/assets/engine/record/layout-widget-position-helper.js',
        '/assets/engine/record/template-import-modal.js',
    ];

    private const array FORM_AND_PROFILE_SCRIPTS = [
        '/assets/engine/grid/grid-widget-resize-badge.js',
        '/assets/engine/form/engine-autofill.js',
        '/assets/engine/form/engine-uitype-duration.js',
        '/assets/engine/form/engine-uitype-attendees.js',
        '/assets/engine/form/engine-advanced-uitypes.js',
        '/assets/engine/form/engine-field-help.js',
        '/assets/engine/uitypes/multi-image.js',
        '/assets/vendor/treeselectjs/treeselectjs.umd.js',
        '/assets/vendor/sortable/sortable.min.js',
        '/assets/engine/uitypes/tree-select.js',
        '/assets/js/user-password-change.js',
        '/assets/js/record-password-change.js',
        '/assets/js/record-password-hibp.js',
        '/assets/js/password-creator.js',
        '/assets/js/engine-time-picker.js',
        '/assets/js/user-avatar-selector.js',
        '/assets/js/user-profile.js',
        '/assets/js/user-mfa-enroll.js',
        '/assets/js/user-mfa.js',
    ];

    private const array EDITOR_AND_SEARCH_SCRIPTS = [
        '/assets/engine/editor/editor-fullscreen.js',
        '/assets/engine/editor/editor-sync.js',
        '/assets/engine/editor/editor-media-code-dialog.js',
        '/assets/engine/editor/editor-commands.js',
    ];

    private const array DOCUMENTS_SCRIPTS = [
        '/assets/engine/documents/document-utils.js',
        '/assets/engine/documents/document-bulk-dropzone.js',
        '/assets/engine/documents/document-versions.js',
        '/assets/engine/documents/document-dropzone.js',
    ];

    private const array MAP_SCRIPTS = [
        '/assets/modules/map/address-autocomplete.js',
        '/assets/modules/map/gps-picker.js',
    ];

    private const array GLOBAL_SEARCH_SCRIPTS = [
        '/assets/search/global-search-i18n.js',
        '/assets/search/global-search-settings.js',
        '/assets/search/global-search-topbar.js',
        '/assets/search/global-search-modal.js',
        '/assets/search/global-search.js',
    ];

    private const array COMMENTS_SCRIPTS = [
        '/assets/modules/comments/comments-caret.js',
        '/assets/modules/comments/comments-editor.js',
        '/assets/modules/comments/comments-autocomplete.js',
        '/assets/modules/comments/comments-timeline.js',
    ];

    private const array INVENTORY_SCRIPTS = [
        '/assets/modules/line-items/line-items-sortable.js',
        '/assets/modules/line-items/line-items-fullscreen.js',
        '/assets/modules/line-items/line-items-currency.js',
        '/assets/modules/line-items/line-items-formatting.js',
        '/assets/modules/line-items/line-items-catalog-apply.js',
        '/assets/modules/line-items/line-items-catalog-modal.js',
        '/assets/modules/line-items/line-items-catalog-suggest.js',
        '/assets/modules/line-items/line-items-items.js',
    ];

    private const array GRID_AND_AI_SCRIPTS = [
        '/assets/engine/grid/grid-modal-validation.js',
        '/assets/engine/grid/grid-modal-form-sync.js',
        '/assets/engine/grid/grid-modal-controls.js',
        '/assets/engine/grid/grid-modals.js',
        '/assets/engine/ai/ai-copilot-renderer.js',
        '/assets/engine/ai/ai-copilot-speech.js',
        '/assets/engine/ai/ai-copilot-workspace.js',
        '/assets/engine/ai/ai-copilot-attachments.js',
        '/assets/engine/ai/ai-copilot.js',
    ];

    private const array UITYPE_AVATAR_AND_COLOR_SCRIPTS = [
        '/assets/engine/uitypes/avatar-photo-upload.js',
        '/assets/engine/uitypes/avatar-picker.js',
        '/assets/engine/uitypes/avatar-zoom.js',
        '/assets/engine/uitypes/color-picker.js',
    ];

    private const array CMS_CONTENT_SCRIPTS = [
        '/assets/js/cms-content-enhancer.js',
        '/assets/js/cms-toc-navigator.js',
    ];

    /**
     * Resolves the ordered, strictly deduplicated list of asset paths for the Admin/Workload shell.
     *
     * @return list<string>
     */
    public function resolveAdminShellScripts(
        AppTier $tier,
        string $themeCode,
        string $appProfile = '',
        bool $browserExtensionAllowed = false,
        bool $isMobileOrTablet = false,
        string $surfaceProfile = '',
    ): array {
        $isWorkloadShell = $this->isWorkloadShell($tier, $appProfile);
        $isWebmail = strtolower(trim($surfaceProfile)) === 'webmail';
        $themeBundle = $themeCode === 'wcag'
            ? '/assets/vendor/bootstrap/bootstrap.bundle.min.js'
            : '/assets/vendor/tabler/tabler.min.js';

        $coreScripts = $isWebmail
            ? array_values(array_diff(self::VENDOR_AND_CORE_SCRIPTS, self::WEBMAIL_EXCLUDED_CORE_VENDORS))
            : self::VENDOR_AND_CORE_SCRIPTS;
        $scripts = [$themeBundle, ...$coreScripts];
        if ($isWebmail) {
            array_push(
                $scripts,
                ...self::WEBMAIL_USER_PROFILE_SCRIPTS,
                ...self::EDITOR_AND_SEARCH_SCRIPTS,
                ...self::GLOBAL_SEARCH_SCRIPTS,
                ...self::GRID_AND_AI_SCRIPTS,
            );
            if ($tier->allowsOperationalModule('integrations') || $tier->allowsOperationalModule('logs_ai_chat')) {
                $scripts[] = '/assets/engine/ai/ai-copilot-admin.js';
            }
            if ($themeCode === 'wcag') {
                $scripts[] = '/assets/themes/wcag/wcag-tools.js';
            }
            if ($isMobileOrTablet) {
                $scripts[] = '/assets/shared/js/mobile-app.js';
            }

            return array_values(array_unique($scripts));
        }

        $this->appendAuthoringAndProfileScripts($scripts, $tier, $isWorkloadShell, $browserExtensionAllowed);
        $this->appendSearchAndWorkloadScripts($scripts, $tier, $isWorkloadShell);
        $this->appendTailShellScripts($scripts, $tier, $themeCode, $isMobileOrTablet);

        return array_values(array_unique($scripts));
    }

    private function isWorkloadShell(AppTier $tier, string $appProfile): bool
    {
        return $appProfile !== ''
            && $appProfile !== 'admin'
            && !$tier->hasCapability('control_plane')
            && !$tier->hasCapability('cms');
    }

    /** @param list<string> $scripts */
    private function appendAuthoringAndProfileScripts(
        array &$scripts,
        AppTier $tier,
        bool $isWorkloadShell,
        bool $browserExtensionAllowed,
    ): void {
        if ($this->supportsCmsOrTemplateAuthoring($tier)) {
            array_push($scripts, ...self::CMS_AND_TEMPLATE_SCRIPTS);
        }
        array_push($scripts, ...self::FORM_AND_PROFILE_SCRIPTS);
        if ($isWorkloadShell && $browserExtensionAllowed) {
            $scripts[] = '/assets/js/browser-extension-setup.js';
            $scripts[] = '/assets/js/browser-extension-import.js';
        }
        if ($isWorkloadShell && ($tier->allowsOperationalModule('webmail') || $tier->hasCapability('dav'))) {
            $scripts[] = '/assets/js/phone-sync-qr.js';
            $scripts[] = '/assets/js/phone-sync.js';
        }
    }

    /** @param list<string> $scripts */
    private function appendSearchAndWorkloadScripts(array &$scripts, AppTier $tier, bool $isWorkloadShell): void
    {
        array_push($scripts, ...self::EDITOR_AND_SEARCH_SCRIPTS);
        if ($tier->allowsOperationalModule('documents') || $tier->hasCapability('control_plane')) {
            array_push($scripts, ...self::DOCUMENTS_SCRIPTS);
        }
        if ($this->supportsGeoCapabilities($tier)) {
            array_push($scripts, ...self::MAP_SCRIPTS);
        }
        array_push($scripts, ...self::GLOBAL_SEARCH_SCRIPTS);
        if ($isWorkloadShell && $tier->allowsOperationalModule('comments')) {
            array_push($scripts, ...self::COMMENTS_SCRIPTS);
        }
        if ($isWorkloadShell && $this->supportsInventoryLineItems($tier)) {
            array_push($scripts, ...self::INVENTORY_SCRIPTS);
        }
    }

    /** @param list<string> $scripts */
    private function appendTailShellScripts(
        array &$scripts,
        AppTier $tier,
        string $themeCode,
        bool $isMobileOrTablet,
    ): void {
        array_push($scripts, ...self::GRID_AND_AI_SCRIPTS);
        if ($tier->allowsOperationalModule('integrations') || $tier->allowsOperationalModule('logs_ai_chat')) {
            $scripts[] = '/assets/engine/ai/ai-copilot-admin.js';
        }
        if ($themeCode === 'wcag') {
            $scripts[] = '/assets/themes/wcag/wcag-tools.js';
        }
        array_push($scripts, ...self::UITYPE_AVATAR_AND_COLOR_SCRIPTS);
        if ($this->supportsCmsReaderEnhancements($tier)) {
            array_push($scripts, ...self::CMS_CONTENT_SCRIPTS);
        }
        if ($isMobileOrTablet) {
            $scripts[] = '/assets/shared/js/mobile-app.js';
        }
    }

    private function supportsCmsOrTemplateAuthoring(AppTier $tier): bool
    {
        return $tier->hasCapability('control_plane')
            || $tier->allowsOperationalModule('cms_pages')
            || $tier->allowsOperationalModule('view_templates')
            || $tier->allowsOperationalModule('layout_widgets');
    }

    private function supportsGeoCapabilities(AppTier $tier): bool
    {
        return $tier->allowsOperationalModule('maps')
            || $tier->allowsOperationalModule('companies')
            || $tier->allowsOperationalModule('contacts');
    }

    private function supportsCmsReaderEnhancements(AppTier $tier): bool
    {
        return $tier->allowsOperationalModule('knowledge_base')
            || $tier->allowsOperationalModule('cms_pages')
            || $tier->hasCapability('control_plane');
    }

    private function supportsInventoryLineItems(AppTier $tier): bool
    {
        return $tier->allowsOperationalModule('line_items')
            || $tier->allowsOperationalModule('invoices')
            || $tier->hasCapability('sales');
    }
}
