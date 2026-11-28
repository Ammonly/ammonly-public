<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Format\Application\Service\UserNumberFormatService;

/**
 * Big Integer (BIGINT) UiType Transformer.
 *
 * Handles UiType: bigint_number with exact 64-bit integer precision (zero IEEE-754 float casts
 * and zero PHP_INT_MAX clamping).
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class BigIntTransformer implements UiTypeTransformerInterface
{
    private const string BIGINT_PATTERN = '/^-?\d{1,20}$/D';

    public function __construct(
        private readonly ?UserNumberFormatService $formatService = null,
    ) {
    }

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'bigint_number';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        $normalized = $this->normalizeIntegerString($rawValue);
        if ($normalized === null) {
            return (string) $rawValue;
        }

        $separator = $this->formatService !== null
            ? $this->formatService->getActiveSettings()->getActualThousandsSeparator()
            : ' ';

        $isNegative = str_starts_with($normalized, '-');
        $digits = $isNegative ? substr($normalized, 1) : $normalized;
        $grouped = self::groupThousands($digits, $separator);

        return $isNegative ? '-' . $grouped : $grouped;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if (is_int($inputValue)) {
            return (string) $inputValue;
        }

        return (is_string($inputValue) && $inputValue !== '')
            ? $this->normalizeIntegerString($inputValue)
            : null;
    }

    private function normalizeIntegerString(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $cleaned = is_string($value) ? ltrim($this->stripGroupingCharacters(trim($value)), '+') : '';
        if (preg_match(self::BIGINT_PATTERN, $cleaned) !== 1) {
            return null;
        }

        $isNegative = str_starts_with($cleaned, '-');
        $digits = ltrim($isNegative ? substr($cleaned, 1) : $cleaned, '0');
        $formatted = '0';
        if ($digits !== '') {
            $formatted = $isNegative ? '-' . $digits : $digits;
        }

        return $formatted;
    }

    private function stripGroupingCharacters(string $raw): string
    {
        $stripped = str_replace(["\xC2\xA0", "\xE2\x80\xAF", ' ', "'"], '', $raw);
        if ($this->formatService !== null) {
            $sep = $this->formatService->getActiveSettings()->getActualThousandsSeparator();
            if ($sep !== '') {
                $stripped = str_replace($sep, '', $stripped);
            }
        }
        if (preg_match('/^-?\d{1,3}(?:,\d{3})+$/D', $stripped) === 1) {
            return str_replace(',', '', $stripped);
        }
        if (preg_match('/^-?\d{1,3}(?:\.\d{3})+$/D', $stripped) === 1) {
            return str_replace('.', '', $stripped);
        }

        return $stripped;
    }

    private static function groupThousands(string $digits, string $separator): string
    {
        if ($separator === '' || strlen($digits) <= 3) {
            return $digits;
        }

        return strrev(implode($separator, str_split(strrev($digits), 3)));
    }
}
