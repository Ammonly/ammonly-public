<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Layout\Application\Service\PositionManager;
use App\Core\Layout\Domain\Service\HeadScriptPluginNormalizer;
use App\Core\Security\Twig\TwigPermissionExtension;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Markup;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig Extension for Layout Position & UI/CMS Plugin Engine Presentation.
 *
 * Exposes in Twig templates:
 * - `{{ render_position('position_code', 'theme_name', options) }}`
 * - `{{ has_position('position_code', 'theme_name', options) }}`
 * - `{{ count_position('sidebar-left or sidebar-right', 'theme_name', options) }}`
 * - `{{ render_plugin('plugin_key', options, 'FallbackClass') }}`
 * - `{{ render_position_companions() }}`
 */
class TwigPositionExtension extends AbstractAttributeTwigExtension
{
    private const array PASSTHROUGH_CONTEXT_KEYS = [
        'active_tier', 'app_profile', 'base_path', 'active_theme', 'active_theme_mode',
        'active_font_size', 'user_ui_mode', 'current_locale', 'available_languages',
        'available_shell_templates', 'active_shell_template', 'available_storefront_themes',
        'active_storefront_theme', 'available_cms_themes', 'active_cms_theme', 'sso_providers', 'error',
        'success', 'app_name', 'app_logo', 'app_logo_dark', 'app_env', 'app_debug',
        'system_version', 'execution_time_ms', 'storefront_header_menu', 'current_path',
        'active_menu_id', 'current_module', 'view_type', 'view_mode', 'module', 'pageTitle',
        'page_title', 'active_tab', 'grid_tabs', 'record', 'record_id', 'record_title',
        'return_url', 'navigation', 'query_string', 'request', 'current_level',
        'hierarchy_count', 'has_hierarchy', 'record_widgets_config', 'has_checklist',
        'custom_record_widgets', 'has_record_view_switcher', 'record_views',
        'active_record_view_slug', 'is_custom_record_view', 'suppress_breadcrumbs',
        'capabilities', 'can', 'preview_positions', 'preview_authorized', 'is_b2b', 'is_verified_b2b',
    ];

    public function __construct(
        private readonly PositionManager $positionManager,
        private readonly ?TwigPermissionExtension $permissionExtension = null,
    ) {
    }

