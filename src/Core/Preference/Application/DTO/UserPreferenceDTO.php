<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object representing a user preference item.
 *
 * @package App\Core\Preference\Application\DTO
 */
final readonly class UserPreferenceDTO
{
    /**
     * UserPreferenceDTO constructor.
     *
     * @param int         $userId            User identifier.
     * @param string      $key               Preference key.
     * @param mixed       $value             Preference value.
     * @param string|null $deviceFingerprint Optional device fingerprint.
     * @param string|null $moduleName        Optional module name.
     * @param string|null $entityType        Optional entity type.
     * @param int|null    $entityId          Optional entity ID.
     */
    public function __construct(
        public int $userId,
        public string $key,
        public mixed $value,
        public ?string $deviceFingerprint = null,
        public ?string $moduleName = null,
        public ?string $entityType = null,
        public ?int $entityId = null,
    ) {
    }

    /**
     * Creates a DTO from an associative array bound strictly to the verified target user ID.
     *
     * @param array<string, mixed> $data   Input data payload (untrusted `user_id` is ignored).
     * @param int                  $userId Verified target user ID.
     * @return self Populated DTO instance.
     */
    public static function fromArray(array $data, int $userId): self
    {
        return new self(
            userId: $userId,
            key: (string) ($data['preference_key'] ?? $data['key'] ?? ''),
            value: $data['preference_value'] ?? $data['value'] ?? null,
            deviceFingerprint: isset($data['device_fingerprint']) ? (string) $data['device_fingerprint'] : null,
            moduleName: isset($data['module_name']) ? (string) $data['module_name'] : null,
            entityType: isset($data['entity_type']) ? (string) $data['entity_type'] : null,
            entityId: isset($data['entity_id']) ? (int) $data['entity_id'] : null,
        );
    }

    /**
     * Converts DTO to array representation.
     *
     * @return array<string, mixed> Key-value array representation.
     */
    public function toArray(): array
    {
        return [
            'user_id'            => $this->userId,
            'preference_key'     => $this->key,
            'preference_value'   => $this->value,
            'device_fingerprint' => $this->deviceFingerprint,
            'module_name'        => $this->moduleName,
            'entity_type'        => $this->entityType,
            'entity_id'          => $this->entityId,
        ];
    }
}
