<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator\Type;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use Brick\Math\BigDecimal;
use Exception;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Validates numeric and monetary UiType field values using Yii3 Validator and Brick\Math.
 *
 * Handles: integer_number (2001), decimal_number (2002), bigint_number (2003),
 * currency_amount (3001), star_rating (9001).
 *
 * @package App\Core\Engine\Application\Validator\Type
 */
final readonly class NumericUiTypeValidator
{
    private ValidatorInterface $validator;

    public function __construct(?ValidatorInterface $validator = null)
    {
        $this->validator = $validator ?? new Validator();
    }

    /**
     * Validates numeric field value.
     *
     * @param FieldMetadata $field Field metadata.
     * @param mixed         $value Value to validate.
     * @return string|null Error message or null if valid.
     */
    public function validate(FieldMetadata $field, mixed $value): ?string
    {
        return match ($field->uitypeName) {
            'integer_number', 'int', 'integer', 'id', '2001' => $this->validateInteger($field, $value),
            'bigint_number', 'bigint', '2003'                => $this->validateBigInt($field, $value),
            'decimal_number', 'decimal', '2002'              => $this->validateDecimal($field, $value),
            'currency_amount', 'currency', '3001'            => $this->validateCurrency($field, $value),
            'star_rating', 'rating', '9001'                  => $this->validateStarRating($field, $value),
            default => null,
        };
    }

    private function validateInteger(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Integer(min: -2147483648, max: 2147483647);
        $result = $this->validator->validate($value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a valid 32-bit integer number.', $field->label);
    }

    private function validateBigInt(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = trim((string) $value);
        if (!preg_match('/^-?\d{1,20}$/', $stringVal)) {
            return sprintf('Field "%s" must be a valid 64-bit integer number.', $field->label);
        }

        try {
            $dec = BigDecimal::of($stringVal);
            // Range check for signed 64-bit integer: -9223372036854775808 to 9223372036854775807
            $min = BigDecimal::of('-9223372036854775808');
            $max = BigDecimal::of('9223372036854775807');
            return ($dec->isLessThan($min) || $dec->isGreaterThan($max))
                ? sprintf('Field "%s" exceeds 64-bit integer capacity.', $field->label)
                : null;
        } catch (Exception) {
            return sprintf('Field "%s" contains an invalid big integer representation.', $field->label);
        }
    }

    private function validateDecimal(FieldMetadata $field, mixed $value): ?string
    {
        $clean = str_replace(["\xc2\xa0", ' '], '', trim((string) $value));
        $clean = str_replace(',', '.', $clean);

        $rule = new Number();
        $result = $this->validator->validate($clean, [$rule]);
        if (!$result->isValid()) {
            return sprintf('Field "%s" must be a valid decimal number.', $field->label);
        }

        try {
            BigDecimal::of($clean);
        } catch (Exception) {
            return sprintf('Field "%s" contains an invalid decimal value.', $field->label);
        }

        return null;
    }

    private function validateCurrency(FieldMetadata $field, mixed $value): ?string
    {
        $clean = str_replace(["\xc2\xa0", ' '], '', trim((string) $value));
        $clean = str_replace(',', '.', $clean);

        if (!is_numeric($clean)) {
            return sprintf('Field "%s" must be a valid monetary currency amount.', $field->label);
        }

        try {
            $dec = BigDecimal::of($clean);
            return $dec->getScale() > 4
                ? sprintf('Field "%s" cannot exceed 4 decimal places for currency.', $field->label)
                : null;
        } catch (Exception) {
            return sprintf('Field "%s" contains an invalid currency amount.', $field->label);
        }
    }

    private function validateStarRating(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Integer(min: 1, max: 5);
        $result = $this->validator->validate($value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a whole star rating between 1 and 5.', $field->label);
    }
}
