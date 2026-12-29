<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable result of FA(3) tax bucket aggregation, NBP currency conversion, and MPP evaluation.
 */
final readonly class InvoiceTaxSummaryResult
{
    /**
     * @param list<array<string, mixed>>                 $calculatedLines
     * @param array<string, array<string, string>>       $rateBuckets     Indexed by FA(3) rate bucket key
     * @param array<string, string>                      $fa3SummaryNodes Direct FA(3) node map (net_23 => '100.00')
     */
    public function __construct(
        public string $subtotalNet,
        public string $discountTotal,
        public string $taxTotal,
        public string $taxTotalPln,
        public string $grandTotalGross,
        public string $payableAfterAdvancesGross,
        public bool $requiresSplitPaymentMpp,
        public array $calculatedLines,
        public array $rateBuckets,
        public array $fa3SummaryNodes,
    ) {
    }
}
