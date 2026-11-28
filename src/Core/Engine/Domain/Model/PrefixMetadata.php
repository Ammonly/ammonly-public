<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Prefix Metadata Value Object.
 *
 * Immutable representation of a record prefix configuration rule from p_core_prefix_records.
 * Encapsulates sequence parameters, template pattern, reset strategy, and padding rules.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class PrefixMetadata
{
    /**
     * PrefixMetadata constructor.
     *
     * @param int         $id              Prefix primary key.
     * @param int         $moduleId        Target module ID.
     * @param int         $fieldId         Target field ID within the module.
     * @param string      $name            Descriptive configuration label.
     * @param string      $prefix          Static prefix text.
     * @param string      $postfix         Static postfix text.
     * @param string|null $pattern         Dynamic template pattern (e.g. {PREFIX}{YYYY}{NUMBER}{POSTFIX}).
     * @param int         $leadingZeros    Number of digits with zero-padding (0 for no padding).
     * @param int         $startNumber     Initial starting sequence number.
     * @param int         $currentNumber   Current sequence number.
     * @param int         $step            Increment step per record (default 1).
     * @param string      $resetFrequency  Reset policy: 'never', 'yearly', 'monthly', 'daily'.
     * @param string|null $lastResetDate   Timestamp of the last sequence increment/reset.
     * @param int|null    $picklistFieldId Optional picklist field ID for dictionary-scoped numbering.
     * @param bool        $isActive        Whether the prefix rule is active.
     * @param string|null $description     Optional administrator notes.
     */
    public function __construct(
        public int     $id,
        public int     $moduleId,
        public int     $fieldId,
        public string  $name,
        public string  $prefix = '',
        public string  $postfix = '',
        public ?string $pattern = null,
        public int     $leadingZeros = 0,
        public int     $startNumber = 1,
        public int     $currentNumber = 1,
        public int     $step = 1,
        public string  $resetFrequency = 'never',
        public ?string $lastResetDate = null,
        public ?int    $picklistFieldId = null,
        public bool    $isActive = true,
        public ?string $description = null,
    ) {
    }

    /**
     * Hydrates a PrefixMetadata instance from a database associative array.
     *
     * @param array<string, mixed> $data Raw database row.
     * @return self Hydrated metadata value object.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (int) ($data['id'] ?? 0),
            moduleId: (int) ($data['module_id'] ?? 0),
            fieldId: (int) ($data['field_id'] ?? 0),
            name: (string) ($data['name'] ?? ''),
            prefix: (string) ($data['prefix'] ?? ''),
            postfix: (string) ($data['postfix'] ?? ''),
            pattern: isset($data['pattern']) && $data['pattern'] !== '' ? (string) $data['pattern'] : null,
            leadingZeros: (int) ($data['leading_zeros'] ?? 0),
            startNumber: (int) ($data['start_number'] ?? 1),
            currentNumber: (int) ($data['current_number'] ?? 1),
            step: max(1, (int) ($data['step'] ?? 1)),
            resetFrequency: (string) ($data['reset_frequency'] ?? 'never'),
            lastResetDate: isset($data['last_reset_date']) && $data['last_reset_date'] !== ''
                ? (string) $data['last_reset_date'] : null,
            picklistFieldId: isset($data['picklist_field_id']) && (int) $data['picklist_field_id'] > 0
                ? (int) $data['picklist_field_id'] : null,
            isActive: (bool) ($data['is_active'] ?? true),
            description: isset($data['description']) && $data['description'] !== ''
                ? (string) $data['description'] : null,
        );
    }

    /**
     * Checks whether the sequence should be reset based on the current timestamp.
     *
     * @param DateTimeImmutable $now Current point in time.
     * @return bool True if a reset cycle has elapsed.
     */
    public function shouldReset(DateTimeImmutable $now): bool
    {
        if ($this->resetFrequency === 'never' || $this->lastResetDate === null || $this->lastResetDate === '') {
            return false;
        }

        $last = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $this->lastResetDate)
            ?: DateTimeImmutable::createFromFormat('Y-m-d', substr($this->lastResetDate, 0, 10));

        if ($last === false) {
            return false;
        }

        return match ($this->resetFrequency) {
            'yearly'  => $last->format('Y') !== $now->format('Y'),
            'monthly' => $last->format('Y-m') !== $now->format('Y-m'),
            'daily'   => $last->format('Y-m-d') !== $now->format('Y-m-d'),
            default   => false,
        };
    }
}
