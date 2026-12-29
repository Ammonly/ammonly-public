<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRule;

/**
 * Domain Service for evaluating tax determination rules and resolving target tax rates.
 */
final class TaxDeterminationMatrix
{
    /**
     * Resolve the appropriate TaxRate based on transaction context.
     *
     * @param TaxRule[] $rules Active determination rules
     * @param string $customerType 'all', 'b2b', 'b2c'
     * @param string $geoZone 'domestic', 'eu_vat', 'eu_consumer', 'export_world'
     * @param string $itemType 'all', 'product', 'service', 'margin_goods'
     * @param TaxRate|null $fallbackRate Fallback tax rate if no rule matches
     * @return TaxRate|null
     */
    public function determine(
        array $rules,
        string $customerType,
        string $geoZone,
        string $itemType,
        ?TaxRate $fallbackRate = null,
    ): ?TaxRate {
        usort($rules, static fn(TaxRule $a, TaxRule $b): int => $a->priority <=> $b->priority);

        foreach ($rules as $rule) {
            if ($rule->matches($customerType, $geoZone, $itemType) && $rule->targetTaxRate !== null) {
                return $rule->targetTaxRate;
            }
        }

        return $fallbackRate;
    }
}
