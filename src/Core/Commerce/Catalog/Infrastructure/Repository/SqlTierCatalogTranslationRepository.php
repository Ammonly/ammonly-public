<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Commerce\Catalog\Domain\Model\CatalogEntityTranslation;
use App\Core\Commerce\Catalog\Domain\Repository\CmsCatalogTranslationRepositoryInterface;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * PDO-backed repository for `s_mod_product_translations_records` and `s_mod_service_translations_records`
 * with batch hydration (`IN (...)`), atomic transaction concurrency locks, and SQLite/MariaDB portability.
 */
final readonly class SqlTierCatalogTranslationRepository implements CmsCatalogTranslationRepositoryInterface
{
    private const string PAYLOAD_COLS =
        '`unit`, `short_description`, `full_description`, `meta_title`, `meta_description`';

    public function __construct(private PDO $pdo)
    {
    }

    /** {@inheritdoc} */
    public function findTranslationsForEntity(string $entityType, int $entityId): array
    {
        return $entityId <= 0 ? [] : ($this->findAllTranslationsBatch($entityType, [$entityId])[$entityId] ?? []);
    }

    /** {@inheritdoc} */
    public function findBatchForEntities(string $entityType, array $entityIds, string $languageCode): array
    {
        $normLang = strtolower(trim($languageCode));
        $ids = $this->normalizePositiveIds($entityIds);
        $meta = $this->resolveTableMeta($entityType);
        if ($ids === [] || $normLang === '' || $normLang === '*' || !$this->tableExists($meta['table'])) {
            return [];
        }
        $phs = [];
        $params = [':lang_exact' => $normLang, ':lang_short' => substr($normLang, 0, 2)];
        foreach ($ids as $idx => $id) {
            $ph = ":eid_{$idx}";
            $phs[] = $ph;
            $params[$ph] = $id;
        }
        $inList = implode(', ', $phs);
        $sql = "SELECT `{$meta['fk']}` AS `entity_id`, `language_code`, `{$meta['name_col']}` AS `name`, `slug`, "
            . self::PAYLOAD_COLS . " FROM `{$meta['table']}` WHERE `{$meta['fk']}` IN ({$inList}) "
            . 'AND (`language_code` = :lang_exact OR `language_code` = :lang_short)';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hydrated = $this->hydrateRow($meta['type'], $row);
            if (!isset($map[$hydrated->entityId]) || $hydrated->languageCode === $normLang) {
                $map[$hydrated->entityId] = $hydrated;
            }
        }
        return $map;
    }

    /** {@inheritdoc} */
    public function findAllTranslationsBatch(string $entityType, array $entityIds): array
    {
        $ids = $this->normalizePositiveIds($entityIds);
        $meta = $this->resolveTableMeta($entityType);
        if ($ids === [] || !$this->tableExists($meta['table'])) {
            return [];
        }
        $phs = [];
        $params = [];
        foreach ($ids as $idx => $id) {
            $ph = ":aid_{$idx}";
            $phs[] = $ph;
            $params[$ph] = $id;
        }
        $inList = implode(', ', $phs);
        $sql = "SELECT `{$meta['fk']}` AS `entity_id`, `language_code`, `{$meta['name_col']}` AS `name`, `slug`, "
            . self::PAYLOAD_COLS . " FROM `{$meta['table']}` WHERE `{$meta['fk']}` IN ({$inList}) "
            . 'ORDER BY `language_code` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hydrated = $this->hydrateRow($meta['type'], $row);
            $grouped[$hydrated->entityId][$hydrated->languageCode] = $hydrated;
        }
        return $grouped;
    }

    /** {@inheritdoc} */
    public function findByLocalizedSlug(
        string $entityType, string $slug, ?string $preferredLocale = null
    ): ?CatalogEntityTranslation {
        $cleanSlug = strtolower(trim($slug, " \t\n\r\0\x0B/"));
        $meta = $this->resolveTableMeta($entityType);
        if ($cleanSlug === '' || !$this->tableExists($meta['table'])) {
            return null;
        }
        $sql = "SELECT `{$meta['fk']}` AS `entity_id`, `language_code`, `{$meta['name_col']}` AS `name`, `slug`, "
            . self::PAYLOAD_COLS . " FROM `{$meta['table']}` WHERE `slug` = :slug ORDER BY `id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':slug' => $cleanSlug]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }
        $selected = $this->selectPreferredSlugRow($rows, (string) $preferredLocale);

        return $this->hydrateRow($meta['type'], $selected);
    }

    /** {@inheritdoc} */
    public function parentEntityExists(string $entityType, int $entityId): bool
    {
        return $this->findParentAuthorizationRecord($entityType, $entityId) !== null;
    }

    /** {@inheritdoc} */
    public function findParentAuthorizationRecord(string $entityType, int $entityId): ?array
    {
        $meta = $this->resolveTableMeta($entityType);
        if ($entityId <= 0 || !$this->tableExists($meta['parent_table'])) {
            return null;
        }
        $available = SqlTableSchemaHelper::getTableColumns($this->pdo, $meta['parent_table']);
        $selectCols = ['`id`'];
        foreach (['special_access', 'owner', 'owner_id', 'created_by', 'company_id'] as $candidate) {
            if (isset($available[$candidate])) {
                $selectCols[] = "`{$candidate}`";
            }
        }
        $sql = 'SELECT ' . implode(', ', $selectCols) . " FROM `{$meta['parent_table']}` WHERE `id` = :id LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $entityId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function upsertTranslation(CatalogEntityTranslation $translation): CatalogEntityTranslation
    {
        $meta = $this->resolveTableMeta($translation->entityType);
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->assertParentAndSlugAvailable($meta, $translation);
            $this->executePortableUpsert($meta, $translation);
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $translation;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function deleteTranslation(string $entityType, int $entityId, string $languageCode): bool
    {
        $meta = $this->resolveTableMeta($entityType);
        $normLang = strtolower(trim($languageCode));
        if ($entityId <= 0 || $normLang === '' || !$this->tableExists($meta['table'])) {
            return false;
        }
        $stmt = $this->pdo->prepare(
            "DELETE FROM `{$meta['table']}` WHERE `{$meta['fk']}` = :eid AND `language_code` = :lang"
        );
        $stmt->execute([':eid' => $entityId, ':lang' => $normLang]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function selectPreferredSlugRow(array $rows, string $preferredLocale): array
    {
        $pref = strtolower(trim($preferredLocale));
        if ($pref !== '' && $pref !== '*') {
            $prefShort = substr($pref, 0, 2);
            foreach ($rows as $row) {
                $rowLang = strtolower(trim((string) ($row['language_code'] ?? '')));
                if ($rowLang === $pref || substr($rowLang, 0, 2) === $prefShort) {
                    return $row;
                }
            }
        }
        return $rows[0];
    }

    /** @param list<int> $entityIds @return list<int> */
    private function normalizePositiveIds(array $entityIds): array
    {
        $filtered = array_filter(array_map('intval', $entityIds), static fn(int $id): bool => $id > 0);
        return array_values(array_unique($filtered));
    }

    /** @param array{type: string, table: string, parent_table: string, fk: string, name_col: string} $meta */
    private function assertParentAndSlugAvailable(array $meta, CatalogEntityTranslation $t): void
    {
        $forUpdate = $this->isSqlite() ? '' : ' FOR UPDATE';
        $pStmt = $this->pdo->prepare("SELECT `id` FROM `{$meta['parent_table']}` WHERE `id` = :id{$forUpdate}");
        $pStmt->execute([':id' => $t->entityId]);
        if ($pStmt->fetchColumn() === false) {
            throw new InvalidArgumentException("Target {$meta['type']} #{$t->entityId} does not exist.");
        }

        $baseDup = $this->pdo->prepare(
            "SELECT `id` FROM `{$meta['parent_table']}` WHERE `slug` = :slug AND `id` != :id LIMIT 1"
        );
        $baseDup->execute([':slug' => $t->slug, ':id' => $t->entityId]);
        $transDup = $this->pdo->prepare(
            "SELECT `{$meta['fk']}` FROM `{$meta['table']}` "
            . "WHERE `language_code` = :lang AND `slug` = :slug AND `{$meta['fk']}` != :id LIMIT 1"
        );
        $transDup->execute([':lang' => $t->languageCode, ':slug' => $t->slug, ':id' => $t->entityId]);
        if ($baseDup->fetchColumn() !== false || $transDup->fetchColumn() !== false) {
            throw new InvalidArgumentException("Slug '{$t->slug}' is already in use by another {$meta['type']}.");
        }
    }

    /** @param array{type: string, table: string, parent_table: string, fk: string, name_col: string} $meta */
    private function executePortableUpsert(array $meta, CatalogEntityTranslation $t): void
    {
        $cols = "(`{$meta['fk']}`, `language_code`, `{$meta['name_col']}`, `slug`, " . self::PAYLOAD_COLS . ')';
        $vals = '(:eid, :lang, :name, :slug, :unit, :short_desc, :full_desc, :meta_title, :meta_desc)';
        $sql = $this->isSqlite()
            ? "INSERT INTO `{$meta['table']}` {$cols} VALUES {$vals} "
                . "ON CONFLICT(`{$meta['fk']}`, `language_code`) DO UPDATE SET "
                . "`{$meta['name_col']}` = excluded.`{$meta['name_col']}`, `slug` = excluded.`slug`, "
                . '`unit` = excluded.`unit`, `short_description` = excluded.`short_description`, '
                . '`full_description` = excluded.`full_description`, `meta_title` = excluded.`meta_title`, '
                . '`meta_description` = excluded.`meta_description`, `updated_at` = CURRENT_TIMESTAMP'
            : "INSERT INTO `{$meta['table']}` {$cols} VALUES {$vals} ON DUPLICATE KEY UPDATE "
                . "`{$meta['name_col']}` = VALUES(`{$meta['name_col']}`), `slug` = VALUES(`slug`), "
                . '`unit` = VALUES(`unit`), `short_description` = VALUES(`short_description`), '
                . '`full_description` = VALUES(`full_description`), `meta_title` = VALUES(`meta_title`), '
                . '`meta_description` = VALUES(`meta_description`), `updated_at` = CURRENT_TIMESTAMP(6)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':eid'        => $t->entityId,
            ':lang'       => $t->languageCode,
            ':name'       => $t->name,
            ':slug'       => $t->slug,
            ':unit'       => $t->unit,
            ':short_desc' => $t->shortDescription,
            ':full_desc'  => $t->fullDescription,
            ':meta_title' => $t->metaTitle,
            ':meta_desc'  => $t->metaDescription,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function hydrateRow(string $entityType, array $row): CatalogEntityTranslation
    {
        return new CatalogEntityTranslation(
            entityType: $entityType,
            entityId: (int) $row['entity_id'],
            languageCode: (string) $row['language_code'],
            name: (string) $row['name'],
            slug: (string) $row['slug'],
            fields: [
                'unit'              => isset($row['unit']) ? (string) $row['unit'] : null,
                'short_description' => isset($row['short_description']) ? (string) $row['short_description'] : null,
                'full_description'  => isset($row['full_description']) ? (string) $row['full_description'] : null,
                'meta_title'        => isset($row['meta_title']) ? (string) $row['meta_title'] : null,
                'meta_description'  => isset($row['meta_description']) ? (string) $row['meta_description'] : null,
            ],
        );
    }

    /** @return array{type: string, table: string, parent_table: string, fk: string, name_col: string} */
    private function resolveTableMeta(string $entityType): array
    {
        $shopProductsTable = ActiveTierContext::tier()->moduleTable('products');
        $shopServicesTable = ActiveTierContext::tier()->moduleTable('services');
        $norm = strtolower(trim($entityType));
        return match ($norm) {
            'product', 'products' => [
                'type' => 'product', 'table' => ActiveTierContext::tier()->moduleTable('product_translations'),
                'parent_table' => $shopProductsTable, 'fk' => 'product_id', 'name_col' => 'product_name',
            ],
            'service', 'services' => [
                'type' => 'service', 'table' => ActiveTierContext::tier()->moduleTable('service_translations'),
                'parent_table' => $shopServicesTable, 'fk' => 'service_id', 'name_col' => 'service_name',
            ],
            default => throw new InvalidArgumentException("Unsupported catalog entity type: {$entityType}"),
        };
    }

    private function tableExists(string $table): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [];
    }

    private function isSqlite(): bool
    {
        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }
}
