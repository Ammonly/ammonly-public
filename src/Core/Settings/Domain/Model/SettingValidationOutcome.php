<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Value Object representing the result of validating and normalizing a setting parameter value.
 *
 * @package App\Core\Settings\Domain\Model
 */
final readonly class SettingValidationOutcome
{
    public function __construct(
        public bool   $isValid,
        public string $normalizedValue,
        public string $errorCode = '',
        public string $errorMessage = '',
    ) {
    }

    /**
     * Creates a valid outcome carrying the normalized persistence value.
     */
    public static function valid(string $normalizedValue): self
    {
        return new self(true, $normalizedValue);
    }

    /**
     * Creates an invalid outcome carrying a machine code and human-readable error message.
     */
    public static function invalid(string $errorCode, string $errorMessage): self
    {
        return new self(false, '', $errorCode, $errorMessage);
    }
}
