<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for resolving and provisioning virtual tier user accounts
 * (`s_mod_users_records` / `h_mod_users_records`).
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface VirtualTierUserRepositoryInterface
{
    /**
     * Returns available columns indexed by column name for the given tier user table.
     *
     * @return array<string, mixed>
     */
    public function getUserTableColumns(string $table): array;

    /**
     * Looks up a user row by normalized lowercase email address.
     *
     * @param array<string, mixed> $columns
     * @return array<string, mixed>|null
     */
    public function findUserByEmail(string $table, array $columns, string $email): ?array;

    /**
     * Updates selected non-empty profile fields for an existing virtual user.
     *
     * @param array<string, int|string> $fields
     */
    public function updateUserFields(string $table, int $userId, array $fields): void;

    /**
     * Checks whether a candidate username already exists in the tier user table.
     */
    public function isUsernameTaken(string $table, string $username): bool;

    /**
     * Inserts a new virtual user row and returns its auto-generated ID.
     *
     * @param array<string, int|string> $insertCols
     */
    public function insertUser(string $table, array $insertCols): int;
}
