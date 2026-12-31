<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Central capability-driven frontend script manifest & 1:1 path deduplicator (`ADR-0037`).
 *
 * Core vendor and engine scripts live here, while module-specific scripts (`maps`, `comments`,
 * `line_items`, `documents`, `view_templates`, `layout_widgets`, `cms_pages`, `integrations`,
 * and custom extension modules) are discovered declaratively from each module's `Config/module.php`
 * (`'assets' => ['shell_scripts' => [...]]`) via `ModuleManifestAssetLookup`.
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
        '/assets/js/session-idle-monitor.js',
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

    private const array FORM_AND_PROFILE_SCRIPTS = [
        '/assets/engine/grid/grid-widget-resize-badge.js',
        '/assets/engine/form/engine-autofill.js',
        '/assets/engine/form/engine-uitype-duration.js',
        '/assets/engine/form/engine-uitype-attendees.js',
        '/assets/engine/uitypes/recurrence-rrule-engine.js',
        '/assets/engine/form/engine-advanced-uitypes.js',
        '/assets/engine/form/engine-field-help.js',
        '/assets/engine/uitypes/image-cropper-modal.js',
        '/assets/engine/uitypes/multi-image.js',
        '/assets/vendor/treeselectjs/treeselectjs.umd.js',
        '/assets/vendor/sortable/sortable.min.js',
        '/assets/engine/uitypes/tree-select.js',
        '/assets/js/user-password-change.js',
        '/assets/js/record-password-change.js',
        '/assets/js/record-password-hibp.js',
        '/assets/js/password-creator.js',
        '/assets/js/engine-time-picker.js',
        '/assets/engine/uitypes/datetime-fast-input.js',
        '/assets/js/engine-datetime-picker.js',
        '/assets/engine/uitypes/numeric-currency-input.js',
        '/assets/engine/uitypes/textual-fast-entry.js',
        '/assets/engine/uitypes/json-smart-editor.js',
        '/assets/engine/uitypes/qrcode-live.js',
        '/assets/engine/uitypes/tomselect-fast-entry.js',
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
        '/assets/engine/editor/editor-smart-input.js',
    ];

    private const array GLOBAL_SEARCH_SCRIPTS = [
        '/assets/search/global-search-i18n.js',
        '/assets/search/global-search-settings.js',
        '/assets/search/global-search-topbar.js',
        '/assets/search/global-search-modal.js',
        '/assets/search/global-search.js',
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
            return $this->resolveWebmailSurfaceScripts($scripts, $tier, $themeCode, $isMobileOrTablet);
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
        array_push(
            $scripts,
            ...self::EDITOR_AND_SEARCH_SCRIPTS,
            ...self::GLOBAL_SEARCH_SCRIPTS,
            ...ModuleManifestAssetLookup::resolveShellScriptsForTier(
                TierRegistry::getRootDir(),
                $tier,
                $isWorkloadShell,
            ),
            ...self::GRID_AND_AI_SCRIPTS,
            ...self::UITYPE_AVATAR_AND_COLOR_SCRIPTS,
        );
        if ($themeCode === 'wcag') {
            $scripts[] = '/assets/themes/wcag/wcag-tools.js';
        }
        if ($isMobileOrTablet) {
            $scripts[] = '/assets/shared/js/mobile-app.js';
        }

        return array_values(array_unique($scripts));
    }

    /**
     * @param list<string> $scripts
     * @return list<string>
     */
    private function resolveWebmailSurfaceScripts(
        array $scripts,
        AppTier $tier,
        string $themeCode,
        bool $isMobileOrTablet,
    ): array {
        array_push(
            $scripts,
            ...self::WEBMAIL_USER_PROFILE_SCRIPTS,
            ...self::EDITOR_AND_SEARCH_SCRIPTS,
            ...self::GLOBAL_SEARCH_SCRIPTS,
            ...self::GRID_AND_AI_SCRIPTS,
        );
        if ($tier->allowsOperationalModule('integrations') || $tier->allowsOperationalModule('logs_ai_chat')) {
            $integAssets = ModuleManifestAssetLookup::findForModule(
                TierRegistry::getRootDir(),
                'panel',
                'integrations',
            );
            foreach ((array) ($integAssets['shell_scripts'] ?? []) as $path) {
                if (is_string($path) && $path !== '') {
                    $scripts[] = $path;
                }
            }
        }
        if ($themeCode === 'wcag') {
            $scripts[] = '/assets/themes/wcag/wcag-tools.js';
        }
        if ($isMobileOrTablet) {
            $scripts[] = '/assets/shared/js/mobile-app.js';
        }

        return array_values(array_unique($scripts));
    }

    private function isWorkloadShell(AppTier $tier, string $appProfile): bool
    {
        return $appProfile !== ''
            && $appProfile !== 'admin'
            && !$tier->hasCapability('control_plane')
            && !$tier->hasCapability('cms');
    }
}
