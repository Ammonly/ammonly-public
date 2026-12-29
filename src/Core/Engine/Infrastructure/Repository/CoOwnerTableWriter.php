<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Keeps the co-owner table in step for repositories that write a records table directly (outside the Engine).
 *
 * The caller passes only its records table; the tier and every module that uses this table are looked up in
 * the module catalog, so no repository hardcodes a module name or a tier and modules sharing one table all see
 * the same co-owners.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final class CoOwnerTableWriter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Replaces the co-owners of one record (users and `struct_<id>` structures; JSON string, CSV or array).
     */
    public function replaceForRecordsTable(string $recordsTable, int $recordId, mixed $coOwners): void
    {
        $prefix = TierRegistry::extractTablePrefix($recordsTable);
        if ($prefix === null || $recordId <= 0) {
            return;
        }
        $wanted = RecordCapabilityEvaluator::extractCoOwnerNamespaces($coOwners);
        $resolver = new CoOwnerTableResolver($this->pdo, $prefix, $recordsTable);
        $repository = new SqlRecordCoOwnerRepository($this->pdo, $resolver);
        foreach ($this->findModuleNames($prefix, $recordsTable) as $moduleName) {
            $repository->syncCoOwners($moduleName, $recordId, $wanted['users']);
            $repository->syncStructureCoOwners($moduleName, $recordId, $wanted['structures']);
        }
    }

    /**
     * Resolves all module names sharing `$recordsTable` on its tier, falling back cleanly when absent.
     *
     * @param list<string> $fallbackModules
     * @return list<string>
     */
    public function resolveModulesForTable(string $recordsTable, array $fallbackModules = []): array
    {
        $prefix = TierRegistry::extractTablePrefix($recordsTable);
        $found = $prefix !== null ? $this->findModuleNames($prefix, $recordsTable) : [];
        if ($found === []) {
            $inferred = $fallbackModules !== [] ? $fallbackModules : self::inferFallbackModules($recordsTable);

            return array_values(array_unique($inferred));
        }

        return array_values(array_unique([...$found, ...$fallbackModules]));
    }

    /** @return list<string> */
    public static function inferFallbackModules(string $recordsTable): array
    {
        $lower = strtolower($recordsTable);
        $prefix = TierRegistry::extractTablePrefix($lower);
        $rest = $prefix !== null ? substr($lower, strlen($prefix)) : '';
        $m = [];

        return match (true) {
            str_ends_with($lower, '_core_filter_records') => ['system_filters'],
            str_ends_with($lower, '_core_grid_tab_records') => ['grid_tabs'],
            str_ends_with($lower, '_core_menu_records') => ['menu', 'cms_menu'],
            str_ends_with($lower, '_core_widget_records'),
            str_ends_with($lower, '_core_layout_widgets') => ['widgets', 'layout_widgets'],
            str_ends_with($lower, '_mod_pages_records') => ['cms_pages', 'pages'],
            str_ends_with($lower, '_mod_categories_records') => ['cms_categories', 'categories'],
            $rest !== '' && preg_match('/^mod_([a-z0-9_]+)_records$/', $rest, $m) === 1 => [$m[1]],
            default => [],
        };
    }

    /** @return list<string> */
    private function findModuleNames(string $prefix, string $recordsTable): array
    {
        $catalog = $prefix . 'core_module_records';
        $columns = SqlTableSchemaHelper::getTableColumns($this->pdo, $catalog);
        if (!isset($columns['name'], $columns['table_name'])) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `name` FROM ' . SqlIdentifierValidator::quote($catalog)
            . ' WHERE `table_name` = :t ORDER BY `name` ASC'
        );
        $stmt->execute([':t' => $recordsTable]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
