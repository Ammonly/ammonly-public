<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Currencies\Infrastructure\Repository\SqlCurrencyRepository;
use App\Modules\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use PDO;

/**
 * Resolves tier-scoped Currency repositories, sync services, and integration status summaries
 * when Panel manages currencies across `panel`, `helpdesk`, `crm`, and `shop`.
 *
 * Strictly enforces unidirectional `Panel -> Workload Tiers` authority: workload tiers can
 * only access their own currency scope, whereas Panel can inspect and configure all 4 tiers.
 */
final readonly class CurrencyTierScopeResolver
{
    public function __construct(
        private CurrencyRepositoryInterface $defaultRepository,
        private CurrencySyncServiceInterface $defaultSyncService,
        private ?PDO $pdo = null,
        private ?string $activePrefix = null
    ) {
    }

    /**
     * @return array{
     *     tier: string,
     *     prefix: string,
     *     is_panel_host: bool,
     *     repository: CurrencyRepositoryInterface,
     *     sync_service: CurrencySyncServiceInterface,
     *     integration: array{driver: string, name: string, api_url: string, source_label: string}|null
     * }
     */
    public function resolve(?string $requestedTier = null, bool $persistSessionSelection = false): array
    {
        $ownPrefix = $this->resolveOwnPrefix();
        $isPanelHost = $ownPrefix === AppTier::PREFIX_PANEL;
        $targetTier = $this->resolveTargetAppTier($ownPrefix, $isPanelHost, $requestedTier, $persistSessionSelection);
        $targetPrefix = $targetTier->prefix();

        $pdo = $this->resolvePdoForTier($targetTier);
        if ($targetPrefix === $ownPrefix || $pdo === null) {
            $integration = $pdo !== null
                ? (new TierExchangeRatesProviderResolver($pdo, $ownPrefix))->getActiveIntegrationSummary()
                : null;

            return [
                'tier'          => $targetTier->value,
                'prefix'        => $ownPrefix,
                'is_panel_host' => $isPanelHost,
                'repository'    => $this->defaultRepository,
                'sync_service'  => $this->defaultSyncService,
                'integration'   => $integration,
            ];
        }

        $repo = new SqlCurrencyRepository($pdo, $targetPrefix);
        $provider = new TierExchangeRatesProviderResolver($pdo, $targetPrefix);

        return [
            'tier'          => $targetTier->value,
            'prefix'        => $targetPrefix,
            'is_panel_host' => $isPanelHost,
            'repository'    => $repo,
            'sync_service'  => new CurrencySyncService($provider, $repo),
            'integration'   => $provider->getActiveIntegrationSummary(),
        ];
    }

    private function resolveOwnPrefix(): string
    {
        if ($this->activePrefix !== null && trim($this->activePrefix) !== '') {
            return trim($this->activePrefix);
        }
        if ($this->defaultRepository instanceof SqlCurrencyRepository) {
            return $this->defaultRepository->getTablePrefix();
        }

        return (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
    }

    private function resolveTargetAppTier(
        string $ownPrefix,
        bool $isPanelHost,
        ?string $requestedTier,
        bool $persistSessionSelection
    ): AppTier {
        if (!$isPanelHost) {
            return AppTier::tryFromPrefix($ownPrefix) ?? AppTier::panel();
        }

        $cleanExplicit = ($requestedTier !== null && trim($requestedTier) !== '')
            ? strtolower(trim($requestedTier))
            : null;
        $candidate = $persistSessionSelection
            ? strtolower(trim(SystemLevelResolver::resolveEffectiveLevel($cleanExplicit, AppTier::PREFIX_PANEL)))
            : $cleanExplicit;

        return $candidate !== null ? (AppTier::tryFromProfile($candidate) ?? AppTier::panel()) : AppTier::panel();
    }

    private function resolvePdoForTier(AppTier $targetTier): ?PDO
    {
        $basePdo = $this->pdo
            ?? ($this->defaultRepository instanceof SqlCurrencyRepository
                ? $this->defaultRepository->getUnderlyingPdo()
                : null);
        if ($basePdo === null) {
            return null;
        }
        if (
            (string) $basePdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                $targetTier, $basePdo, 'mod_currencies_records'
            )
        ) {
            return null;
        }

        return $basePdo;
    }
}
