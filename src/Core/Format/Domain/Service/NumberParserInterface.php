<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Domain\Model\UserNumberFormatSettings;

/**
 * Domain Service Contract for parsing untrusted user numeric input into canonical machine-readable values.
 *
 * @package App\Core\Format\Domain\Service
 */
interface NumberParserInterface
{
    /**
     * Parses arbitrary formatted number string into canonical database format ('1234.50' or '-1234.50').
     *
     * Handles non-breaking spaces, apostrophes, commas, dots, parenthesized negative notation, and currency symbols.
     *
     * @param mixed $inputValue Untrusted user input.
     * @param UserNumberFormatSettings|null $settings Optional explicit formatting settings.
     * @return string|null Canonical numeric string, or null if input is empty or invalid.
     */
    public function parseToCanonical(mixed $inputValue, ?UserNumberFormatSettings $settings = null): ?string;

    /**
     * Parses input into PHP float.
     *
     * @param mixed $inputValue Untrusted user input.
     * @param UserNumberFormatSettings|null $settings Optional explicit formatting settings.
     * @return float|null Parsed float value, or null.
     */
    public function parseFloat(mixed $inputValue, ?UserNumberFormatSettings $settings = null): ?float;

    /**
     * Parses input into PHP integer.
     *
     * @param mixed $inputValue Untrusted user input.
     * @param UserNumberFormatSettings|null $settings Optional explicit formatting settings.
     * @return int|null Parsed int value, or null.
     */
    public function parseInt(mixed $inputValue, ?UserNumberFormatSettings $settings = null): ?int;
}
