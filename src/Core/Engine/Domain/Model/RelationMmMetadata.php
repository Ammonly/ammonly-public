<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;

/**
 * M:M Relation Metadata Value Object.
 *
 * Immutable value object representing a Many-to-Many entity relation configuration
 * from p_core_relation_mm_records. Defines source and target module connections,
 * intermediate join table mapping, sort order, and view scope.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class RelationMmMetadata
{
    /**
     * RelationMmMetadata constructor.
     *
     * @param int                  $id                Relation primary key.
     * @param string               $name              Machine name identifier (e.g. 'companies_contacts').
     * @param string               $label             Display label (e.g. 'Kontakty').
     * @param array<int, int>      $sourceModuleIds   Source module IDs list.
     * @param array<int, int>      $targetModuleIds   Target module IDs list.
     * @param string               $intermediateTable Association table name.
     * @param string               $relationType      Relation type (default 'M:M').
     * @param string               $viewScope         View scope ('detail', 'all').
     * @param int                  $recordLimit       Default display limit per page.
     * @param bool                 $isActive          Whether this relation is active.
     * @param int                  $sortOrder         Ordering position in tabs.
     * @param array<int, string>   $visibleFields     Configured visible field keys list.
     * @param string|null          $sourceModuleName  Optional joined source module name.
     * @param string|null          $targetModuleName  Optional joined target module machine name.
     * @param string|null          $targetModuleRoute Optional joined target module route URL.
     * @param string|null          $targetModuleIcon  Optional joined target module icon CSS class.
     * @param string|null          $targetModuleLabel Optional joined target module human label.
     */
    public function __construct(
        public readonly int     $id,
        public readonly string  $name,
        public readonly string  $label,
        public readonly array   $sourceModuleIds,
        public readonly array   $targetModuleIds,
        public readonly string  $intermediateTable,
        public readonly string  $relationType = 'M:M',
        public readonly string  $viewScope = 'detail',
        public readonly int     $recordLimit = 20,
        public readonly bool    $isActive = true,
        public readonly int     $sortOrder = 10,
        public readonly array   $visibleFields = [],
        public readonly ?string $sourceModuleName = null,
        public readonly ?string $targetModuleName = null,
        public readonly ?string $targetModuleRoute = null,
        public readonly ?string $targetModuleIcon = null,
        public readonly ?string $targetModuleLabel = null,
        public readonly array   $allowedActions = ['create', 'select', 'refresh'],
    ) {
    }

    /**
     * Checks if a specific action is permitted in this relation.
     *
     * @param string $action Action key to test ('create', 'select', 'refresh', 'pdf').
     * @return bool True if action is allowed.
     */
    public function hasAction(string $action): bool
    {
        return in_array($action, $this->allowedActions, true);
    }

    /**
     * Returns the array of allowed action identifiers.
     *
     * @return array<int, string>
     */
    public function getAllowedActions(): array
    {
        return $this->allowedActions;
    }

    /**
     * Creates a RelationMmMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row Raw database row from p_core_relation_mm_records.
     * @return self Hydrated RelationMmMetadata value object.
     */
    public static function fromRow(array $row): self
    {
        $rawSource = $row['source_module_ids'] ?? '[]';
        $sourceIds = is_string($rawSource)
            ? (array) (json_decode($rawSource, true) ?? [])
            : (array) $rawSource;

        $rawTarget = $row['target_module_ids'] ?? '[]';
        $targetIds = is_string($rawTarget)
            ? (array) (json_decode($rawTarget, true) ?? [])
            : (array) $rawTarget;

        $rawVisible = $row['visible_fields'] ?? '[]';
        $visibleFields = is_string($rawVisible)
            ? (array) (json_decode($rawVisible, true) ?? [])
            : (array) $rawVisible;

        $rawAllowed = $row['allowed_actions'] ?? null;
        $allowedActions = ['create', 'select', 'refresh'];
        if ($rawAllowed !== null) {
            $decoded = is_string($rawAllowed) ? json_decode($rawAllowed, true) : $rawAllowed;
            if (is_array($decoded)) {
                $allowedActions = array_values(array_filter(array_map('strval', $decoded)));
            }
        }

        $intermediateTable = (string) ($row['intermediate_table'] ?? '');
        if ($intermediateTable !== '') {
            $intermediateTable = SqlIdentifierValidator::assertIdentifier($intermediateTable);
        }

        return new self(
            id:                (int)    $row['id'],
            name:              (string) $row['name'],
            label:             (string) $row['label'],
            sourceModuleIds:   array_map('intval', $sourceIds),
            targetModuleIds:   array_map('intval', $targetIds),
            intermediateTable: $intermediateTable,
            relationType:      (string) ($row['relation_type']      ?? 'M:M'),
            viewScope:         (string) ($row['view_scope']         ?? 'detail'),
            recordLimit:       (int)    ($row['record_limit']       ?? 20),
            isActive:          (bool)   ($row['is_active']          ?? true),
            sortOrder:         (int)    ($row['sort_order']         ?? 10),
            visibleFields:     array_values(array_filter(array_map('strval', $visibleFields))),
            sourceModuleName:  isset($row['source_module_name']) ? (string) $row['source_module_name'] : null,
            targetModuleName:  isset($row['target_module_name']) ? (string) $row['target_module_name'] : null,
            targetModuleRoute: isset($row['target_module_route']) ? (string) $row['target_module_route'] : null,
            targetModuleIcon:  isset($row['target_module_icon']) ? (string) $row['target_module_icon'] : null,
            targetModuleLabel: isset($row['target_module_label']) ? (string) $row['target_module_label'] : null,
            allowedActions:    $allowedActions,
        );
    }
}
