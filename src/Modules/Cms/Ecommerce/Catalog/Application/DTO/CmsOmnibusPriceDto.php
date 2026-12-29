<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object representing Omnibus Directive pricing compliance.
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Application\DTO
 */
final readonly class CmsOmnibusPriceDto
{
    /**
     * @param float $currentPriceGross Current effective gross price.
     * @param float|null $lowestPrice30DaysGross Lowest gross price in the 30 days prior to reduction.
     * @param bool $isDiscounted True if current price is lower than regular reference price.
     * @param string|null $omnibusLabel Localized compliance label formatted for UI presentation.
     */
    public function __construct(
        public float $currentPriceGross,
        public ?float $lowestPrice30DaysGross,
        public bool $isDiscounted,
        public ?string $omnibusLabel = null
    ) {
    }
}
