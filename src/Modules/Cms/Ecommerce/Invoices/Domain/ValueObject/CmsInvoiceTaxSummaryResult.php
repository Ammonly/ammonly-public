<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Invoices\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable BigDecimal-computed tax summary value object for CMS FA(3) structured e-Invoice generation.
 */
final readonly class CmsInvoiceTaxSummaryResult
{
    /**
     * @param list<array<string, mixed>> $calculatedLines
     * @param array<string, string>      $fa3SummaryNodes
     */
    public function __construct(
        public string $subtotalNet,
        public string $taxTotal,
        public string $grandTotalGross,
        public array $calculatedLines = [],
        public array $fa3SummaryNodes = [],
    ) {
    }

    public function withOverrideGross(string $grandTotalGross): self
    {
        return new self(
            subtotalNet: $this->subtotalNet,
            taxTotal: $this->taxTotal,
            grandTotalGross: $grandTotalGross,
            calculatedLines: $this->calculatedLines,
            fa3SummaryNodes: $this->fa3SummaryNodes,
        );
    }
}
