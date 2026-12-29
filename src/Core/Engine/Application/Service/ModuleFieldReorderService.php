<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineFieldSchemaRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineFieldSchemaRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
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
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $tablePrefix;
    private EngineFieldSchemaRepositoryInterface $fieldRepo;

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
        private ?PermissionGuard $permissionGuard = null,
        ?EngineFieldSchemaRepositoryInterface $fieldRepo = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Allowed prefixes: p_, h_, c_, s_.', $resolved)
            );
        }

        $this->tablePrefix = $tier->prefix();
        $this->fieldRepo = $fieldRepo ?? new SqlEngineFieldSchemaRepository($this->pdo, $this->tablePrefix);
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
        [$entries, $sectionIds] = $this->normalizeItems($items, $moduleId);

        return $this->fieldRepo->applyFieldReorderBatch(
            $moduleId,
            $sectionIds,
            $entries,
            true,
            date(self::SQL_DATETIME_FORMAT)
        );
    }

    /**
     * @param array<mixed> $items
     * @return array{0: list<array{id: int, section_id: int|null, sort_order: int}>, 1: list<int>}
     */
    private function normalizeItems(array $items, int $moduleId): array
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

        return [$entries, $sectionIds];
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
        [$parsedGroups, $sectionIds] = $this->parseSectionGroups($sectionsMap, $moduleId);
        $updates = [];
        foreach ($parsedGroups as $group) {
            $sortIndex = 10;
            foreach ($group['field_ids'] as $fieldId) {
                $updates[] = [
                    'id'         => $fieldId,
                    'section_id' => $group['section_id'],
                    'sort_order' => $sortIndex,
                ];
                $sortIndex += 10;
            }
        }

        return $this->fieldRepo->applyFieldReorderBatch(
            $moduleId,
            $sectionIds,
            $updates,
            true,
            date(self::SQL_DATETIME_FORMAT)
        );
    }

    /**
     * @param array<string|int, mixed> $sectionsMap
     * @return array{0: list<array{section_id: int|null, field_ids: list<int>}>, 1: list<int>}
     */
    private function parseSectionGroups(array $sectionsMap, int $moduleId): array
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

        return [$groups, $sectionIds];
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
     * Reorders flat field IDs list sequentially.
     *
     * @param array<mixed> $orderRaw List of ordered field IDs.
     * @param int          $moduleId Module primary ID.
     * @return int Number of updated fields.
     */
    private function reorderFlatList(array $orderRaw, int $moduleId): int
    {
        $updates = [];
        $sortIndex = 10;
        foreach ($orderRaw as $rawId) {
            $fieldId = (int) $rawId;
            if ($fieldId > 0) {
                $updates[] = ['id' => $fieldId, 'sort_order' => $sortIndex, 'section_id' => null];
                $sortIndex += 10;
            }
        }

        return $this->fieldRepo->applyFieldReorderBatch(
            $moduleId,
            [],
            $updates,
            false,
            date(self::SQL_DATETIME_FORMAT)
        );
    }
}
