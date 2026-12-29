<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for creating a currency (`POST /api/v1/currencies` and `/settings/currencies/add`).
 */
final readonly class CurrencyCreateDto
{
    public function __construct(
        #[Required]
        #[Regex(pattern: '/^[A-Za-z]{3}$/', message: 'Currency code must be 3 letters (ISO 4217).')]
        public string $code = '',
        #[Required]
        #[Length(min: 1, max: 128)]
        public string $name = '',
        #[Length(max: 8)]
        public string $symbol = '',
        #[Data('exchange_rate')]
        #[Number(min: 0.00000001)]
        public float $exchangeRate = 1.0,
        #[Data('is_active')]
        public bool $isActive = true,
        #[Data('is_base')]
        public bool $isBase = false,
        #[Data('sort_order')]
        #[Number(min: 0, max: 9999)]
        public int $sortOrder = 50,
        public string $tier = ''
    ) {
    }
}
