<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Panel\Finance\Taxes\Application\DTO\CalculateDocumentRequest;
use App\Modules\Panel\Finance\Taxes\Application\DTO\TaxEngineSettingsDto;
use App\Modules\Panel\Finance\Taxes\Application\DTO\TaxGroupDto;
use App\Modules\Panel\Finance\Taxes\Application\DTO\TaxRateDto;
use App\Modules\Panel\Finance\Taxes\Application\DTO\TaxRuleDto;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxGroup;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxGroupItem;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRule;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxGroupRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxRateRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxRuleRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxSettingsRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Service\TaxDeterminationMatrix;
use App\Modules\Panel\Finance\Taxes\Domain\Service\TaxEngine;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\DocumentTaxSummary;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingStrategy;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxCalculationMode;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxRateClass;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxStatus;
use InvalidArgumentException;

/**
 * Application Service for managing tax domain operations and calculations.
 */
final readonly class TaxApplicationService
{
    /**
     * TaxApplicationService constructor.
     */
    public function __construct(
        private TaxRateRepositoryInterface $taxRateRepo,
        private TaxGroupRepositoryInterface $taxGroupRepo,
        private TaxRuleRepositoryInterface $taxRuleRepo,
        private TaxEngine $taxEngine,
        private TaxDeterminationMatrix $determinationMatrix,
        private ?TaxSettingsRepositoryInterface $settingsRepo = null,
    ) {
    }

    /**
     * @return array{
     *     default_price_mode: string,
     *     wht_enabled: bool,
     *     rounding_strategy: string,
     *     math_rounding_mode: string
     * }
     */
    public function getEngineSettings(): array
    {
        if ($this->settingsRepo !== null) {
            return $this->settingsRepo->loadSettings();
        }
        $priceMode = RuntimeSettingResolver::getString('tax_default_price_mode');
        $strategy = RuntimeSettingResolver::getString('tax_rounding_strategy');
        $mathMode = RuntimeSettingResolver::getString('tax_math_rounding_mode');

        return [
            'default_price_mode' => in_array($priceMode, ['exclusive', 'inclusive'], true) ? $priceMode : 'exclusive',
            'wht_enabled'        => RuntimeSettingResolver::getBool('tax_wht_enabled', default: true),
            'rounding_strategy'  => in_array($strategy, ['line_level', 'header_level'], true)
                ? $strategy : 'line_level',
            'math_rounding_mode' => in_array($mathMode, ['half_up', 'half_even'], true) ? $mathMode : 'half_up',
        ];
    }

    public function saveEngineSettings(TaxEngineSettingsDto $dto): bool
    {
        return $this->settingsRepo !== null && $this->settingsRepo->saveSettings($dto->toSettingsArray());
    }

    /**
     * List all tax rates.
     *
     * @param array<string, mixed> $filters
     * @return TaxRate[]
     */
    public function getTaxRates(array $filters = []): array
    {
        return $this->taxRateRepo->findAll($filters);
    }

    /**
     * Find single tax rate by ID.
     */
    public function getTaxRate(int $id): ?TaxRate
    {
        return $this->taxRateRepo->findById($id);
    }

    /**
     * Save tax rate from DTO.
     */
    public function saveTaxRate(TaxRateDto $dto, int $owner = 1): TaxRate
    {
        if ($dto->taxCode === '' || $dto->taxName === '') {
            throw new InvalidArgumentException('Tax code and name are required.');
        }
        if (!is_finite($dto->ratePercent) || $dto->ratePercent < 0.0 || $dto->ratePercent > 100.0) {
            throw new InvalidArgumentException('Tax rate percent must be between 0 and 100.');
        }
        $calcMode = TaxCalculationMode::tryFrom($dto->calculationMode);
        $taxStatus = TaxStatus::tryFrom($dto->taxStatus);
        $taxClass = TaxRateClass::tryNormalize($dto->taxClass);
        if ($calcMode === null || $taxStatus === null || $taxClass === null) {
            throw new InvalidArgumentException('Invalid tax calculation mode, status, or class.');
        }
        $cc = $dto->countryCode !== null ? strtoupper(trim($dto->countryCode)) : '';
        if ($cc !== '' && preg_match('/^[A-Z]{2}$/', $cc) !== 1) {
            throw new InvalidArgumentException('Country code must be a 2-letter ISO code.');
        }

        $taxRate = new TaxRate(
            id: ($dto->id !== null && $dto->id > 0) ? $dto->id : null,
            taxCode: $dto->taxCode,
            taxName: $dto->taxName,
            ratePercent: $dto->ratePercent,
            calculationMode: $calcMode,
            taxStatus: $taxStatus,
            legalExemptionNote: $dto->legalExemptionNote,
            fiscalCode: $dto->fiscalCode,
            isDefault: $dto->isDefault,
            isActive: $dto->isActive,
            owner: max(1, $owner),
            taxClass: $taxClass,
            countryCode: $cc !== '' ? $cc : null,
        );

        return $this->taxRateRepo->save($taxRate);
    }

    /**
     * Delete tax rate by ID.
     */
    public function deleteTaxRate(int $id): bool
    {
        return $this->taxRateRepo->delete($id);
    }

    /**
     * List all tax groups.
     *
     * @param array<string, mixed> $filters
     * @return TaxGroup[]
     */
    public function getTaxGroups(array $filters = []): array
    {
        return $this->taxGroupRepo->findAll($filters);
    }

    /**
     * Find tax group by ID.
     */
    public function getTaxGroup(int $id): ?TaxGroup
    {
        return $this->taxGroupRepo->findById($id);
    }

    /**
     * Save tax group from DTO.
     */
    public function saveTaxGroup(TaxGroupDto $dto, int $owner = 1): TaxGroup
    {
        if ($dto->groupCode === '' || $dto->groupName === '') {
            throw new InvalidArgumentException('Group code and name are required.');
        }

        $group = new TaxGroup(
            id: $dto->id,
            groupCode: $dto->groupCode,
            groupName: $dto->groupName,
            description: $dto->description,
            isActive: $dto->isActive,
            items: [],
            owner: $owner,
        );

        $savedGroup = $this->taxGroupRepo->save($group);
        $groupId = $savedGroup->id ?? 0;

        $items = [];
        foreach ($dto->items as $itemData) {
            $items[] = new TaxGroupItem(
                id: null,
                taxGroupId: $groupId,
                taxRateId: $itemData['tax_rate_id'],
                sequenceOrder: $itemData['sequence_order'] ?? 1,
                isCompound: $itemData['is_compound'] ?? false
            );
        }

        $savedGroup->items = $items;

        return $this->taxGroupRepo->save($savedGroup);
    }

    /**
     * Delete tax group by ID.
     */
    public function deleteTaxGroup(int $id): bool
    {
        return $this->taxGroupRepo->delete($id);
    }

    /**
     * List all tax determination rules.
     *
     * @param array<string, mixed> $filters
     * @return TaxRule[]
     */
    public function getTaxRules(array $filters = []): array
    {
        return $this->taxRuleRepo->findAll($filters);
    }

    /**
     * Find single tax rule by ID.
     */
    public function getTaxRule(int $id): ?TaxRule
    {
        return $this->taxRuleRepo->findById($id);
    }

    /**
     * Save tax rule from DTO.
     */
    public function saveTaxRule(TaxRuleDto $dto, int $owner = 1): TaxRule
    {
        if ($dto->ruleName === '' || $dto->targetTaxRateId <= 0) {
            throw new InvalidArgumentException('Rule name and target tax rate are required.');
        }

        $rule = new TaxRule(
            id: $dto->id,
            ruleName: $dto->ruleName,
            priority: $dto->priority,
            customerType: $dto->customerType,
            geoZone: $dto->geoZone,
            itemType: $dto->itemType,
            targetTaxRateId: $dto->targetTaxRateId,
            isActive: $dto->isActive,
            owner: $owner,
        );

        return $this->taxRuleRepo->save($rule);
    }

    /**
     * Delete tax rule by ID.
     */
    public function deleteTaxRule(int $id): bool
    {
        return $this->taxRuleRepo->delete($id);
    }

    /**
     * Calculate and simulate document taxes based on requested parameters and determination rules.
     */
    public function calculateDocument(CalculateDocumentRequest $request): DocumentTaxSummary
    {
        $defaultRate = $this->taxRateRepo->findDefault();
        $activeRules = $this->taxRuleRepo->findAllActive();

        $items = [];
        foreach ($request->items as $rawItem) {
            $taxRate = $this->resolveItemTaxRate($rawItem, $request, $activeRules, $defaultRate);
            $items[] = [
                'unit_price' => $rawItem['unit_price'],
                'quantity' => $rawItem['quantity'],
                'discount' => $rawItem['discount'] ?? 0.0,
                'tax_rate' => $taxRate,
                'cost_price' => $rawItem['cost_price'] ?? null,
            ];
        }

        $shippingTaxRate = ($request->shippingTaxRateId !== null && $request->shippingTaxRateId > 0)
            ? $this->taxRateRepo->findById($request->shippingTaxRateId)
            : $defaultRate;

        $cfg = $this->getEngineSettings();
        $rawStrategy = $request->roundingStrategy !== '' ? $request->roundingStrategy : $cfg['rounding_strategy'];
        $rawMethod = $request->roundingMethod !== '' ? $request->roundingMethod : $cfg['math_rounding_mode'];
        $strategy = RoundingStrategy::tryFrom($rawStrategy) ?? RoundingStrategy::LINE_LEVEL;
        $method = RoundingMethod::tryFrom($rawMethod) ?? RoundingMethod::HALF_UP;

        return $this->taxEngine->calculateDocument(
            items: $items,
            globalDiscount: $request->globalDiscount,
            shippingNet: $request->shippingNet,
            shippingTaxRate: $shippingTaxRate,
            returnableDeposits: $request->returnableDeposits,
            strategy: $strategy,
            method: $method
        );
    }

    /**
     * Resolve appropriate TaxRate for a specific line item.
     *
     * @param array<string, mixed> $rawItem
     */
    private function findExplicitItemTaxRate(array $rawItem): ?TaxRate
    {
        if (!empty($rawItem['tax_rate_id'])) {
            $found = $this->taxRateRepo->findById((int) $rawItem['tax_rate_id']);
            if ($found !== null) {
                return $found;
            }
        }

        if (!empty($rawItem['tax_code'])) {
            return $this->taxRateRepo->findByCode((string) $rawItem['tax_code']);
        }

        return null;
    }

    private function resolveItemTaxRate(
        array $rawItem,
        CalculateDocumentRequest $request,
        array $activeRules,
        ?TaxRate $defaultRate
    ): TaxRate {
        $explicit = $this->findExplicitItemTaxRate($rawItem);
        if ($explicit !== null) {
            return $explicit;
        }

        $itemType = (string) ($rawItem['item_type'] ?? 'product');
        $determined = $this->determinationMatrix->determine(
            rules: $activeRules,
            customerType: $request->customerType,
            geoZone: $request->geoZone,
            itemType: $itemType,
            fallbackRate: $defaultRate
        );

        return $determined ?? $defaultRate ?? new TaxRate(
            id: null,
            taxCode: 'EXEMPT',
            taxName: 'Tax Exempt / Unconfigured (0%)',
            ratePercent: 0.0,
            calculationMode: TaxCalculationMode::EXCLUSIVE,
            taxStatus: TaxStatus::EXEMPT
        );
    }
}
