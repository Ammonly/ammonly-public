<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;

/**
 * Data Transfer Object for setting updates.
 *
 * Encapsulates setting scalar value payload with Yii3 validation rules while allowing
 * explicit empty strings for optional parameters (validated downstream by SettingValueValidator).
 *
 * @package App\Core\Settings\Application\Dto
 */
final class UpdateSettingDto
{
    #[Callback(method: 'validateValueProvided')]
    public string|int|float|bool|null $value = null;

    #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'], skipOnEmpty: true)]
    #[Length(max: 32, skipOnEmpty: true)]
    public ?string $tier = null;

    public function __construct(
        string|int|float|bool|null $value = null,
        ?string $tier = null,
    ) {
        $this->value = $value;
        $this->tier = $tier;
    }

    /**
     * Validates that a scalar value field was explicitly supplied in the request payload
     * and does not exceed maximum raw payload length.
     */
    public function validateValueProvided(): Result
    {
        $result = new Result();
        if ($this->value === null) {
            $result->addError('Setting value is required.');
            return $result;
        }

        if (mb_strlen($this->normalizedRawValue()) > 4096) {
            $result->addError('Setting value must not exceed 4096 characters.');
        }

        return $result;
    }

    /**
     * Converts scalar payload (string, bool, int, float) into a canonical raw string for domain validation.
     */
    public function normalizedRawValue(): string
    {
        if (is_bool($this->value)) {
            return $this->value ? '1' : '0';
        }

        return (string) ($this->value ?? '');
    }
}
