<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Model\PermissionProfile;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileFieldPermission;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileModulePermission;

/**
 * Stateless scalar serializer and cache-key builder for persistent profile permission storage.
 *
 * Encodes domain entities into pure scalar arrays safe for APCu and FileCache without object unserialize overhead.
 */
final readonly class ProfilePermissionCacheSerializer
{
    private string $keyNamespace;

    public function __construct(string $tierPrefix)
    {
        $cleanPrefix = preg_replace('/\W/', '', trim($tierPrefix, '_')) ?? '';
        $this->keyNamespace = $cleanPrefix !== '' ? $cleanPrefix : 'default';
    }

    public function metaKey(int $profileId): string
    {
        return "ammonly_prof_meta_{$this->keyNamespace}_{$profileId}";
    }

    public function modulesKey(int $profileId): string
    {
        return "ammonly_prof_mods_{$this->keyNamespace}_{$profileId}";
    }

    public function actionsKey(int $profileId): string
    {
        return "ammonly_prof_acts_{$this->keyNamespace}_{$profileId}";
    }

    public function versionKey(int $profileId): string
    {
        return "ammonly_prof_ver_{$this->keyNamespace}_{$profileId}";
    }

    public function fieldsKey(int $profileId, string $version, string $moduleName): string
    {
        $safeMod = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $moduleName) ?? 'mod';

        return "ammonly_prof_flds_{$this->keyNamespace}_{$profileId}_{$version}_{$safeMod}";
    }

    /** @return array{found: bool, data?: array<string, mixed>} */
    public function serializeProfile(?PermissionProfile $profile): array
    {
        if ($profile === null) {
            return ['found' => false];
        }

        return [
            'found' => true,
            'data'  => [
                'id'           => $profile->id,
                'name'         => $profile->name,
                'code'         => $profile->code,
                'description'  => $profile->description,
                'isActive'     => $profile->isActive,
                'recordStatus' => $profile->recordStatus,
                'createdAt'    => $profile->createdAt,
                'updatedAt'    => $profile->updatedAt,
                'createdBy'    => $profile->createdBy,
                'owner'        => $profile->owner,
                'coOwners'     => $profile->coOwners,
                'appProfile'   => $profile->appProfile,
            ],
        ];
    }

    /** @param array<string, mixed> $d */
    public function deserializeProfile(array $d): PermissionProfile
    {
        /** @var array<int, int>|null $coOwners */
        $coOwners = is_array($d['coOwners'] ?? null) ? array_map('intval', $d['coOwners']) : null;

        return new PermissionProfile(
            id: (int) ($d['id'] ?? 0),
            name: (string) ($d['name'] ?? ''),
            code: isset($d['code']) ? (string) $d['code'] : null,
            description: isset($d['description']) ? (string) $d['description'] : null,
            isActive: (bool) ($d['isActive'] ?? true),
            recordStatus: (int) ($d['recordStatus'] ?? 1),
            createdAt: (string) ($d['createdAt'] ?? ''),
            updatedAt: (string) ($d['updatedAt'] ?? ''),
            createdBy: (int) ($d['createdBy'] ?? 1),
            owner: (int) ($d['owner'] ?? 1),
            coOwners: $coOwners,
            appProfile: (string) ($d['appProfile'] ?? 'admin'),
        );
    }

    /**
     * @param array<string, ProfileModulePermission> $perms
     * @return array<string, array{v: bool, c: bool, e: bool, d: bool, mc: bool, me: bool, md: bool}>
     */
    public function serializeModulePermissions(array $perms): array
    {
        $raw = [];
        foreach ($perms as $mod => $p) {
            $raw[$mod] = [
                'v' => $p->canView, 'c' => $p->canCreate, 'e' => $p->canEdit, 'd' => $p->canDelete,
                'mc' => $p->mfaCreate, 'me' => $p->mfaEdit, 'md' => $p->mfaDelete,
            ];
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, ProfileModulePermission>
     */
    public function deserializeModulePermissions(int $profileId, array $raw): array
    {
        $perms = [];
        foreach ($raw as $mod => $flags) {
            if (is_string($mod) && is_array($flags)) {
                $perms[$mod] = new ProfileModulePermission(
                    $profileId,
                    $mod,
                    (bool) ($flags['v'] ?? false),
                    (bool) ($flags['c'] ?? false),
                    (bool) ($flags['e'] ?? false),
                    (bool) ($flags['d'] ?? false),
                    (bool) ($flags['mc'] ?? false),
                    (bool) ($flags['me'] ?? false),
                    (bool) ($flags['md'] ?? false),
                );
            }
        }

        return $perms;
    }

    /**
     * @param array<string, ProfileFieldPermission> $entries
     * @return array<string, string>
     */
    public function serializeFieldPermissions(array $entries): array
    {
        $serialized = [];
        foreach ($entries as $entry) {
            $serialized[$entry->fieldKey] = $entry->permission->value;
        }

        return $serialized;
    }

    /**
     * @param mixed $raw
     * @return array<string, FieldPermissionType>
     */
    public function deserializeFieldPermissions(mixed $raw): array
    {
        $resolved = [];
        if (is_array($raw)) {
            foreach ($raw as $fldKey => $permVal) {
                if (is_string($fldKey) && is_string($permVal)) {
                    $resolved[$fldKey] = FieldPermissionType::tryFrom($permVal) ?? FieldPermissionType::HIDE;
                }
            }
        }

        return $resolved;
    }
}
