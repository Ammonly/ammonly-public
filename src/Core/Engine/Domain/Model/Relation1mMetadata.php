<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * 1:M Relation Metadata Value Object.
 *
 * Immutable value object representing a 1:M entity relation configuration
 * from p_core_relation_1m_records. Defines source and target module connections,
 * foreign key mapping, sort order, and active status.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class Relation1mMetadata
{
    /**
     * Relation1mMetadata constructor.
     *
     * @param int                  $id             Relation primary key.
     * @param string               $name           Machine name identifier (e.g. 'module_fields').
     * @param string               $label          Display label (e.g. 'Pola').
     * @param int                  $sourceModuleId Source module ID (parent).
     * @param int                  $targetModuleId Target module ID (related child).
     * @param string               $targetFieldKey Foreign key field in target module table.
     * @param string               $relationType   Relation type (default '1:M').
     * @param bool                 $isActive       Whether this relation is active.
     * @param int                  $sortOrder      Ordering position in tabs.
     * @param array<int, string>   $visibleFields  Configured visible field keys list.
     * @param string|null          $sourceModuleName Optional joined source module name.
     * @param string|null          $targetModuleName Optional joined target module name.
     * @param string|null          $targetModuleRoute Optional joined target module route.
     * @param string|null          $targetModuleIcon  Optional joined target module icon.
     */
    public function __construct(
        public readonly int     $id,
        public readonly string  $name,
        public readonly string  $label,
        public readonly int     $sourceModuleId,
        public readonly int     $targetModuleId,
        public readonly string  $targetFieldKey,
        public readonly string  $relationType = '1:M',
        public readonly bool    $isActive = true,
        public readonly int     $sortOrder = 10,
        public readonly array   $visibleFields = [],
        public readonly ?string $sourceModuleName = null,
        public readonly ?string $targetModuleName = null,
        public readonly ?string $targetModuleRoute = null,
        public readonly ?string $targetModuleIcon = null,
        public readonly ?array  $targetModuleIds = null,
        public readonly array   $allowedActions = ['create', 'refresh'],
        public readonly ?bool   $targetModuleHasKanban = null,
        public readonly ?bool   $targetModuleHasCalendar = null,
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
     * Creates a Relation1mMetadata instance from a raw database row array.
     *
     * @param array<string, mixed> $row Raw database row from p_core_relation_1m_records.
     * @return self Hydrated Relation1mMetadata value object.
     */
    public static function fromRow(array $row): self
    {
        $rawVisible = $row['visible_fields'] ?? '[]';
        $visibleFields = is_string($rawVisible)
            ? (array) (json_decode($rawVisible, true) ?? [])
            : (array) $rawVisible;

        $rawTargetMods = $row['target_module_ids'] ?? null;
        $targetModuleIds = null;
        if ($rawTargetMods !== null) {
            $targetModuleIds = is_string($rawTargetMods)
                ? (array) (json_decode($rawTargetMods, true) ?? [])
                : (array) $rawTargetMods;
        }

        $rawAllowed = $row['allowed_actions'] ?? null;
        $allowedActions = ['create', 'refresh'];
        if ($rawAllowed !== null) {
            $decoded = is_string($rawAllowed) ? json_decode($rawAllowed, true) : $rawAllowed;
            if (is_array($decoded)) {
                $allowedActions = array_values(array_filter(array_map('strval', $decoded)));
            }
        }

        return new self(
            id:                (int)    $row['id'],
            name:              (string) $row['name'],
            label:             (string) $row['label'],
            sourceModuleId:    (int)    $row['source_module_id'],
            targetModuleId:    (int)    $row['target_module_id'],
            targetFieldKey:    (string) $row['target_field_key'],
            relationType:      (string) ($row['relation_type'] ?? '1:M'),
            isActive:          (bool)   ($row['is_active']     ?? true),
            sortOrder:         (int)    ($row['sort_order']    ?? 10),
            visibleFields:     array_values(array_filter(array_map('strval', $visibleFields))),
            sourceModuleName:  isset($row['source_module_name']) ? (string) $row['source_module_name'] : null,
            targetModuleName:  isset($row['target_module_name']) ? (string) $row['target_module_name'] : null,
            targetModuleRoute: isset($row['target_module_route']) ? (string) $row['target_module_route'] : null,
            targetModuleIcon:        isset($row['target_module_icon']) ? (string) $row['target_module_icon'] : null,
            targetModuleIds:         $targetModuleIds,
            allowedActions:          $allowedActions,
            targetModuleHasKanban:   array_key_exists('target_module_has_kanban', $row)
                ? (bool) $row['target_module_has_kanban'] : null,
            targetModuleHasCalendar: array_key_exists('target_module_has_calendar', $row)
                ? (bool) $row['target_module_has_calendar'] : null,
        );
    }
}
