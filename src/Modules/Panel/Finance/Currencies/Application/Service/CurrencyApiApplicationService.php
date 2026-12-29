<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyCreateDto;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyUpdateDto;
use App\Modules\Panel\Finance\Currencies\Domain\Model\Currency;
use App\Modules\Panel\Finance\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service orchestrating tier-scoped Currency REST API queries and mutations.
 *
 * @package App\Modules\Panel\Finance\Currencies\Application\Service
 * @phpstan-type ResolvedScopeSummary array{
 *     tier: string,
 *     prefix: string,
 *     is_panel_host: bool,
 *     integration: array{driver: string, name: string, api_url: string, source_label: string}|null
 * }
 */
final readonly class CurrencyApiApplicationService
{
    public function __construct(
        private CurrencyTierScopeResolver $scopeResolver,
    ) {
    }

    public static function fromControllerArgs(
        object $currencySource,
        ?CurrencySyncServiceInterface $syncService = null,
        ?CurrencyTierScopeResolver $scopeResolver = null,
    ): self {
        if ($currencySource instanceof self) {
            return $currencySource;
        }
        $resolvedScope = $scopeResolver
            ?? ($currencySource instanceof CurrencyTierScopeResolver ? $currencySource : null);
        if ($resolvedScope !== null) {
            return new self($resolvedScope);
        }
        if (!$currencySource instanceof CurrencyRepositoryInterface || $syncService === null) {
            throw new InvalidArgumentException('Valid currency repository and sync service are required.');
        }

        return new self(new CurrencyTierScopeResolver($currencySource, $syncService));
    }

    /**
     * @return array{
     *     tier: string,
     *     prefix: string,
     *     integration: array<string, string>|null,
     *     entities: array<int, Currency>
     * }
     */
    public function listCurrencies(?string $requestedTier, bool $onlyActive): array
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);
        $entities = $onlyActive ? $scope['repository']->findActive() : $scope['repository']->findAll();

        return [
            'tier'        => $scope['tier'],
            'prefix'      => $scope['prefix'],
            'integration' => $scope['integration'],
            'entities'    => $entities,
        ];
    }

    /**
     * @return array{tier: string, prefix: string, currency: ?Currency}
     */
    public function findCurrency(?string $requestedTier, string $code): array
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);

        return [
            'tier'     => $scope['tier'],
            'prefix'   => $scope['prefix'],
            'currency' => $scope['repository']->findByCode($code),
        ];
    }

    /**
     * @return array{tier: string, data: mixed}
     */
    public function synchronizeRates(?string $requestedTier): array
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);

        return [
            'tier' => $scope['tier'],
            'data' => $scope['sync_service']->syncRates(),
        ];
    }

    public function resolveTierName(?string $requestedTier): string
    {
        return $this->scopeResolver->resolve($requestedTier, false)['tier'];
    }

    public function updateExchangeRate(?string $requestedTier, string $code, float $newRate, string $today): string
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);
        $scope['repository']->updateRate($code, $newRate, 'CUSTOM', $today);
        $scope['repository']->recordRateHistory($code, $newRate, 'CUSTOM', $today, 'MANUAL');

        return $scope['tier'];
    }

    /**
     * @return array{tier: string, currency: Currency}
     */
    public function createCurrency(?string $requestedTier, string $code, CurrencyCreateDto $dto): array
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);
        $symbol = trim($dto->symbol) !== '' ? trim($dto->symbol) : $code;
        $currency = Currency::createNew(
            $code,
            $dto->name,
            $symbol,
            $dto->exchangeRate,
            $dto->isActive,
            $dto->sortOrder
        );
        $scope['repository']->save($currency);
        if ($dto->isBase) {
            $currency = $scope['repository']->setBaseCurrency($code) ?? $currency;
        }

        return ['tier' => $scope['tier'], 'currency' => $currency];
    }

    /**
     * @return array{tier: string, currency: Currency}
     */
    public function updateCurrency(
        ?string $requestedTier,
        string $resolvedCode,
        Currency $currency,
        CurrencyUpdateDto $dto,
    ): array {
        $scope = $this->scopeResolver->resolve($requestedTier, false);
        $currency->applyMetadataUpdates($dto->name, $dto->symbol, $dto->exchangeRate, $dto->isActive, $dto->sortOrder);
        $scope['repository']->save($currency);
        if ($dto->isBase === true && !$currency->isBase()) {
            $currency = $scope['repository']->setBaseCurrency($resolvedCode) ?? $currency;
        }

        return ['tier' => $scope['tier'], 'currency' => $currency];
    }

    /**
     * @return array{tier: string, currency: ?Currency}
     */
    public function setBaseCurrency(?string $requestedTier, string $resolvedCode): array
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);

        return [
            'tier'     => $scope['tier'],
            'currency' => $scope['repository']->setBaseCurrency($resolvedCode),
        ];
    }

    /**
     * @return array{tier: string, currency: Currency}
     */
    public function updateCurrencyStatus(
        ?string $requestedTier,
        string $resolvedCode,
        Currency $existing,
        bool $isActive,
    ): array {
        $scope = $this->scopeResolver->resolve($requestedTier, false);
        $updated = $scope['repository']->updateStatus($resolvedCode, $isActive);

        return [
            'tier'     => $scope['tier'],
            'currency' => $updated ?? $existing,
        ];
    }

    public function deleteCurrencyByCode(?string $requestedTier, string $resolvedCode): string
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);
        $scope['repository']->deleteByCode($resolvedCode);

        return $scope['tier'];
    }

    /**
     * @return array{tier: string, data: array<int, array<string, mixed>>}
     */
    public function getHistory(?string $requestedTier, string $resolvedCode, int $limit): array
    {
        $scope = $this->scopeResolver->resolve($requestedTier, false);
        $data = $resolvedCode !== ''
            ? $scope['repository']->getRateHistory($resolvedCode, $limit)
            : $scope['repository']->getAllRateHistory($limit);

        return ['tier' => $scope['tier'], 'data' => $data];
    }
}
