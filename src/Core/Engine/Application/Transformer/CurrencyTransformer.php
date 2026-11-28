<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Format\Application\Service\FinancialCalculationService;
use App\Core\Format\Application\Service\UserNumberFormatService;

/**
 * Currency Amount UiType Transformer.
 *
 * Handles UiTypes: currency_amount, currency, 3001.
 * Preserves exact arbitrary-precision DECIMAL values via Brick\Math without IEEE-754 float casts.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class CurrencyTransformer implements UiTypeTransformerInterface
{
    /** @var list<string> Supported UiType names. */
    private const array SUPPORTED = ['currency_amount', 'currency', '3001'];

    public function __construct(
        private readonly ?UserNumberFormatService $formatService = null,
    ) {
    }

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        $settings = $this->formatService?->getActiveSettings();
        $decimalSep = $settings !== null ? $settings->getActualDecimalSeparator() : '.';
        $thousandsSep = $settings !== null ? $settings->getActualThousandsSeparator() : ' ';
        $amount = is_int($rawValue) || is_float($rawValue) ? $rawValue : (string) $rawValue;
        $normalized = FinancialCalculationService::normalize($amount, 2, $settings);

        return self::formatExactDecimal($normalized, $decimalSep, $thousandsSep);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $settings = $this->formatService?->getActiveSettings();

        return FinancialCalculationService::normalize((string) $inputValue, 2, $settings);
    }

    private static function formatExactDecimal(
        string $normalized,
        string $decimalSep,
        string $thousandsSep,
    ): string {
        $isNegative = str_starts_with($normalized, '-');
        $unsigned = $isNegative ? substr($normalized, 1) : $normalized;
        $parts = explode('.', $unsigned, 2);
        $intPart = $parts[0];
        $fracPart = $parts[1] ?? '00';

        $groupedInt = ($thousandsSep === '' || strlen($intPart) <= 3)
            ? $intPart
            : strrev(implode($thousandsSep, str_split(strrev($intPart), 3)));

        return ($isNegative ? '-' : '') . $groupedInt . $decimalSep . $fracPart;
    }
}
