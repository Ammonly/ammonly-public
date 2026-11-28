<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Profiles\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Permission Profile Aggregate / Entity.
 *
 * Represents a functional permission profile record.
 *
 * @package App\Modules\Profiles\Domain\Model
 */
final readonly class PermissionProfile
{
    /**
     * PermissionProfile constructor.
     *
     * @param int                  $id           Profile primary key ID.
     * @param string               $name         Human-readable profile name.
     * @param string|null          $code         Unique machine identifier code.
     * @param string|null          $description  Optional textual description.
     * @param bool                 $isActive     Whether profile is currently active.
     * @param int                  $recordStatus Record lifecycle status.
     * @param string               $createdAt    Creation timestamp (ISO-8601).
     * @param string               $updatedAt    Last modification timestamp (ISO-8601).
     * @param int                  $createdBy    Creator user ID.
     * @param int                  $owner        Record owner user ID.
     * @param array<int, int>|null $coOwners     Optional array of co-owner IDs.
     */
    public function __construct(
        public int     $id,
        public string  $name,
        public ?string $code = null,
        public ?string $description = null,
        public bool    $isActive = true,
        public int     $recordStatus = 1,
        public string  $createdAt = '',
        public string  $updatedAt = '',
        public int     $createdBy = 1,
        public int     $owner = 1,
        public ?array  $coOwners = null,
        public string  $appProfile = 'admin',
    ) {
    }

    /**
     * Creates an instance from database row array.
     *
     * @param array<string, mixed> $row Raw database row.
     * @return self Hydrated entity.
     */
    public static function fromArray(array $row): self
    {
        $coOwners = null;
        if (!empty($row['co_owners'])) {
            $decoded = json_decode((string) $row['co_owners'], true);
            if (is_array($decoded)) {
                $coOwners = array_map('intval', $decoded);
            }
        }

        $status = (string) ($row['status'] ?? 'active');
        $specialAccess = (int) ($row['special_access'] ?? $row['record_status'] ?? 1);
        $isActive = $status === 'active' && $specialAccess === 1;
        $rawAppProfile = strtolower(trim((string) ($row['app_profile'] ?? 'panel')));
        $appProfile = match ($rawAppProfile) {
            'admin', 'panel', 'platform' => 'panel',
            'helpdesk', 'tenant'         => 'helpdesk',
            'user', 'crm'                => 'crm',
            'shop'                       => 'shop',
            default                      => 'panel',
        };

        return new self(
            id:           (int) ($row['id'] ?? 0),
            name:         (string) ($row['name'] ?? ''),
            code:         isset($row['code']) ? (string) $row['code'] : null,
            description:  isset($row['description']) ? (string) $row['description'] : null,
            isActive:     $isActive,
            recordStatus: $specialAccess,
            createdAt:    (string) ($row['created_at'] ?? ''),
            updatedAt:    (string) ($row['updated_at'] ?? ''),
            createdBy:    (int) ($row['created_by'] ?? 1),
            owner:        (int) ($row['owner'] ?? 1),
            coOwners:     $coOwners,
            appProfile:   $appProfile,
        );
    }
}
