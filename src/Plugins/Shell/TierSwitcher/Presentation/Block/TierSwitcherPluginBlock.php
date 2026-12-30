<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\TierSwitcher\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Tier\Application\Service\AdminTierContextService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;

/**
 * Pure Configurable Tier Switcher Page Plugin (`sidebar-bottom` / `topbar` / `status` position).
 */
final readonly class TierSwitcherPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact', 'segmented_pills', 'portal_launcher'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveSwitcherVariant($options);
        $tiers = $this->isAuthorizedForCurrentSurface($options, $variant)
            ? $this->resolveVisibleTiers($options)
            : [];
        if ($tiers === []) {
            return '';
        }

        $activeTier = $this->resolveActiveTier($options, $tiers);
        $tierDtos = array_map(
            static fn(AppTier $t): array => [
                'value'   => $t->value,
                'id'      => $t->tierId(),
                'prefix'  => $t->prefix(),
                'label'   => $t->displayName(),
                'icon'    => $t->iconClass(),
                'route'   => $t->route(),
                'active'  => $t === $activeTier,
            ],
            $tiers
        );

        return $this->renderPluginTemplate(
            'tier_switcher',
            [
                ...$options,
                'variant'              => $variant,
                'switcher_tiers'       => $tiers,
                'switcher_active_tier' => $activeTier,
                'switcher_variant'     => $variant,
                'tier_items'           => $tierDtos,
                'active_tier_icon'     => $activeTier->iconClass(),
            ],
            'blocks/tier_switcher.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /** @param array<string, mixed> $options */
    private function isAuthorizedForCurrentSurface(array $options, string $variant): bool
    {
        if (
            $variant === 'portal_launcher'
            || !empty($options['allow_any_tier'])
            || isset($options['widget_id'])
            || isset($options['plugin_id'])
        ) {
            return true;
        }

        $profile = trim((string) ($options['app_profile'] ?? ''));
        $runtimeTier = $profile !== '' ? AppTier::tryFromProfile($profile) : AppTier::controlPlane();

        return $runtimeTier !== null && $runtimeTier->supportsMultiTierManagement();
    }

    /**
     * @param array<string, mixed> $options
     * @return list<AppTier>
     */
    private function resolveVisibleTiers(array $options): array
    {
        $params = $this->extractParams($options);
        $rawAllowed = $options['allowed_tiers'] ?? ($params['allowed_tiers'] ?? null);
        $allowedSlugs = [];
        if (is_string($rawAllowed) && trim($rawAllowed) !== '') {
            $allowedSlugs = array_values(array_filter(array_map(
                static fn(string $s): string => strtolower(trim($s)),
                explode(',', $rawAllowed)
            )));
        } elseif (is_array($rawAllowed)) {
            foreach ($rawAllowed as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') {
                    $allowedSlugs[] = strtolower(trim((string) $item));
                }
            }
        }

        $all = AppTier::cases();
        if ($allowedSlugs === []) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            static fn(AppTier $t): bool => in_array($t->value, $allowedSlugs, true)
                || in_array((string) $t->tierId(), $allowedSlugs, true)
        ));
    }

    /**
     * @param array<string, mixed> $options
     * @param list<AppTier>        $tiers
     */
    private function resolveActiveTier(array $options, array $tiers): AppTier
    {
        $explicitManaged = $this->resolveExplicitManagedOption($options);
        if ($explicitManaged !== null) {
            return $explicitManaged;
        }

        $profile = trim((string) ($options['app_profile'] ?? ''));
        $runtimeTier = $profile !== '' ? AppTier::tryFromProfile($profile) : null;
        $rawActive = trim((string) ($options['active_tier'] ?? ''));
        $explicitTier = $rawActive !== '' ? AppTier::tryFromProfile($rawActive) : null;

        if ($runtimeTier !== null && $runtimeTier->supportsMultiTierManagement()) {
            return $this->resolveControlPlaneManagedTier($runtimeTier, $explicitTier);
        }

        return $explicitTier ?? $runtimeTier ?? $tiers[0] ?? AppTier::controlPlane();
    }

    /** @param array<string, mixed> $options */
    private function resolveExplicitManagedOption(array $options): ?AppTier
    {
        foreach (['managed_tier', 'current_level'] as $managedKey) {
            $managedRaw = trim((string) ($options[$managedKey] ?? ''));
            $managedTier = $managedRaw !== '' ? AppTier::tryFromProfile($managedRaw) : null;
            if ($managedTier !== null) {
                return $managedTier;
            }
        }

        return null;
    }

    private function resolveControlPlaneManagedTier(AppTier $runtimeTier, ?AppTier $explicitTier): AppTier
    {
        if ($explicitTier !== null && $explicitTier !== $runtimeTier) {
            return $explicitTier;
        }
        $session = SecurityAndTemplateConfigurator::getActiveSession();

        return ($session !== null && $session->isActive())
            ? (new AdminTierContextService($session))->getActiveTier()
            : ($explicitTier ?? $runtimeTier);
    }

    /** @param array<string, mixed> $options */
    private function resolveSwitcherVariant(array $options): string
    {
        $params = $this->extractParams($options);
        $mode = strtolower(trim((string) ($options['mode'] ?? ($params['mode'] ?? ''))));
        if ($mode === 'portal_launcher') {
            return 'portal_launcher';
        }
        $merged = $options;
        $paramVariant = $params['display_variant'] ?? ($params['variant'] ?? null);
        if (!isset($merged['display_variant']) && !isset($merged['variant']) && $paramVariant !== null) {
            $merged['display_variant'] = $paramVariant;
        }

        return $this->resolveVariant($merged);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function extractParams(array $options): array
    {
        return JsonArrayHelper::decode($options['params'] ?? ($options['params_json'] ?? null));
    }
}
