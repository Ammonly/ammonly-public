<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Access Definition Domain Entity (Access Dictionary).
 *
 * Encapsulates a named set of data access scopes, module levels, and declarative visibility rules.
 *
 * @package App\Core\Access\Domain\Model
 */
final readonly class AccessEntity
{
    /**
     * AccessEntity constructor.
     *
     * @param int|null    $id                 Primary key identifier.
     * @param string      $name               Human-readable access definition name.
     * @param string|null $code               Unique system identifier code.
     * @param string|null $description        Administrative description or note.
     * @param string      $status             Record status ('active', 'inactive').
     * @param int         $specialAccess      System state flag (0=hidden, 1=available, 2=archived, 3=deleted).
     * @param string|null $createdAt          Creation ISO-8601 timestamp.
     * @param string|null $updatedAt          Last update ISO-8601 timestamp.
     * @param int         $createdBy          User ID who created this definition.
     * @param int         $owner              Owner ID.
     * @param string      $ownerType          Owner classification ('user', 'structure').
     * @param string|null $coOwners           JSON-encoded co-owners payload.
     * @param int         $assignedUsersCount Number of active users assigned to this access definition.
     */
    public function __construct(
        public ?int $id,
        public string $name,
        public ?string $code = null,
        public ?string $description = null,
        public string $status = 'active',
        public int $specialAccess = 1,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public int $createdBy = 1,
        public int $owner = 1,
        public string $ownerType = 'user',
        public ?string $coOwners = null,
        public int $assignedUsersCount = 0,
    ) {
    }

    /**
     * Converts domain entity to serializable associative array.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function toArray(): array
    {
        return [
            'id'                   => $this->id,
            'name'                 => $this->name,
            'code'                 => $this->code,
            'description'          => $this->description,
            'status'               => $this->status,
            'special_access'       => $this->specialAccess,
            'created_at'           => $this->createdAt,
            'updated_at'           => $this->updatedAt,
            'created_by'           => $this->createdBy,
            'owner'                => $this->owner,
            'owner_type'           => $this->ownerType,
            'co_owners'            => $this->coOwners,
            'assigned_users_count' => $this->assignedUsersCount,
        ];
    }
}
