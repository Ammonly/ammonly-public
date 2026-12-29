<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyCreateDto;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyStatusUpdateDto;
use App\Modules\Panel\Finance\Currencies\Domain\Model\Currency;
use App\Modules\Panel\Finance\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Panel\Finance\Currencies\Infrastructure\Repository\SqlCurrencyRepository;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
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

    /**
     * @return array{
     *     currencies: array<int, Currency>,
     *     rate_history: array<int, array<string, mixed>>,
     *     base_currency: ?Currency,
     *     base_code: string,
     *     rate_table_no: string,
     *     effective_date: string,
     *     active_integration: array{driver: string, name: string, api_url: string, source_label: string}|null,
     *     selected_tier: string,
     *     is_panel_host: bool
     * }
     */
    public function getManagementOverview(?string $requestedTier = null): array
    {
        $scope = $this->resolve($requestedTier, true);
        $currencies = $scope['repository']->findAll();
        $rateHistory = $scope['repository']->getAllRateHistory(50);

        $baseCurrency = null;
        $latestRateTable = null;
        $latestEffectiveDate = null;
        foreach ($currencies as $curr) {
            if ($curr->isBase()) {
                $baseCurrency = $curr;
            }
            if (!$curr->isBase() && $curr->getRateTableNo() !== null && $latestRateTable === null) {
                $latestRateTable = $curr->getRateTableNo();
                $latestEffectiveDate = $curr->getEffectiveDate();
            }
        }

        return [
            'currencies'         => $currencies,
            'rate_history'       => $rateHistory,
            'base_currency'      => $baseCurrency,
            'base_code'          => $baseCurrency?->getCode() ?? '',
            'rate_table_no'      => $latestRateTable ?? '-',
            'effective_date'     => $latestEffectiveDate ?? '-',
            'active_integration' => $scope['integration'],
            'selected_tier'      => $scope['tier'],
            'is_panel_host'      => $scope['is_panel_host'],
        ];
    }

    public function createCurrency(CurrencyCreateDto $dto): void
    {
        $scope = $this->resolve($dto->tier !== '' ? $dto->tier : null, true);
        $code = strtoupper(trim($dto->code));
        if ($scope['repository']->findByCode($code) !== null) {
            return;
        }
        $symbol = trim($dto->symbol) !== '' ? trim($dto->symbol) : $code;
        $currency = new Currency(
            id: null,
            code: $code,
            name: trim($dto->name),
            symbol: $symbol,
            exchangeRate: round(max(0.00000001, $dto->exchangeRate), 8),
            rateTableNo: null,
            effectiveDate: date('Y-m-d'),
            isBase: false,
            isActive: $dto->isActive,
            sortOrder: max(0, $dto->sortOrder)
        );
        $scope['repository']->save($currency);
        if ($dto->isBase) {
            $scope['repository']->setBaseCurrency($code);
        }
    }

    public function setBaseCurrency(CurrencyStatusUpdateDto $dto): void
    {
        $scope = $this->resolve($dto->tier !== '' ? $dto->tier : null, true);
        $code = strtoupper(trim($dto->code));
        if ($code !== '') {
            $scope['repository']->setBaseCurrency($code);
        }
    }

    public function updateCurrencyStatus(CurrencyStatusUpdateDto $dto): void
    {
        $scope = $this->resolve($dto->tier !== '' ? $dto->tier : null, true);
        $code = strtoupper(trim($dto->code));
        if ($code !== '') {
            $scope['repository']->updateStatus($code, $dto->isActive);
        }
    }

    public function deleteCurrency(CurrencyStatusUpdateDto $dto): void
    {
        $scope = $this->resolve($dto->tier !== '' ? $dto->tier : null, true);
        $code = strtoupper(trim($dto->code));
        if ($dto->id > 0) {
            $scope['repository']->delete($dto->id);
        } elseif ($code !== '') {
            $scope['repository']->deleteByCode($code);
        }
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
            return AppTier::tryFromPrefix($ownPrefix) ?? AppTier::controlPlane();
        }

        $cleanExplicit = ($requestedTier !== null && trim($requestedTier) !== '')
            ? strtolower(trim($requestedTier))
            : null;
        $candidate = $persistSessionSelection
            ? strtolower(trim(SystemLevelResolver::resolveEffectiveLevel(
                $cleanExplicit,
                AppTier::controlPlane()->prefix()
            )))
            : $cleanExplicit;

        return $candidate !== null
            ? (AppTier::tryFromProfile($candidate) ?? AppTier::controlPlane())
            : AppTier::controlPlane();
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
