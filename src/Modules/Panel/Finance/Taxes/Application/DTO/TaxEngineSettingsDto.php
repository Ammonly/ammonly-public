<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;

/**
 * Validated Data Transfer Object for Tax Engine calculation and rounding settings (`#694`).
 */
final readonly class TaxEngineSettingsDto
{
    public bool $whtEnabled;

    public function __construct(
        #[Data('default_price_mode')]
        #[In(['exclusive', 'inclusive'], strict: true, message: 'Invalid default price mode.')]
        public string $defaultPriceMode = 'exclusive',
        #[Data('rounding_strategy')]
        #[In(['line_level', 'header_level'], strict: true, message: 'Invalid rounding strategy.')]
        public string $roundingStrategy = 'line_level',
        #[Data('math_rounding_mode')]
        #[In(['half_up', 'half_even'], strict: true, message: 'Invalid mathematical rounding mode.')]
        public string $mathRoundingMode = 'half_up',
        #[Data('wht_enabled')]
        mixed $whtEnabled = false,
    ) {
        $this->whtEnabled = match (true) {
            is_bool($whtEnabled) => $whtEnabled,
            is_int($whtEnabled), is_float($whtEnabled) => ((int) $whtEnabled) === 1,
            is_string($whtEnabled) => in_array(strtolower(trim($whtEnabled)), ['1', 'true', 'yes', 'on'], true),
            default => false,
        };
    }

    /**
     * @return array{
     *     default_price_mode: string,
     *     wht_enabled: bool,
     *     rounding_strategy: string,
     *     math_rounding_mode: string
     * }
     */
    public function toSettingsArray(): array
    {
        return [
            'default_price_mode' => $this->defaultPriceMode,
            'wht_enabled'        => $this->whtEnabled,
            'rounding_strategy'  => $this->roundingStrategy,
            'math_rounding_mode' => $this->mathRoundingMode,
        ];
    }
}
