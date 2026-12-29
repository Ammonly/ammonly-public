<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for physical module table DDL execution and schema column introspection.
 */
interface PhysicalTableRepositoryInterface
{
    public function isSqliteDriver(string $tableName): bool;

    public function quoteStringLiteral(string $tableName, string $value): string;

    public function executeDdl(string $tableName, string $ddl): void;

    /**
     * @param list<string> $companions
     */
    public function dropTableAndCompanions(string $tableName, array $companions): void;

    /**
     * @return list<string>
     */
    public function getExistingColumnNames(string $tableName): array;
}
