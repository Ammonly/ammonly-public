<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for updating currency attributes (`PUT /api/v1/currencies/{code}`).
 */
final readonly class CurrencyUpdateDto
{
    public function __construct(
        #[Length(max: 128, skipOnEmpty: true)]
        public ?string $name = null,
        #[Length(max: 8, skipOnEmpty: true)]
        public ?string $symbol = null,
        #[Data('exchange_rate')]
        #[Number(min: 0.00000001, skipOnEmpty: true)]
        public ?float $exchangeRate = null,
        #[Data('is_active')]
        public ?bool $isActive = null,
        #[Data('is_base')]
        public ?bool $isBase = null,
        #[Data('sort_order')]
        #[Number(min: 0, max: 9999, skipOnEmpty: true)]
        public ?int $sortOrder = null,
        public string $tier = ''
    ) {
    }
}
