<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Tier\Application\Service\AdminTierContextService;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Pure Configurable Tier Switcher UI Plugin Block (`#1081 layout_widgets`).
 *
 * Completely tier-name agnostic: renders wherever an active `#1081` plugin record places it
 * (`sidebar-bottom`, `topbar`, `status`, `cpanel`), supporting `default`/`dropdown`, `compact`,
 * `segmented_pills`, and `portal_launcher` display variants plus optional `allowed_tiers` filtering.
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
        $enriched = [
            ...$options,
            'switcher_tiers' => $tiers,
            'switcher_active_tier' => $activeTier,
            'switcher_variant' => $variant,
        ];
        $rendered = $this->renderBlockTemplate('blocks/tier_switcher.twig', $enriched);

        return $rendered ?? match ($variant) {
            'segmented_pills' => $this->renderSegmentedPillsFallback($tiers, $activeTier),
            'portal_launcher' => $this->renderPortalLauncherFallback($tiers, $activeTier),
            default           => $this->renderDropdownFallback($tiers, $activeTier, $variant === 'compact'),
        };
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

        return $explicitTier
            ?? $runtimeTier
            ?? $tiers[0]
            ?? AppTier::controlPlane();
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
        return \App\Shared\Utils\JsonArrayHelper::decode($options['params'] ?? ($options['params_json'] ?? null));
    }

    /** @param list<AppTier> $tiers */
    private function renderDropdownFallback(array $tiers, AppTier $activeTier, bool $compact): string
    {
        $optsHtml = '';
        foreach ($tiers as $tier) {
            $sel = $tier === $activeTier ? ' selected' : '';
            $optsHtml .= sprintf(
                '<option value="%s" data-tier-id="%d" data-tier-prefix="%s"%s>%s</option>',
                $this->esc($tier->value),
                $tier->tierId(),
                $this->esc($tier->prefix()),
                $sel,
                $this->esc($tier->displayName())
            );
        }
        $cls = $compact
            ? 'form-select form-select-sm w-auto'
            : 'form-select form-select-sm sidebar-tier-select min-w-0';

        return sprintf(
            '<div class="sidebar-tier-switcher-wrap d-flex align-items-center gap-2 min-w-0">'
            . '<i class="%s text-secondary flex-shrink-0 sidebar-tier-icon" aria-hidden="true"></i>'
            . '<select id="sidebar-tier-switcher" class="%s" '
            . 'data-action="switch-admin-tier" title="Tier" aria-label="Tier">%s</select></div>',
            $this->esc($activeTier->iconClass()),
            $cls,
            $optsHtml
        );
    }

    /** @param list<AppTier> $tiers */
    private function renderSegmentedPillsFallback(array $tiers, AppTier $activeTier): string
    {
        $btns = '';
        foreach ($tiers as $tier) {
            $isActive = $tier === $activeTier;
            $cls = $isActive ? 'btn btn-sm btn-primary active' : 'btn btn-sm btn-ghost-secondary';
            $aria = $isActive ? 'aria-pressed="true"' : 'aria-pressed="false"';
            $btns .= sprintf(
                '<button type="button" class="%s" data-switch-tier="%s" data-tier-id="%d" %s>'
                . '<i class="%s me-1" aria-hidden="true"></i><span>%s</span></button>',
                $cls,
                $this->esc($tier->value),
                $tier->tierId(),
                $aria,
                $this->esc($tier->iconClass()),
                $this->esc($tier->displayName())
            );
        }

        return '<div class="d-inline-flex align-items-center gap-1 ammonly-plugin-tier-pills" role="group" '
            . 'aria-label="Tier Switcher">' . $btns . '</div>';
    }

    /** @param list<AppTier> $tiers */
    private function renderPortalLauncherFallback(array $tiers, AppTier $activeTier): string
    {
        $links = '';
        foreach ($tiers as $tier) {
            $isActive = $tier === $activeTier;
            $cls = $isActive ? 'btn btn-sm btn-outline-primary active' : 'btn btn-sm btn-ghost-secondary';
            $aria = $isActive ? ' aria-current="page"' : '';
            $links .= sprintf(
                '<a href="%s" class="%s"%s>'
                . '<i class="%s me-1" aria-hidden="true"></i><span>%s</span></a>',
                $this->esc($tier->route()),
                $cls,
                $aria,
                $this->esc($tier->iconClass()),
                $this->esc($tier->displayName())
            );
        }

        return '<nav class="d-inline-flex align-items-center gap-1 ammonly-plugin-tier-portals" '
            . 'aria-label="Tier Portals">' . $links . '</nav>';
    }
}
