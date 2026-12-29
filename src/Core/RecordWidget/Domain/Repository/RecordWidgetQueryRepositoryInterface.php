<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for RecordWidget cadence, health score settings, mention notes, and scoped user lookups.
 *
 * @package App\Core\RecordWidget\Domain\Repository
 */
interface RecordWidgetQueryRepositoryInterface
{
    /**
     * Marks a calendar activity row as completed (`status = 'completed'`) within the active tier table.
     */
    public function markCalendarEventCompleted(string $calendarTable, int $eventId, string $nowUtc): bool;

    /**
     * Inserts a schema-filtered record row into the target tier table and returns the generated primary key.
     *
     * @param array<string, mixed> $data
     */
    public function insertSchemaAwareRow(string $table, array $data, string $logContext = 'RecordWidget'): int;

    /**
     * Reads decoded JSON health score configuration (`process.health_score_config`) from tier settings.
     *
     * @return array<string, mixed>
     */
    public function loadHealthScoreSettingsConfig(string $prefix): array;

    /**
     * Resolves positive user IDs matching normalized usernames inside the active security scope clause.
     *
     * @param list<string>         $usernames
     * @param array<string, mixed> $scopeParams
     * @return list<int>
     */
    public function findMentionableUserIds(
        string $usersTable,
        array $usernames,
        string $scopeSql,
        array $scopeParams,
    ): array;

    /**
     * Searches active users for `@mention` autocomplete strictly inside the active tier and security scope clause.
     *
     * @param array<string, mixed> $scopeParams
     * @return list<array{id: int, username: string, display_name: string}>
     */
    public function searchAutocompleteUsers(
        string $usersTable,
        string $likePattern,
        string $escapeSql,
        int $limit,
        string $scopeSql,
        array $scopeParams,
    ): array;
}
