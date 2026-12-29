<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\ViewTemplates\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Universal Workspace Breadcrumbs & View Switcher UI Shell Plugin (`breadcrumbs` position, `menu_assignment = 'all'`).
 *
 * Ensures consistent breadcrumb trail and right-aligned view switcher across every authenticated route
 * in `panel`, `helpdesk`, and `crm` (including `/dashboard`, `/maps`, `/mail/webmail`, and all Engine views).
 */
final readonly class WorkspaceBreadcrumbsPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'compact', 'wcag'];
    private const string DASHBOARD_ROUTE = '/dashboard';
    private const string BREADCRUMBS_TEMPLATE = 'engine/partials/breadcrumbs.twig';

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'default', 'chrome' => 'raw'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if ($this->isStorefrontSurface($options) || ($options['suppress_breadcrumbs'] ?? false) === true) {
            return '';
        }

        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $module = $this->resolveModuleDescriptor($options);
        $viewType = $this->resolveViewType($options, $module);

        $viewData = array_merge($options, [
            'variant'   => $this->resolveVariant($options),
            'base_path' => $basePath,
            'module'    => $module,
            'view_type' => $viewType,
        ]);

        $renderCb = $options['render_block'] ?? null;
        if (is_callable($renderCb)) {
            return trim((string) $renderCb(self::BREADCRUMBS_TEMPLATE, $viewData));
        }

        return $this->renderBlockTemplate(self::BREADCRUMBS_TEMPLATE, $viewData)
            ?? $this->renderFallbackHtml($basePath, $module);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveViewType(array $options, object $module): string
    {
        foreach (['view_type', 'view_mode'] as $key) {
            $candidate = strtolower(trim((string) ($options[$key] ?? '')));
            if (in_array($candidate, ['list', 'grid', 'detail', 'edit', 'create'], true)) {
                return $candidate;
            }
        }
        if (isset($options['record_id']) && (string) $options['record_id'] !== '') {
            return 'detail';
        }
        $modName = isset($module->name) ? (string) $module->name : '';

        return $modName === 'dashboard' ? 'grid' : 'list';
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveModuleDescriptor(array $options): object
    {
        $existing = $options['module'] ?? null;
        if (is_object($existing)) {
            return $existing;
        }

        [$slug, $defaultLabel, $category, $routeUrl, $iconClass, $defaultView] = $this->inferStandaloneRoute($options);
        $label = $this->resolveTranslatedLabel($options, $slug, $defaultLabel, $category);

        return new readonly class ($slug, $label, $routeUrl, $iconClass, $defaultView) {
            /** @var list<array<string, string>> */
            public array $availableViews;

            public function __construct(
                public string $name,
                public string $label,
                public string $routeUrl,
                public string $iconClass,
                public string $defaultView,
            ) {
                $this->availableViews = [];
            }

            public function getIconClass(): string
            {
                return $this->iconClass;
            }

            public function supportsTranslationsWidget(): bool
            {
                return false;
            }

            public function supportsCronActivity(): bool
            {
                return false;
            }
        };
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}
     */
    private function inferStandaloneRoute(array $options): array
    {
        $rawMod = strtolower(trim((string) ($options['current_module'] ?? '')));
        $path = strtolower(trim((string) ($options['current_path'] ?? '')));
        if ($rawMod === '' && isset($options['grid_tabs'])) {
            $rawMod = 'dashboard';
        }
        if ($rawMod === '' && $path !== '') {
            $rawMod = match (true) {
                str_ends_with($path, self::DASHBOARD_ROUTE) || $path === '/' => 'dashboard',
                str_contains($path, '/maps')                                 => 'maps',
                str_contains($path, '/mail/webmail')                         => 'webmail',
                str_contains($path, '/sync/monitor')                         => 'sync_monitor',
                str_contains($path, '/mail/templates')                       => 'mail_templates',
                str_contains($path, '/pdf-templates')                        => 'pdf_templates',
                default                                                      => '',
            };
        }

        return match ($rawMod) {
            'dashboard', '' => [
                'dashboard', 'Dashboard', 'menu', self::DASHBOARD_ROUTE, 'bi bi-speedometer2', 'grid',
            ],
            'maps'          => ['maps', 'Maps', 'module', '/maps', 'bi bi-geo-alt', 'list'],
            'webmail'       => ['webmail', 'Webmail', 'module', '/mail/webmail', 'bi bi-envelope-paper', 'list'],
            'sync_monitor'  => [
                'sync_monitor', 'Synchronization Hub', 'app', '/sync/monitor', 'bi bi-arrow-left-right', 'list',
            ],
            'mail_templates' => [
                'mail_templates', 'Email Templates', 'module', '/mail/templates', 'bi bi-envelope-check', 'list',
            ],
            'pdf_templates' => [
                'pdf_templates', 'PDF Templates', 'module', '/pdf-templates', 'bi bi-file-earmark-pdf', 'list',
            ],
            default => [
                $rawMod, ucwords(str_replace('_', ' ', $rawMod)), 'module', '/' . $rawMod, 'bi bi-grid', 'list',
            ],
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveTranslatedLabel(
        array $options,
        string $slug,
        string $defaultLabel,
        string $category,
    ): string {
        $explicitTitle = trim((string) ($options['page_title'] ?? $options['pageTitle'] ?? ''));
        if ($explicitTitle !== '' && $slug === 'dashboard' && !isset($options['current_module'])) {
            return $explicitTitle;
        }
        $translateCb = $options['translate'] ?? null;
        if (is_callable($translateCb)) {
            $res = trim((string) $translateCb($slug, $defaultLabel));
            if ($res !== '') {
                return $res;
            }
        }

        return $this->translate($slug, $explicitTitle !== '' ? $explicitTitle : $defaultLabel, $category);
    }

    private function renderFallbackHtml(string $basePath, object $module): string
    {
        $homeHref = $this->esc(($basePath !== '' ? $basePath : '') . self::DASHBOARD_ROUTE);
        $homeTitle = $this->esc($this->translate('home', 'Home'));
        $label = $this->esc(isset($module->label) ? (string) $module->label : 'Dashboard');
        $icon = $this->esc(method_exists($module, 'getIconClass') ? (string) $module->getIconClass() : 'bi bi-grid');

        return sprintf(
            '<div class="engine-breadcrumbs-bar d-flex align-items-center justify-content-between w-100">'
            . '<nav aria-label="breadcrumb" class="d-inline-flex align-items-center">'
            . '<ol class="breadcrumb m-0 p-0 d-inline-flex align-items-center small gap-1">'
            . '<li class="breadcrumb-item d-inline-flex align-items-center">'
            . '<a href="%s" class="engine-breadcrumb-link text-decoration-none d-inline-flex align-items-center '
            . 'engine-breadcrumb-home-link" title="%s"><i class="bi bi-house-door" aria-hidden="true"></i>'
            . '<span class="visually-hidden">%s</span></a></li>'
            . '<li class="breadcrumb-item active d-inline-flex align-items-center fw-semibold text-body" '
            . 'aria-current="page"><i class="%s me-1" aria-hidden="true"></i><span>%s</span></li>'
            . '</ol></nav></div>',
            $homeHref,
            $homeTitle,
            $homeTitle,
            $icon,
            $label
        );
    }
}
