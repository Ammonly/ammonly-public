<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Value Object representing the scope hierarchy for user preferences.
 *
 * Encapsulates user ID, device fingerprint, module name, and optional entity coordinates.
 *
 * @package App\Core\Preference\Domain\Model
 */
final readonly class PreferenceScope
{
    /**
     * PreferenceScope constructor.
     *
     * @param int         $userId            Unique user identifier.
     * @param string|null $deviceFingerprint Device/browser fingerprint or null for cross-device.
     * @param string|null $moduleName        Associated module name or null for global.
     * @param string|null $entityType        Specific entity type or null.
     * @param int|null    $entityId          Specific entity ID or null.
     */
    public function __construct(
        public int $userId,
        public ?string $deviceFingerprint = null,
        public ?string $moduleName = null,
        public ?string $entityType = null,
        public ?int $entityId = null,
    ) {
    }

    /**
     * Creates a global scope for a specific user across all devices and modules.
     *
     * @param int $userId Target user ID.
     * @return self New global user scope.
     */
    public static function forUser(int $userId): self
    {
        return new self($userId);
    }

    /**
     * Creates a module-specific scope for a user.
     *
     * @param int         $userId            Target user ID.
     * @param string      $moduleName        Target module name.
     * @param string|null $deviceFingerprint Optional device fingerprint.
     * @return self New module-scoped instance.
     */
    public static function forModule(int $userId, string $moduleName, ?string $deviceFingerprint = null): self
    {
        return new self($userId, $deviceFingerprint, $moduleName);
    }

    /**
     * Creates an entity-specific scope for a user.
     *
     * @param int         $userId            Target user ID.
     * @param string      $moduleName        Target module name.
     * @param string      $entityType        Entity type name.
     * @param int         $entityId          Entity ID.
     * @param string|null $deviceFingerprint Optional device fingerprint.
     * @return self New entity-scoped instance.
     */
    public static function forEntity(
        int $userId,
        string $moduleName,
        string $entityType,
        int $entityId,
        ?string $deviceFingerprint = null,
    ): self {
        return new self($userId, $deviceFingerprint, $moduleName, $entityType, $entityId);
    }
}
