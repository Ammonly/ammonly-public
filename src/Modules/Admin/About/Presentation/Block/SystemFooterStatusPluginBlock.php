<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\About\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\InstallerReleaseVersionResolver;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Atomic System Footer Status & Telemetry UI Plugin Block (`About` Module `#1090`, `footer` position).
 *
 * Renders copyright, accurate tier badge (`PANEL`, `HELPDESK`, `CRM`, `SHOP`, or custom tier),
 * environment badge (`DEV`, `TEST`, `STAGE`, `DEMO`, `PROD`), `#footer-load-time`, and `system_version`.
 */
final readonly class SystemFooterStatusPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'minimal', 'telemetry_full'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $tier = strtolower(trim((string) ($options['active_tier'] ?? $options['app_profile'] ?? 'panel')));
        $appEnv = strtolower(trim((string) ($options['app_env'] ?? 'prod')));
        $appDebug = !empty($options['app_debug']);
        $version = (string) ($options['system_version'] ?? InstallerReleaseVersionResolver::DEFAULT_VERSION);
        $rawExec = $options['execution_time_ms'] ?? 0;
        $execStr = is_scalar($rawExec) || (is_object($rawExec) && method_exists($rawExec, '__toString'))
            ? (string) $rawExec
            : '0';

        [$tierLabel, $tierBadgeCls] = $this->resolveTierBadge($tier);
        [$envLabel, $envBadgeCls] = $this->resolveEnvBadge($appEnv);

        $viewData = [
            'variant'           => $variant,
            'tier_label'        => $tierLabel,
            'tier_badge_cls'    => $tierBadgeCls,
            'env_label'         => $envLabel,
            'env_badge_cls'     => $envBadgeCls,
            'app_debug'         => $appDebug,
            'execution_time_ms' => $execStr,
            'system_version'    => $version,
            'load_time_label'   => $this->translate('ui_footer_load_time', 'Load time'),
            'version_label'     => $this->translate('ui_footer_version', 'Version'),
        ];

        $rendered = $this->renderBlockTemplate('blocks/system_footer_status.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($viewData, $this->isWcag($options));
    }

    /** @return array{0: string, 1: string} */
    private function resolveEnvBadge(string $appEnv): array
    {
        return match ($appEnv) {
            'dev', 'local' => [
                'DEV',
                'bg-warning-subtle text-warning border border-warning-subtle',
            ],
            'test', 'testing', 'qa' => [
                'TEST',
                'bg-info-subtle text-info border border-info-subtle',
            ],
            'stage', 'staging', 'uat', 'preprod' => [
                'STAGE',
                'bg-purple-lt text-purple border border-purple-subtle',
            ],
            'demo' => [
                'DEMO',
                'bg-cyan-lt text-cyan border border-cyan-subtle',
            ],
            default => [
                'PROD',
                'bg-success-subtle text-success border border-success-subtle',
            ],
        };
    }

    /** @return array{0: string, 1: string} */
    private function resolveTierBadge(string $tier): array
    {
        $desc = TierRegistry::descriptor($tier);
        $canonical = $desc !== null ? $desc->name : $tier;

        return match ($canonical) {
            'crm'      => [
                $this->translate('ui_footer_tier_crm', 'CRM'),
                'bg-azure-lt text-azure border border-azure-subtle',
            ],
            'helpdesk' => [
                $this->translate('ui_footer_tier_helpdesk', 'HELPDESK'),
                'bg-teal-lt text-teal border border-teal-subtle',
            ],
            'shop'     => [
                $this->translate('ui_footer_tier_shop', 'SHOP'),
                'bg-primary-lt text-primary border border-primary-subtle',
            ],
            'panel', '' => [
                $this->translate('ui_footer_tier_panel', 'PANEL'),
                'bg-indigo-lt text-indigo border border-indigo-subtle',
            ],
            default    => $desc !== null
                ? [
                    $this->translate('ui_footer_tier_' . $desc->name, strtoupper($desc->name)),
                    'bg-cyan-lt text-cyan border border-cyan-subtle',
                ]
                : [
                    $this->translate('ui_footer_tier_panel', 'PANEL'),
                    'bg-indigo-lt text-indigo border border-indigo-subtle',
                ],
        };
    }

    /** @param array<string, mixed> $d */
    private function renderFallbackHtml(array $d, bool $isWcag): string
    {
        $execEsc = $this->esc((string) $d['execution_time_ms']);
        $verEsc = $this->esc((string) $d['system_version']);
        $loadLbl = $this->esc((string) $d['load_time_label']);
        $verLbl = $this->esc((string) $d['version_label']);

        if ($isWcag) {
            return sprintf(
                '<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 w-100">'
                . '<div class="d-flex align-items-center gap-2 small fw-medium"><span>&copy; 2026 Ammonly</span></div>'
                . '<div class="d-flex align-items-center gap-3 small fw-medium">'
                . '<div>%s: <span id="footer-load-time" class="fw-bold font-monospace">%s ms</span></div>'
                . '<span>|</span><div>%s: <span class="fw-bold font-monospace">%s</span></div></div></div>',
                $loadLbl,
                $execEsc,
                $verLbl,
                $verEsc
            );
        }

        $debugBadge = !empty($d['app_debug'])
            ? '<span class="badge bg-danger-subtle text-danger border border-danger-subtle fw-bold px-1.5 py-0.5">'
                . 'DEBUG</span>'
            : '';

        return sprintf(
            '<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 w-100">'
            . '<div class="d-flex align-items-center gap-2 text-secondary small"><span>&copy; 2026 Ammonly</span>'
            . '<span class="badge %s fw-bold px-1.5 py-0.5">%s</span>'
            . '<span class="badge %s fw-bold px-1.5 py-0.5">%s</span>%s</div>'
            . '<div class="d-flex align-items-center gap-3 text-secondary small">'
            . '<div>%s: <span id="footer-load-time" class="fw-medium text-body font-monospace">%s ms</span></div>'
            . '<span class="opacity-25">|</span>'
            . '<div>%s: <span class="fw-medium text-body font-monospace">%s</span></div></div></div>',
            $this->esc((string) $d['tier_badge_cls']),
            $this->esc((string) $d['tier_label']),
            $this->esc((string) $d['env_badge_cls']),
            $this->esc((string) $d['env_label']),
            $debugBadge,
            $loadLbl,
            $execEsc,
            $verLbl,
            $verEsc
        );
    }
}
