<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Handles cascading cleanup of field references from filters and many-to-many configurations
 * strictly within the target architectural tier prefix (p_, h_, c_, s_).
 */
final readonly class UniversalFieldCleanupService
{
    private string $tablePrefix;

    public function __construct(
        private UniversalPersistenceManager $persistence,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = $this->assertAllowedPrefix($resolved);
    }

    /**
     * Cleans up references to a deleted field from filter and relation records.
     *
     * @param string      $fieldKey    Field identifier.
     * @param int         $moduleId    Module ID.
     * @param string|null $tablePrefix Optional target tier prefix override (p_, h_, c_, s_).
     * @throws InvalidArgumentException When the supplied tier prefix is not one of p_, h_, c_, s_.
     */
    public function cleanupFieldReferences(string $fieldKey, int $moduleId, ?string $tablePrefix = null): void
    {
        $prefix = $tablePrefix !== null ? $this->assertAllowedPrefix($tablePrefix) : $this->tablePrefix;
        $this->cleanupFilterReferences($fieldKey, $moduleId, $prefix);
        $this->cleanupRelationMmReferences($fieldKey, $moduleId, $prefix);
    }

    private function assertAllowedPrefix(string $prefix): string
    {
        $tier = AppTier::tryFromPrefix($prefix);
        if ($tier === null || $tier->prefix() !== $prefix) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Allowed prefixes: p_, h_, c_, s_.', $prefix)
            );
        }

        return $tier->prefix();
    }

    /**
     * Cleans up deleted field references in filter records for the target tier.
     */
    private function cleanupFilterReferences(string $fieldKey, int $moduleId, string $prefix): void
    {
        $pdo = $this->persistence->getPdo();
        $filterTable = SqlIdentifierValidator::quote($prefix . 'core_filter_records');
        $stmt = $pdo->prepare(
            "SELECT `id`, `visible_fields`, `conditions` FROM {$filterTable} WHERE `module_id` = :mod_id"
        );
        $stmt->execute([':mod_id' => $moduleId]);
        /** @var array<int, array{id: int, visible_fields: string|null, conditions: string|null}> $filters */
        $filters = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $updFilter = $pdo->prepare(
            "UPDATE {$filterTable} SET `visible_fields` = :vis, `conditions` = :cond WHERE `id` = :id"
        );
        foreach ($filters as $flt) {
            $vis = $this->decodeJsonArray($flt['visible_fields']);
            $conds = $this->decodeJsonArray($flt['conditions']);
            $changed = false;

            if (in_array($fieldKey, $vis, true)) {
                $vis = array_values(array_filter($vis, static fn($k): bool => $k !== $fieldKey));
                $changed = true;
            }

            $filteredConds = array_values(array_filter(
                $conds,
                static fn($c): bool => is_array($c) && ($c['field'] ?? '') !== $fieldKey
            ));
            if (count($filteredConds) !== count($conds)) {
                $conds = $filteredConds;
                $changed = true;
            }

            if ($changed) {
                $updFilter->execute([
                    ':vis'  => (string) json_encode($vis),
                    ':cond' => (string) json_encode($conds),
                    ':id'   => $flt['id'],
                ]);
            }
        }
    }

    /**
     * Cleans up deleted field references in many-to-many relation records for the target tier.
     */
    private function cleanupRelationMmReferences(string $fieldKey, int $moduleId, string $prefix): void
    {
        $pdo = $this->persistence->getPdo();
        $mmTable = SqlIdentifierValidator::quote($prefix . 'core_relation_mm_records');
        $mmRels = $this->fetchTargetRelationMmRows($pdo, $mmTable, $moduleId);

        $updMm = $pdo->prepare("UPDATE {$mmTable} SET `visible_fields` = :vis WHERE `id` = :id");
        foreach ($mmRels as $rel) {
            $vis = $this->decodeJsonArray($rel['visible_fields']);
            if (in_array($fieldKey, $vis, true)) {
                $vis = array_values(array_filter($vis, static fn($k): bool => $k !== $fieldKey));
                $updMm->execute([
                    ':vis' => (string) json_encode($vis),
                    ':id'  => $rel['id'],
                ]);
            }
        }
    }

    /**
     * @return array<int, array{id: int, visible_fields: string|null}>
     */
    private function fetchTargetRelationMmRows(PDO $pdo, string $mmTable, int $moduleId): array
    {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $stmt = $pdo->query("SELECT `id`, `target_module_ids`, `visible_fields` FROM {$mmTable}");
            $allRows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $matched = [];
            foreach ($allRows as $row) {
                $targetIds = array_map(
                    'intval',
                    $this->decodeJsonArray(isset($row['target_module_ids']) ? (string) $row['target_module_ids'] : null)
                );
                if (in_array($moduleId, $targetIds, true)) {
                    $matched[] = [
                        'id'             => (int) $row['id'],
                        'visible_fields' => isset($row['visible_fields']) ? (string) $row['visible_fields'] : null,
                    ];
                }
            }

            return $matched;
        }

        $stmtMm = $pdo->prepare(
            "SELECT `id`, `visible_fields` FROM {$mmTable} WHERE JSON_CONTAINS(`target_module_ids`, :mod_id)"
        );
        $stmtMm->execute([':mod_id' => (string) json_encode($moduleId)]);

        return $stmtMm->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Decodes JSON string into an associative array safely.
     *
     * @param string|null $raw Raw JSON string.
     * @return array<mixed>
     */
    private function decodeJsonArray(?string $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
