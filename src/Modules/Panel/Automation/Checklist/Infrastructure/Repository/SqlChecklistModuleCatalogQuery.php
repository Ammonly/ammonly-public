<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Read-model query listing CRUD target modules, checklist item counts, and filterable module fields
 * for the visual Checklist Designer (`?view_mode=tree`).
 *
 * @package App\Modules\Panel\Automation\Checklist\Infrastructure\Repository
 */
final readonly class SqlChecklistModuleCatalogQuery
{
    private const array EXCLUDED_MODULES = ['checklist', 'workflows'];

    private string $defaultPrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->defaultPrefix = SqlIdentifierValidator::assertWhitelisted($resolved, TierRegistry::prefixes());
    }

    /**
     * Lists active CRUD modules in the target tier along with their configured checklist item count.
     *
     * @return list<array{name: string, label: string, tier: string, icon_class: string, checklist_count: int}>
     */
    public function listTargetModules(string $tierName, ?string $prefixOverride = null): array
    {
        $prefix = $this->resolvePrefix($prefixOverride);
        $modTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $chkTable = SqlIdentifierValidator::quote($prefix . 'mod_checklist_records');

        $countsByModule = $this->fetchItemCountsByModule($chkTable);
        $sql = 'SELECT `name`, `label`, `tier`, `icon_class`'
            . " FROM {$modTable}"
            . ' WHERE `type` = \'crud\' AND `is_active` = 1 AND `tier` = :tier'
            . ' ORDER BY `label` ASC, `id` ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':tier' => $tierName]);

        $modules = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '' || in_array($name, self::EXCLUDED_MODULES, true) || str_starts_with($name, 'logs_')) {
                continue;
            }
            $modules[] = [
                'name'            => $name,
                'label'           => (string) ($row['label'] ?? $name),
                'tier'            => (string) ($row['tier'] ?? $tierName),
                'icon_class'      => (string) ($row['icon_class'] ?? 'bi bi-box'),
                'checklist_count' => $countsByModule[$name] ?? 0,
            ];
        }

        return $modules;
    }

    /**
     * Lists fields of a target module formatted for `filter-builder-conditions.js`.
     *
     * @return list<array{key: string, field_key: string, label: string, uitype_id: int, uitype_name: string}>
     */
    public function listConditionFieldsForModule(string $targetModule, ?string $prefixOverride = null): array
    {
        $prefix = $this->resolvePrefix($prefixOverride);
        $modTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $fldTable = SqlIdentifierValidator::quote($prefix . 'core_field_records');

        $sql = 'SELECT f.`field_key`, f.`label`, f.`uitype_id`'
            . " FROM {$fldTable} f"
            . " INNER JOIN {$modTable} m ON m.`id` = f.`module_id`"
            . ' WHERE m.`name` = :module AND f.`field_key` != \'password_hash\''
            . ' ORDER BY f.`sort_order` ASC, f.`id` ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module' => $targetModule]);

        return array_map(fn(array $row): array => [
            'key'         => (string) ($row['field_key'] ?? ''),
            'field_key'   => (string) ($row['field_key'] ?? ''),
            'label'       => (string) ($row['label'] ?? ''),
            'uitype_id'   => (int) ($row['uitype_id'] ?? UiTypeId::StringInput->value),
            'uitype_name' => $this->mapUiTypeCategory((int) ($row['uitype_id'] ?? UiTypeId::StringInput->value)),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function mapUiTypeCategory(int $uiTypeId): string
    {
        $ui = UiTypeId::tryFrom($uiTypeId);

        return match (true) {
            $ui !== null && $ui !== UiTypeId::StarRating && $ui->isNumeric() => 'number',
            $ui === UiTypeId::DatePicker || $ui === UiTypeId::DateTimePicker => 'date',
            $ui !== null && $ui->isBoolean() => 'boolean',
            $uiTypeId >= UiTypeId::SingleSelect->value && $uiTypeId <= UiTypeId::MultiSelect->value => 'picklist',
            default => 'string',
        };
    }

    /**
     * @return array<string, int>
     */
    private function fetchItemCountsByModule(string $quotedChkTable): array
    {
        try {
            $sql = "SELECT `target_module`, COUNT(`id`) AS `cnt` FROM {$quotedChkTable} "
                . 'WHERE `special_access` = 1 GROUP BY `target_module`';
            $stmt = $this->pdo->query($sql);
            if ($stmt === false) {
                return [];
            }
            $counts = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $counts[(string) ($row['target_module'] ?? '')] = (int) ($row['cnt'] ?? 0);
            }

            return $counts;
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            $missing = $e->getCode() === '42S02' || str_contains($msg, 'no such table')
                || str_contains($msg, "doesn't exist");
            if (!$missing) {
                throw $e;
            }
            return [];
        }
    }

    private function resolvePrefix(?string $prefixOverride): string
    {
        return $prefixOverride !== null && $prefixOverride !== ''
            ? SqlIdentifierValidator::assertWhitelisted($prefixOverride, TierRegistry::prefixes())
            : $this->defaultPrefix;
    }
}
