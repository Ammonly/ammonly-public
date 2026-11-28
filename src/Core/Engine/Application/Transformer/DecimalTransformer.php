<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Format\Application\Service\UserNumberFormatService;

/**
 * Decimal Number UiType Transformer.
 *
 * Handles UiType: decimal_number.
 * Read: formats to 4 decimal places for display according to user preferences.
 * Write: safely parses localized input and casts to string with 4 decimal precision for DECIMAL DB type.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class DecimalTransformer implements UiTypeTransformerInterface
{
    /** @var int Decimal display precision. */
    private const int PRECISION = 4;

    /**
     * @param UserNumberFormatService|null $formatService Optional user number format service.
     */
    public function __construct(
        private readonly ?UserNumberFormatService $formatService = null
    ) {
    }

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'decimal_number';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        if ($this->formatService !== null) {
            return $this->formatService->formatNumber((float) $rawValue, self::PRECISION);
        }

        return number_format((float) $rawValue, self::PRECISION, '.', ' ');
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $parsed = UserNumberFormatService::parseToFloat($inputValue);
        return number_format($parsed, self::PRECISION, '.', '');
    }
}
