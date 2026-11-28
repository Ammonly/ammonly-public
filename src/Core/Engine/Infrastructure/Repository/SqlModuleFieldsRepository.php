<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\ModuleFieldsRepositoryInterface;
use App\Core\Search\Application\Service\SearchIndexOptimizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Exception;

/**
 * SQL persistence implementation of ModuleFieldsRepositoryInterface.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlModuleFieldsRepository implements ModuleFieldsRepositoryInterface
{
    private const string WHERE_ID_AND_MODULE = ' WHERE id = :id AND module_id = :module_id';
    private const array ALLOWED_FLAG_COLUMNS = [
        'is_mandatory',
        'is_required',
        'is_unique',
        'is_readonly',
        'is_sortable',
        'is_filterable',
        'is_summary',
        'is_quick_create',
        'is_global_search',
        'is_list_visible',
        'special_access',
    ];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * {@inheritdoc}
     */
    public function listFields(int $moduleId): array
    {
        $sql = 'SELECT f.id, f.module_id, f.uitype_id, f.field_key, f.label, '
            . 'f.section_id, s.label AS section_label, '
            . 'f.column_expression, f.column_expression AS column_name, '
            . 'f.is_mandatory, f.is_mandatory AS is_required, '
            . 'f.is_unique, f.is_system, f.is_readonly, '
            . 'f.is_sortable, f.is_filterable, '
            . 'f.is_summary, f.is_quick_create, f.is_global_search, '
            . 'f.sort_order, f.filter_options AS options, f.validation_rules, '
            . 'f.default_value, f.placeholder, f.hidden_views, '
            . 'u.name AS uitype_name, u.label AS uitype_label, '
            . 'u.category AS uitype_category '
            . "FROM `{$this->tablePrefix}core_field_records` f "
            . "JOIN `{$this->tablePrefix}core_uitype_records` u ON u.id = f.uitype_id "
            . "LEFT JOIN `{$this->tablePrefix}core_section_records` s ON s.id = f.section_id "
            . 'WHERE f.module_id = :module_id '
            . 'ORDER BY f.sort_order ASC, f.id ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':module_id' => $moduleId]);
            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlModuleFieldsRepository] listFields error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function listSections(int $moduleId): array
    {
        $sql = 'SELECT id, name, label, icon_class, sort_order '
            . "FROM `{$this->tablePrefix}core_section_records` "
            . 'WHERE module_id = :module_id AND is_active = 1 '
            . 'ORDER BY sort_order ASC, id ASC';

        try {
            $secStmt = $this->pdo->prepare($sql);
            $secStmt->execute([':module_id' => $moduleId]);
            /** @var array<int, array<string, mixed>> */
            return $secStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlModuleFieldsRepository] listSections error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function findField(int $moduleId, int $fieldId): ?array
    {
        $sql = "SELECT id, is_system FROM `{$this->tablePrefix}core_field_records` "
            . 'WHERE id = :id AND module_id = :module_id';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $fieldId, ':module_id' => $moduleId]);
            /** @var array{id: int|string, is_system: int|bool}|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlModuleFieldsRepository] findField error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deleteField(int $moduleId, int $fieldId): bool
    {
        $sql = "DELETE FROM `{$this->tablePrefix}core_field_records` WHERE id = :id AND module_id = :module_id";

        try {
            $deleteStmt = $this->pdo->prepare($sql);

            return $deleteStmt->execute([':id' => $fieldId, ':module_id' => $moduleId]);
        } catch (\PDOException $e) {
            error_log('[SqlModuleFieldsRepository] deleteField error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function findValidationRules(int $moduleId, int $fieldId): ?array
    {
        $sql = "SELECT id, validation_rules FROM `{$this->tablePrefix}core_field_records` "
            . self::WHERE_ID_AND_MODULE;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $fieldId, ':module_id' => $moduleId]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlModuleFieldsRepository] findValidationRules error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updateValidationRules(int $fieldId, string $encodedRules): bool
    {
        $sql = "UPDATE `{$this->tablePrefix}core_field_records` "
            . 'SET validation_rules = :rules, updated_at = NOW() WHERE id = :id';

        try {
            $upd = $this->pdo->prepare($sql);

            return $upd->execute([':rules' => $encodedRules, ':id' => $fieldId]);
        } catch (\PDOException $e) {
            error_log('[SqlModuleFieldsRepository] updateValidationRules error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function findFieldFlag(int $moduleId, int $fieldId, string $columnName): ?array
    {
        $safeCol = $this->assertAllowedFlagColumn($columnName);
        $safeTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $sql = "SELECT id, {$safeCol}, is_system FROM {$safeTable}" . self::WHERE_ID_AND_MODULE;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $fieldId, ':module_id' => $moduleId]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlModuleFieldsRepository] findFieldFlag error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updateFieldFlag(int $fieldId, string $columnName, int $newVal): bool
    {
        $safeCol = $this->assertAllowedFlagColumn($columnName);
        $safeTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $sql = "UPDATE {$safeTable} SET {$safeCol} = :val, updated_at = NOW() WHERE id = :id";

        try {
            $upd = $this->pdo->prepare($sql);
            $ok = $upd->execute([':val' => $newVal, ':id' => $fieldId]);
            if ($ok && $columnName === 'is_global_search') {
                $this->synchronizeSearchIndexForField($fieldId);
            }

            return $ok;
        } catch (\PDOException $e) {
            error_log('[SqlModuleFieldsRepository] updateFieldFlag error: ' . $e->getMessage());

            return false;
        }
    }

    private function assertAllowedFlagColumn(string $columnName): string
    {
        return SqlIdentifierValidator::quote(
            SqlIdentifierValidator::assertWhitelisted($columnName, self::ALLOWED_FLAG_COLUMNS)
        );
    }

    private function synchronizeSearchIndexForField(int $fieldId): void
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT module_id FROM `{$this->tablePrefix}core_field_records` WHERE id = :id LIMIT 1"
            );
            $stmt->execute([':id' => $fieldId]);
            $moduleId = (int) ($stmt->fetchColumn() ?: 0);
            if ($moduleId > 0) {
                (new SearchIndexOptimizer($this->pdo))->synchronizeFieldIndex(
                    $moduleId,
                    $fieldId,
                    $this->tablePrefix
                );
            }
        } catch (Exception $e) {
            error_log('[SqlModuleFieldsRepository] synchronizeSearchIndexForField error: ' . $e->getMessage());
        }
    }
}
