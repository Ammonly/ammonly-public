<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Validation Domain Exception.
 *
 * Thrown by UniversalValidationEngine when one or more field values
 * fail validation rules. Carries a structured error map for API responses.
 *
 * @package App\Core\Engine\Domain\Exception
 */
final class ValidationException extends RuntimeException
{
    /**
     * ValidationException constructor.
     *
     * @param array<string, string> $errors Map of field_key => error message.
     */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('Validation failed: ' . implode('; ', $errors));
    }

    /**
     * Returns the full error map keyed by field_key.
     *
     * @return array<string, string> Field validation error messages.
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
