<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Contract for CSV/XLSX import validation and normalization of a single UiType.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface UiTypeImportValueValidatorInterface
{
    /**
     * Validates and normalizes a non-empty raw string value during data import.
     *
     * @param string        $value Sanitized non-empty raw string value.
     * @param FieldMetadata $field Target field metadata contract.
     * @return array{valid: bool, value: mixed, error: string|null} Validation result tuple.
     */
    public function validateAndNormalize(string $value, FieldMetadata $field): array;
}
