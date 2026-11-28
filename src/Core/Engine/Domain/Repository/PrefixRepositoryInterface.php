<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PrefixMetadata;
use DateTimeImmutable;

/**
 * Prefix Repository Interface.
 *
 * Contract for persisting, querying, and atomically incrementing record prefix sequence rules.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface PrefixRepositoryInterface
{
    /**
     * Finds all active prefix configurations for a given module.
     *
     * @param int $moduleId Module primary key.
     * @return list<PrefixMetadata> List of active prefix definitions.
     */
    public function findActiveByModule(int $moduleId): array;

    /**
     * Finds a specific prefix rule for a module and field.
     *
     * @param int $moduleId Module primary key.
     * @param int $fieldId  Field primary key.
     * @return PrefixMetadata|null Found metadata or null.
     */
    public function findByModuleAndField(int $moduleId, int $fieldId): ?PrefixMetadata;

    /**
     * Atomically acquires and increments the next sequence number for a prefix rule.
     *
     * Ensures race-condition safety by locking the row (FOR UPDATE) within a transaction.
     * Evaluates sequence reset rules (yearly, monthly, daily) before incrementing.
     *
     * @param int               $prefixId Prefix primary key.
     * @param DateTimeImmutable $now      Current timestamp for reset evaluation.
     * @return int The allocated sequence number to use for the new record.
     */
    public function acquireNextNumber(int $prefixId, DateTimeImmutable $now): int;

    /**
     * Finds a picklist value short code by picklist value ID or string value.
     *
     * @param int|string $valueOrId Picklist value ID or code value.
     * @param int        $picklistId Picklist parent ID.
     * @return string|null The short code (or value) if found.
     */
    public function findPicklistShortCode(int|string $valueOrId, int $picklistId): ?string;
}
