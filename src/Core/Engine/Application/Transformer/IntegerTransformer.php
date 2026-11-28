<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Format\Application\Service\UserNumberFormatService;

/**
 * Integer Number UiType Transformer.
 *
 * Handles UiType: integer_number.
 * Read: formats integer with thousands separator according to user preferences.
 * Write: safely parses localized integer string to PHP int for safe PDO binding.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class IntegerTransformer implements UiTypeTransformerInterface
{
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
        return $uitypeName === 'integer_number';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        if ($this->formatService !== null) {
            return $this->formatService->formatInteger((int) $rawValue);
        }

        return number_format((int) $rawValue, 0, '.', ' ');
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        if (is_int($inputValue)) {
            return $inputValue;
        }

        return UserNumberFormatService::parseToInt($inputValue);
    }
}
