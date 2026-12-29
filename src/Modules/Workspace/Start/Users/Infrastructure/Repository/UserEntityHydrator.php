<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Users\Domain\Model\User;
use DateTimeImmutable;

/**
 * Hydrates database rows into User domain models.
 */
final readonly class UserEntityHydrator
{
    /**
     * Maps raw database row to User aggregate model.
     *
     * @param array<string, mixed> $row Database row array.
     * @return User Hydrated User entity instance.
     */
    public function mapRowToUser(array $row): User
    {
        $status = (string) ($row['status'] ?? 'active');
        $specialAccess = (int) ($row['special_access'] ?? 1);
        $isActive = ($status === 'active' && $specialAccess === 1);

        return new User(
            id: (int) $row['id'],
            username: (string) $row['username'],
            email: (string) $row['email'],
            passwordHash: (string) $row['password_hash'],
            isActive: $isActive,
            isSuperuser: (bool) ($row['is_superuser'] ?? false),
            locale: (string) ($row['locale'] ?? 'en'),
            createdAt: $this->parseOptionalDate($row['created_at'] ?? null, false),
            updatedAt: $this->parseOptionalDate($row['updated_at'] ?? null, true),
            createdBy: (int) ($row['created_by'] ?? 1),
            owner: (int) ($row['owner'] ?? 1),
            isMfaEnabled: (bool) ($row['is_mfa_enabled'] ?? false),
            status: $status,
            specialAccess: $specialAccess,
            profileId: isset($row['profile_id']) ? (int) $row['profile_id'] : null,
            authMode: is_string($row['auth_mode'] ?? null) ? $row['auth_mode'] : 'local_and_sso',
            isAiAgent: !empty($row['is_ai_agent'])
        );
    }

    private function parseOptionalDate(mixed $value, bool $rejectEmptyString): ?DateTimeImmutable
    {
        if (!is_string($value) || ($rejectEmptyString && $value === '')) {
            return null;
        }

        return new DateTimeImmutable($value);
    }
}
