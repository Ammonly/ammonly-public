<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Encapsulates Request Validation Result.
 *
 * Holds validation success state, hydrated DTO instance, and validation error messages array.
 *
 * @package App\Shared\Infrastructure\Validation
 * @template T of object
 */
final readonly class ValidationResult
{
    /**
     * ValidationResult constructor.
     *
     * @param bool $isValid True if data passed all validation rules.
     * @param T|null $dto Hydrated DTO instance or null if invalid.
     * @param array<string, array<int, string>> $errors Array of field error messages.
     */
    public function __construct(
        public bool $isValid,
        public ?object $dto = null,
        public array $errors = []
    ) {
    }

    public function isValid(): bool
    {
        return $this->isValid;
    }

    /**
     * @return T|null
     */
    public function getDto(): ?object
    {
        return $this->dto;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Gets first error message string if errors exist.
     *
     * @return string|null First error message or null.
     */
    public function getFirstError(): ?string
    {
        foreach ($this->errors as $fieldErrors) {
            if (!empty($fieldErrors)) {
                return $fieldErrors[0];
            }
        }

        return null;
    }
}