    public function getPositionManager(): PositionManager
    {
        return $this->positionManager;
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     */
    #[AsTwigFunction('render_position', needsContext: true, isSafe: ['html'])]
    public function renderPositionFromTwig(
        array $twigContext,
        string $positionCode,
        ?string $themeName = null,
        array $options = [],
    ): Markup {
        $resolvedTheme = $this->resolveThemeFromContext($twigContext, $themeName);
        return $this->renderPositionHtml(
            $positionCode,
            $resolvedTheme,
            $this->enrichOptionsFromTwigContext($twigContext, $options)
        );
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     */
    #[AsTwigFunction('has_position', needsContext: true)]
    public function hasPositionFromTwig(
        array $twigContext,
        string $positionCode,
        ?string $themeName = null,
        array $options = [],
    ): bool {
        $resolvedTheme = $this->resolveThemeFromContext($twigContext, $themeName);
        return $this->hasPositionBlocks(
            $positionCode,
            $resolvedTheme,
            $this->enrichOptionsFromTwigContext($twigContext, $options)
        );
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     */
    #[AsTwigFunction('count_position', needsContext: true)]
    public function countPositionFromTwig(
        array $twigContext,
        string $expression,
        ?string $themeName = null,
        array $options = [],
    ): int {
        $resolvedTheme = $this->resolveThemeFromContext($twigContext, $themeName);
        return $this->countPositionBlocks(
            $expression,
            $resolvedTheme,
            $this->enrichOptionsFromTwigContext($twigContext, $options)
        );
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     */
    #[AsTwigFunction('render_plugin', needsContext: true, isSafe: ['html'])]
    public function renderPluginFromTwig(
        array $twigContext,
        string $pluginKey,
        array $options = [],
        ?string $fallbackBlockClass = null,
    ): Markup {
        return $this->renderPluginHtml(
            $pluginKey,
            $this->enrichOptionsFromTwigContext($twigContext, $options),
            $fallbackBlockClass
        );
    }

    /** @param array<string, mixed> $options */
    public function renderPositionHtml(
        string $positionCode,
        string $themeName = 'cms',
        array $options = []
    ): Markup {
        $html = $this->positionManager->renderPosition($positionCode, $themeName, $options);
        if ($this->isPreviewPositionsEnabled($options)) {
            $tier = strtolower(trim((string) ($options['active_tier'] ?? ($themeName === 'cms' ? 'cms' : 'panel'))));
            $plugins = $this->positionManager->listPluginsForPosition($positionCode, $themeName);
            if (HeadScriptPluginNormalizer::isHeadPosition($positionCode)) {
                $card = PositionPreviewChromeRenderer::wrap($positionCode, $themeName, '', $plugins, $tier);
                $this->positionManager->registerCompanionMarkup('tp_head_' . $positionCode, $card);
            } else {
                $html = PositionPreviewChromeRenderer::wrap($positionCode, $themeName, $html, $plugins, $tier);
            }
        }

        return new Markup($html, 'UTF-8');
    }

    /** @param array<string, mixed> $options */
    public function hasPositionBlocks(string $positionCode, string $themeName = 'cms', array $options = []): bool
    {
        return $this->isPreviewPositionsEnabled($options)
            || $this->positionManager->hasPosition($positionCode, $themeName, $options);
    }

    /** @param array<string, mixed> $options */
    public function countPositionBlocks(string $expression, string $themeName = 'cms', array $options = []): int
    {
        return $this->isPreviewPositionsEnabled($options)
            ? 1
            : $this->positionManager->countPosition($expression, $themeName, $options);
    }

    #[AsTwigFunction('render_position_companions', isSafe: ['html'])]
    public function renderPositionCompanions(): Markup
    {
        return new Markup($this->positionManager->renderCompanions(), 'UTF-8');
    }

    #[AsTwigFunction('render_position_body_start', isSafe: ['html'])]
    public function renderPositionBodyStart(): Markup
    {
        return new Markup($this->positionManager->renderBodyStart(), 'UTF-8');
    }

    #[AsTwigFunction('has_configured_plugins')]
    public function hasConfiguredPlugins(): bool
    {
        return $this->positionManager->hasConfiguredPlugins();
    }

    /** @param array<string, mixed> $options */
    public function renderPluginHtml(
        string $pluginKey,
        array $options = [],
        ?string $fallbackBlockClass = null
    ): Markup {
        $html = $this->positionManager->renderPlugin($pluginKey, $options, $fallbackBlockClass);
        return new Markup($html, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $twigContext
     */
    private function resolveThemeFromContext(array $twigContext, ?string $explicitTheme): string
    {
        $trimmed = $explicitTheme !== null ? trim($explicitTheme) : '';
        $cmsSlug = $this->extractThemeSlug(
            $twigContext['active_cms_theme'] ?? ($twigContext['active_storefront_theme'] ?? null)
        );
        $shellSlug = $this->extractThemeSlug($twigContext['active_shell_template'] ?? null);
        $activeTheme = is_string($twigContext['active_theme'] ?? null) ? trim($twigContext['active_theme']) : '';
        $tierFallback = ($twigContext['active_tier'] ?? '') === 'cms' ? 'cms' : 'tabler';

        return match (true) {
            $trimmed !== '' && strtolower($trimmed) !== 'cms' => $trimmed,
            $cmsSlug !== '' && $cmsSlug !== 'default_cms_theme' => $cmsSlug,
            $trimmed !== '' => $trimmed,
            $shellSlug !== '' => $shellSlug,
            $activeTheme !== '' => $activeTheme,
            default => $tierFallback,
        };
    }

    private function extractThemeSlug(mixed $tpl): string
    {
        if (!is_array($tpl)) {
            return '';
        }
        $raw = $tpl['theme_slug'] ?? ($tpl['code'] ?? '');

        return is_string($raw) ? trim($raw) : '';
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function enrichOptionsFromTwigContext(array $twigContext, array $options): array
    {
        $userId = $this->resolveAuthenticatedUserId($twigContext);
        $defaults = [
            'is_authenticated' => $userId > 0,
            'user_id'          => $userId,
            'language_code'    => is_string($twigContext['current_locale'] ?? null)
                ? $twigContext['current_locale']
                : '*',
        ];
        foreach (self::PASSTHROUGH_CONTEXT_KEYS as $key) {
            if (array_key_exists($key, $twigContext)) {
                $defaults[$key] = $twigContext[$key];
            }
        }
        if ($this->permissionExtension !== null && !isset($defaults['can']) && !isset($options['can'])) {
            $permExt = $this->permissionExtension;
            $defaults['can'] = static fn(string $type, string $target, mixed $subject = null): bool =>
                $permExt->can($type, $target, $subject);
        }
        $req = $twigContext['request'] ?? null;
        if (
            !isset($defaults['preview_positions'])
            && !isset($options['preview_positions'])
            && $req instanceof \Psr\Http\Message\ServerRequestInterface
            && (($req->getQueryParams()['tp'] ?? '') === '1')
        ) {
            $defaults['preview_positions'] = true;
        }

        return $this->applyTwigContextFallbacks($twigContext, array_merge($defaults, $options));
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $merged
     * @return array<string, mixed>
     */
    private function applyTwigContextFallbacks(array $twigContext, array $merged): array
    {
        $modObj = $twigContext['module'] ?? null;
        if (
            trim((string) ($merged['current_module'] ?? '')) === ''
            && is_object($modObj)
            && isset($modObj->name)
        ) {
            $merged['current_module'] = (string) $modObj->name;
        }
        $viewMode = $twigContext['view_mode'] ?? null;
        if (
            trim((string) ($merged['view_type'] ?? '')) === ''
            && is_string($viewMode)
            && trim($viewMode) !== ''
        ) {
            $merged['view_type'] = trim($viewMode);
        }
        if ((int) ($merged['menu_item_id'] ?? 0) <= 0) {
            $contextMenuId = $this->resolveContextMenuItemId($twigContext);
            if ($contextMenuId > 0) {
                $merged['menu_item_id'] = $contextMenuId;
            }
        }

        return $merged;
    }

    /** @param array<string, mixed> $twigContext */
    private function resolveContextMenuItemId(array $twigContext): int
    {
        $direct = $twigContext['active_menu_id'] ?? 0;
        if (is_numeric($direct) && (int) $direct > 0) {
            return (int) $direct;
        }
        $route = $twigContext['menu_route'] ?? null;
        $rawId = match (true) {
            is_object($route) && isset($route->menuItemId) => $route->menuItemId,
            is_array($route) => $route['menuItemId'] ?? ($route['menu_item_id'] ?? 0),
            default => 0,
        };

        return is_numeric($rawId) ? max(0, (int) $rawId) : 0;
    }

    /**
     * @param array<string, mixed> $twigContext
     */
    private function resolveAuthenticatedUserId(array $twigContext): int
    {
        $directId = is_numeric($twigContext['current_user_id'] ?? null)
            ? (int) $twigContext['current_user_id']
            : 0;
        if ($directId > 0) {
            return $directId;
        }
        $actorId = $this->extractActorId($twigContext['current_user'] ?? null);
        if ($actorId <= 0) {
            $actorId = $this->extractActorId($twigContext['customer'] ?? null);
        }

        return $actorId > 0 ? $actorId : $this->resolveSessionUserId();
    }

    private function extractActorId(mixed $actor): int
    {
        if (is_array($actor) && is_numeric($actor['id'] ?? null)) {
            return max(0, (int) $actor['id']);
        }
        if (is_object($actor) && isset($actor->id) && is_numeric($actor->id)) {
            return max(0, (int) $actor->id);
        }

        return 0;
    }

    private function resolveSessionUserId(): int
    {
        $session = SecurityAndTemplateConfigurator::getActiveSession();
        if ($session === null || !$session->isActive()) {
            return 0;
        }
        foreach (['user_id', 'cms_customer_id'] as $sessKey) {
            $raw = $session->get($sessKey);
            if (is_numeric($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function isPreviewPositionsEnabled(array $options): bool
    {
        $previewRequested = ($options['preview_positions'] ?? false) === true
            || ($options['previewPositions'] ?? false) === true;

        return $previewRequested && $this->isPreviewAuthorized($options);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function isPreviewAuthorized(array $options): bool
    {
        if (($options['preview_authorized'] ?? false) === true || ($options['previewAuthorized'] ?? false) === true) {
            return true;
        }

        $capabilities = is_array($options['capabilities'] ?? null) ? $options['capabilities'] : [];
        $canTool = is_array($capabilities['canTool'] ?? null) ? $capabilities['canTool'] : [];
        if (($canTool['view_templates'] ?? false) === true || in_array('view_templates', $canTool, true)) {
            return true;
        }

        return isset($options['can'])
            && is_callable($options['can'])
            && ($options['can'])('tool', 'view_templates') === true;
    }
}
