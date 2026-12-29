<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for custom exchange rate overrides (`POST /api/v1/currencies/{code}/rate`).
 */
final readonly class CurrencyRateUpdateDto
{
    public function __construct(
        #[Data('exchange_rate')]
        #[Required]
        #[Number(min: 0.00000001, lessThanMinMessage: 'Invalid exchange rate value.')]
        public float $exchangeRate = 0.0,
        public string $tier = ''
    ) {
    }
}
