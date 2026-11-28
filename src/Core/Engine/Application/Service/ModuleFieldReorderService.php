<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Service handling field ordering and section assignments within module definitions.
 *
 * Supports SortableJS payload formats: items array with sort_order, nested sections dictionary,
 * and flat array of field IDs. Validates section ownership per module and preserves outer transactions.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class ModuleFieldReorderService
{
    private const string MODULE_SYSTEM_MODULES = 'system_modules';
    private const string ACTION_MANAGE_FIELDS = 'manage_fields';
    private const string TOOL_MODULE_BUILDER = 'module_builder';
    private const string WHERE_ID_AND_MODULE = 'WHERE `id` = :id AND `module_id` = :module_id';
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $tablePrefix;
    private string $fieldsTable;
    private string $sectionsTable;

    /**
     * ModuleFieldReorderService constructor.
     *
     * @param PDO                  $pdo             Database connection handle.
     * @param string|null          $tablePrefix     Optional canonical tier table prefix (p_, h_, c_, s_).
     * @param PermissionGuard|null $permissionGuard Optional CBAC guard enforcing field schema permissions.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Allowed prefixes: p_, h_, c_, s_.', $resolved)
            );
        }

        $this->tablePrefix = $tier->prefix();
        $this->fieldsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $this->sectionsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_section_records');
    }

    /**
     * Executes field reordering safely within a database transaction without overriding outer transactions.
     *
     * @param array<string, mixed>   $body     Request payload containing order definitions.
     * @param int                    $moduleId Target module primary ID.
     * @param PermissionContext|null $context  Optional actor security context (required when guard is injected).
     * @return int Number of updated records, or -1 when payload format is invalid.
     * @throws InvalidArgumentException When any referenced section_id does not belong to target module_id.
     * @throws PermissionDeniedException When CBAC check fails.
     */
    public function reorder(array $body, int $moduleId, ?PermissionContext $context = null): int
    {
        $this->assertAuthorized($context);

        $items = $body['items'] ?? null;
        $sectionsMap = $body['sections'] ?? null;
        /** @var mixed $orderRaw */
        $orderRaw = $body['order'] ?? $body['field_ids'] ?? [];

        $startedTransaction = !$this->pdo->inTransaction();
        if ($startedTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $updatedCount = $this->processReorderPayload($items, $sectionsMap, $orderRaw, $moduleId);
            if ($updatedCount === -1) {
                $this->rollbackIfStarted($startedTransaction);

                return -1;
            }

            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $updatedCount;
        } catch (Exception $e) {
            $this->rollbackIfStarted($startedTransaction);
            throw $e;
        }
    }

    private function assertAuthorized(?PermissionContext $context): void
    {
        if ($this->permissionGuard === null && $context === null) {
            return;
        }

        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_SYSTEM_MODULES);
        }

        $guard = $this->permissionGuard ?? new PermissionGuard(
            profileRepo: new SqlProfilePermissionRepository($this->pdo, tablePrefix: $this->tablePrefix)
        );
        $allowed = $guard->canAction($context, self::ACTION_MANAGE_FIELDS, self::MODULE_SYSTEM_MODULES)
            || $guard->canTool($context, self::TOOL_MODULE_BUILDER);

        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_SYSTEM_MODULES);
        }
    }

    private function rollbackIfStarted(bool $startedTransaction): void
    {
        if ($startedTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * Dispatches reordering based on available payload structure.
     */
    private function processReorderPayload(
        mixed $items,
        mixed $sectionsMap,
        mixed $orderRaw,
        int $moduleId
    ): int {
        return match (true) {
            is_array($items) && $items !== [] => $this->reorderItems($items, $moduleId),
            is_array($sectionsMap) && $sectionsMap !== [] => $this->reorderSectionsMap($sectionsMap, $moduleId),
            is_array($orderRaw) && $orderRaw !== [] => $this->reorderFlatList($orderRaw, $moduleId),
            default => -1,
        };
    }

    /**
     * Reorders fields by items array with explicit section_id and sort_order.
     *
     * @param array<mixed> $items    List of item payload arrays.
     * @param int          $moduleId Module primary ID.
     * @return int Number of updated fields.
     */
    private function reorderItems(array $items, int $moduleId): int
    {
        $normalizedItems = $this->normalizeAndValidateItems($items, $moduleId);
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->fieldsTable} SET `sort_order` = :sort_order, "
            . '`section_id` = :section_id, `updated_at` = :updated_at '
            . self::WHERE_ID_AND_MODULE
        );
        $now = date(self::SQL_DATETIME_FORMAT);
        $updatedCount = 0;

        foreach ($normalizedItems as $entry) {
            $stmt->execute([
                ':sort_order' => $entry['sort_order'],
                ':section_id' => $entry['section_id'],
                ':updated_at' => $now,
                ':id'         => $entry['id'],
                ':module_id'  => $moduleId,
            ]);
            $updatedCount++;
        }

        return $updatedCount;
    }

    /**
     * @param array<mixed> $items
     * @return list<array{id: int, section_id: int|null, sort_order: int}>
     */
    private function normalizeAndValidateItems(array $items, int $moduleId): array
    {
        $entries = [];
        $sectionIds = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $fieldId = (int) ($item['id'] ?? 0);
            if ($fieldId <= 0) {
                continue;
            }
            $secId = $this->parseSectionId($item['section_id'] ?? null, $moduleId);
            if ($secId !== null) {
                $sectionIds[] = $secId;
            }
            $entries[] = [
                'id'         => $fieldId,
                'section_id' => $secId,
                'sort_order' => (int) ($item['sort_order'] ?? 10),
            ];
        }

        $this->assertSectionsBelongToModule($moduleId, $sectionIds);

        return $entries;
    }

    /**
     * Reorders fields by section mapping dictionary.
     *
     * @param array<string|int, mixed> $sectionsMap Map of section IDs to lists of field IDs.
     * @param int                      $moduleId    Module primary ID.
     * @return int Number of updated fields.
     */
    private function reorderSectionsMap(array $sectionsMap, int $moduleId): int
    {
        $parsedGroups = $this->parseAndValidateSectionGroups($sectionsMap, $moduleId);
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->fieldsTable} SET `sort_order` = :sort_order, "
            . '`section_id` = :section_id, `updated_at` = :updated_at '
            . self::WHERE_ID_AND_MODULE
        );
        $now = date(self::SQL_DATETIME_FORMAT);
        $updatedCount = 0;

        foreach ($parsedGroups as $group) {
            $sortIndex = 10;
            foreach ($group['field_ids'] as $fieldId) {
                $stmt->execute([
                    ':sort_order' => $sortIndex,
                    ':section_id' => $group['section_id'],
                    ':updated_at' => $now,
                    ':id'         => $fieldId,
                    ':module_id'  => $moduleId,
                ]);
                $sortIndex += 10;
                $updatedCount++;
            }
        }

        return $updatedCount;
    }

    /**
     * @param array<string|int, mixed> $sectionsMap
     * @return list<array{section_id: int|null, field_ids: list<int>}>
     */
    private function parseAndValidateSectionGroups(array $sectionsMap, int $moduleId): array
    {
        $groups = [];
        $sectionIds = [];

        foreach ($sectionsMap as $secKey => $rawFieldIds) {
            if (!is_array($rawFieldIds)) {
                continue;
            }
            $secId = $this->parseSectionId($secKey, $moduleId);
            if ($secId !== null) {
                $sectionIds[] = $secId;
            }
            $validFieldIds = array_values(array_filter(
                array_map('intval', $rawFieldIds),
                static fn(int $id): bool => $id > 0
            ));
            $groups[] = ['section_id' => $secId, 'field_ids' => $validFieldIds];
        }

        $this->assertSectionsBelongToModule($moduleId, $sectionIds);

        return $groups;
    }

    private function parseSectionId(mixed $rawSectionId, int $moduleId): ?int
    {
        if ($rawSectionId === null || $rawSectionId === '' || $rawSectionId === 0 || $rawSectionId === '0') {
            return null;
        }
        if (!is_numeric($rawSectionId)) {
            return null;
        }
        $secId = (int) $rawSectionId;
        if ($secId < 0) {
            throw new InvalidArgumentException(
                sprintf('Section #%d does not belong to module #%d.', $secId, $moduleId)
            );
        }

        return $secId > 0 ? $secId : null;
    }

    /**
     * Verifies every referenced section ID belongs to the target module.
     *
     * @param list<int> $sectionIds
     */
    private function assertSectionsBelongToModule(int $moduleId, array $sectionIds): void
    {
        $uniqueIds = array_values(array_unique($sectionIds));
        if ($uniqueIds === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->sectionsTable} WHERE `module_id` = ? AND `id` IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$moduleId], $uniqueIds));
        $ownedIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        foreach ($uniqueIds as $secId) {
            if (!in_array($secId, $ownedIds, true)) {
                throw new InvalidArgumentException(
                    sprintf('Section #%d does not belong to module #%d.', $secId, $moduleId)
                );
            }
        }
    }

    /**
     * Reorders flat field IDs list sequentially.
     *
     * @param array<mixed> $orderRaw List of ordered field IDs.
     * @param int          $moduleId Module primary ID.
     * @return int Number of updated fields.
     */
    private function reorderFlatList(array $orderRaw, int $moduleId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->fieldsTable} SET `sort_order` = :sort_order, `updated_at` = :updated_at "
            . self::WHERE_ID_AND_MODULE
        );
        $now = date(self::SQL_DATETIME_FORMAT);
        $sortIndex = 10;
        $updatedCount = 0;

        foreach ($orderRaw as $rawId) {
            $fieldId = (int) $rawId;
            if ($fieldId > 0) {
                $stmt->execute([
                    ':sort_order' => $sortIndex,
                    ':updated_at' => $now,
                    ':id'         => $fieldId,
                    ':module_id'  => $moduleId,
                ]);
                $sortIndex += 10;
                $updatedCount++;
            }
        }

        return $updatedCount;
    }
}
