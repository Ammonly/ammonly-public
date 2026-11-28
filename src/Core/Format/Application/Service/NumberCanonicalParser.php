<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Domain\Model\UserNumberFormatSettings;

/**
 * Dedicated parser for normalizing localized numeric strings into canonical float strings.
 *
 * @package App\Core\Format\Application\Service
 */
final readonly class NumberCanonicalParser
{
    /**
     * Parses localized string into canonical numeric string (e.g. "-1234.56").
     *
     * @param mixed $inputValue Raw input string, int, float, or null.
     * @param UserNumberFormatSettings|null $settings Optional format settings for ambiguity resolution.
     * @return string|null Canonical numeric string, or null on parse failure.
     */
    public function parseToCanonical(mixed $inputValue, ?UserNumberFormatSettings $settings = null): ?string
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        if (is_int($inputValue) || is_float($inputValue)) {
            return (string) $inputValue;
        }

        return $this->parseStringValue(trim((string) $inputValue), $settings);
    }

    private function parseStringValue(string $str, ?UserNumberFormatSettings $settings): ?string
    {
        if ($str === '') {
            return null;
        }

        [$isNegative, $unsignedStr] = $this->extractSign($str);
        $cleaned = $this->cleanRawString($unsignedStr);
        $normalized = $cleaned !== null ? $this->normalizeSeparators($cleaned, $settings) : null;

        if ($normalized === null || !is_numeric($normalized)) {
            return null;
        }

        return $isNegative ? '-' . $normalized : $normalized;
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function extractSign(string $str): array
    {
        $isNegative = false;
        if (str_starts_with($str, '(') && str_ends_with($str, ')')) {
            $isNegative = true;
            $str = substr($str, 1, -1);
        } elseif (str_starts_with($str, '-')) {
            $isNegative = true;
            $str = substr($str, 1);
        } elseif (str_ends_with($str, '-')) {
            $isNegative = true;
            $str = substr($str, 0, -1);
        }

        return [$isNegative, $str];
    }

    private function cleanRawString(string $str): ?string
    {
        $stripped = str_replace(["\xC2\xA0", "\xE2\x80\xAF", ' ', "'"], '', $str);
        $cleaned = preg_replace('/[^\d.,]/', '', $stripped);
        return ($cleaned !== null && $cleaned !== '') ? $cleaned : null;
    }

    private function normalizeSeparators(string $str, ?UserNumberFormatSettings $settings): string
    {
        $lastDot = strrpos($str, '.');
        $lastComma = strrpos($str, ',');

        if ($lastDot !== false && $lastComma !== false) {
            $str = $this->resolveDualSeparators($str, $lastDot, $lastComma);
        } elseif ($lastComma !== false) {
            $str = $this->resolveSingleCommaSeparators($str, $lastComma, $settings);
        } elseif ($lastDot !== false) {
            $str = $this->resolveSingleDotSeparators($str, $lastDot, $settings);
        }

        return $str;
    }

    private function resolveDualSeparators(string $str, int $lastDot, int $lastComma): string
    {
        if ($lastDot > $lastComma) {
            return str_replace(',', '', $str);
        }

        return str_replace(',', '.', str_replace('.', '', $str));
    }

    private function resolveSingleCommaSeparators(
        string $str,
        int $lastComma,
        ?UserNumberFormatSettings $settings
    ): string {
        if (substr_count($str, ',') > 1) {
            return str_replace(',', '', $str);
        }

        if (
            $settings !== null
            && $settings->getActualDecimalSeparator() === '.'
            && $settings->getActualThousandsSeparator() === ','
        ) {
            $afterComma = strlen($str) - $lastComma - 1;
            if ($afterComma === 3 && $lastComma > 0) {
                return str_replace(',', '', $str);
            }
        }

        return str_replace(',', '.', $str);
    }

    private function resolveSingleDotSeparators(
        string $str,
        int $lastDot,
        ?UserNumberFormatSettings $settings
    ): string {
        if (substr_count($str, '.') > 1) {
            return str_replace('.', '', $str);
        }

        if (
            $settings !== null
            && $settings->getActualDecimalSeparator() === ','
            && $settings->getActualThousandsSeparator() === '.'
        ) {
            $afterDot = strlen($str) - $lastDot - 1;
            if ($afterDot === 3 && $lastDot > 0) {
                return str_replace('.', '', $str);
            }
        }

        return $str;
    }

    /**
     * Checks if canonical numeric string has significant non-zero decimal part.
     *
     * @param string $canonical Canonical numeric string.
     * @return bool True if value has non-zero decimals.
     */
    public function hasDecimalPart(string $canonical): bool
    {
        $pos = strpos($canonical, '.');
        if ($pos === false) {
            return false;
        }
        $decimals = rtrim(substr($canonical, $pos + 1), '0');
        return $decimals !== '';
    }
}
