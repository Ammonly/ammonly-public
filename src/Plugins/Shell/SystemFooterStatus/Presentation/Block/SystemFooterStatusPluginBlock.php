<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\SystemFooterStatus\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\InstallerReleaseVersionResolver;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Atomic System Footer Status & Telemetry Page Plugin (`footer` position).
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
        $version = (string) ($options['system_version'] ?? InstallerReleaseVersionResolver::DEFAULT_VERSION);
        $rawExec = $options['execution_time_ms'] ?? 0;
        $execStr = is_scalar($rawExec) || (is_object($rawExec) && method_exists($rawExec, '__toString'))
            ? (string) $rawExec
            : '0';

        [$tierLabel, $tierBadgeCls] = $this->resolveTierBadge($tier);
        [$envLabel, $envBadgeCls] = $this->resolveEnvBadge($appEnv);

        $viewData = [
            'variant'           => $variant,
            'is_wcag'           => $this->isWcag($options),
            'tier_label'        => $tierLabel,
            'tier_badge_cls'    => $tierBadgeCls,
            'env_label'         => $envLabel,
            'env_badge_cls'     => $envBadgeCls,
            'app_debug'         => !empty($options['app_debug']),
            'execution_time_ms' => $execStr,
            'system_version'    => $version,
            'load_time_label'   => $this->translate('ui_footer_load_time', 'Load time'),
            'version_label'     => $this->translate('ui_footer_version', 'Version'),
        ];

        return $this->renderPluginTemplate(
            'system_footer_status',
            $viewData,
            'blocks/system_footer_status.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /** @return array{0: string, 1: string} */
    private function resolveEnvBadge(string $appEnv): array
    {
        return match ($appEnv) {
            'dev', 'local' => ['DEV', 'bg-warning-subtle text-warning border border-warning-subtle'],
            'test', 'testing', 'qa' => ['TEST', 'bg-info-subtle text-info border border-info-subtle'],
            'stage', 'staging', 'uat', 'preprod' => ['STAGE', 'bg-purple-lt text-purple border border-purple-subtle'],
            'demo' => ['DEMO', 'bg-cyan-lt text-cyan border border-cyan-subtle'],
            default => ['PROD', 'bg-success-subtle text-success border border-success-subtle'],
        };
    }

    /** @return array{0: string, 1: string} */
    private function resolveTierBadge(string $tier): array
    {
        $desc = TierRegistry::descriptor($tier);
        $canonical = $desc !== null ? $desc->name : $tier;

        return match ($canonical) {
            'workspace' => [
                $this->translate('ui_footer_tier_workspace', 'WORKSPACE'),
                'bg-azure-lt text-azure border border-azure-subtle',
            ],
            'cms' => [
                $this->translate('ui_footer_tier_cms', 'CMS'),
                'bg-primary-lt text-primary border border-primary-subtle',
            ],
            'panel', '' => [
                $this->translate('ui_footer_tier_panel', 'PANEL'),
                'bg-indigo-lt text-indigo border border-indigo-subtle',
            ],
            default => $desc !== null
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
}
