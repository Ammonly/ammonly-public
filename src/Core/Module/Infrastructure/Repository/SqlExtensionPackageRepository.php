<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Module\Application\Service\ModuleRegistrar;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Contract\LanguagePackageManifestInterface;
use App\Core\Module\Domain\Contract\TemplatePackageManifestInterface;
use App\Core\Module\Domain\Repository\ExtensionPackageRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL repository persisting language and template packages strictly as CRUD records
 * in `core_language_records` (#17) and `core_view_template_records` (#1080).
 */
final readonly class SqlExtensionPackageRepository implements ExtensionPackageRepositoryInterface
{
    private const string SQL_INSERT_REPLACE = 'INSERT OR REPLACE INTO';
    private const string SQL_INSERT = 'INSERT INTO';
    private const string SQL_ID_COL = '`id`, ';
    private const string SQL_ID_PARAM = ':id, ';
    private const string LANGUAGE_COLUMNS = '`id`, `code`, `locale`, `name`, `native_name`, `direction`, '
        . '`flag_icon`, `version`, `package_name`, `is_active`, `is_default`, `sort_order`, `created_by`, `owner`';
    private const string VIEW_TEMPLATE_COLUMNS = '`id`, `code`, `name`, `view_type`, `target_scope`, '
        . '`layout_mode`, `twig_template`, `style_config_json`, `package_code`, `version`, `is_default`, '
        . '`is_active`, `created_by`, `owner`';
    private const string MODULE_COLUMNS = '`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, '
        . '`icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `description`, '
        . '`table_name`, `tier_id`, `tier`, `created_by`, `owner`';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $panelPrefix = AppTier::panel()->prefix();
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::isValid(rtrim($resolved, '_')) ? $resolved : $panelPrefix;
    }

    public function registerCrudModule(CrudModuleManifestInterface $manifest, int $userId = 1): int
    {
        return (new ModuleRegistrar($this->pdo, $this->tablePrefix))->registerModule($manifest, $userId);
    }

    public function upsertLanguageRecord(LanguagePackageManifestInterface $manifest, int $userId = 1): int
    {
        $langTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_language_records');
        $verb = $this->resolveInsertVerb();
        $update = $this->isSqlite() ? '' : ' ON DUPLICATE KEY UPDATE `locale` = VALUES(`locale`), '
            . '`name` = VALUES(`name`), `native_name` = VALUES(`native_name`), `direction` = VALUES(`direction`), '
            . '`flag_icon` = VALUES(`flag_icon`), `version` = VALUES(`version`), '
            . '`package_name` = VALUES(`package_name`), `is_active` = VALUES(`is_active`), '
            . '`is_default` = VALUES(`is_default`), `sort_order` = VALUES(`sort_order`)';

        $recordId = $manifest->getRecordId();
        [$idCol, $idParam] = $recordId !== null ? [self::SQL_ID_COL, self::SQL_ID_PARAM] : ['', ''];
        $sql = "{$verb} {$langTable} ({$idCol}`code`, `locale`, `name`, `native_name`, `direction`, `flag_icon`, "
            . "`version`, `package_name`, `is_active`, `is_default`, `sort_order`, `created_by`, `owner`) VALUES "
            . "({$idParam}:code, :locale, :name, :native, :dir, :flag, :ver, :pkg, :act, :def, :sort, "
            . ":uid1, :uid2){$update}";

        $params = [
            ':code' => $manifest->getLanguageCode(), ':locale' => $manifest->getLocale(),
            ':name' => $manifest->getLabel(), ':native' => $manifest->getNativeName(),
            ':dir' => $manifest->getDirection(), ':flag' => $manifest->getFlagIcon(),
            ':ver' => $manifest->getVersion(), ':pkg' => $manifest->getName(),
            ':act' => $manifest->isActive() ? 1 : 0, ':def' => $manifest->isDefault() ? 1 : 0,
            ':sort' => $manifest->getSortOrder(), ':uid1' => $userId, ':uid2' => $userId,
        ];
        if ($recordId !== null) {
            $params[':id'] = $recordId;
        }
        $this->pdo->prepare($sql)->execute($params);

        $idStmt = $this->pdo->prepare("SELECT `id` FROM {$langTable} WHERE `code` = :code LIMIT 1");
        $idStmt->execute([':code' => $manifest->getLanguageCode()]);

        return (int) $idStmt->fetchColumn();
    }

    public function upsertLanguageAssociations(array $associations): int
    {
        $rawTable = $this->tablePrefix . 'core_language_associations';
        if ($associations === [] || !$this->tableExists($rawTable)) {
            return 0;
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $update = $this->isSqlite() ? '' : ' ON DUPLICATE KEY UPDATE '
            . '`language_code` = VALUES(`language_code`), `association_key` = VALUES(`association_key`)';
        $stmt = $this->pdo->prepare(
            "{$this->resolveInsertVerb()} {$table} (`context`, `entity_id`, `language_code`, `association_key`) "
            . "VALUES (:ctx, :eid, :lang, :akey){$update}"
        );
        foreach ($associations as $a) {
            $stmt->execute([
                ':ctx' => $a['context'], ':eid' => $a['entity_id'],
                ':lang' => $a['language_code'], ':akey' => $a['association_key'],
            ]);
        }
        return count($associations);
    }

    public function upsertThemeRegions(TemplatePackageManifestInterface $manifest, int $userId = 1): int
    {
        $rawTable = $this->tablePrefix . 'core_layout_records';
        if (!$this->tableExists($rawTable)) {
            return 0;
        }
        $positions = $this->resolveNormalizedPositions($manifest);
        $table = SqlIdentifierValidator::quote($rawTable);
        $verb = $this->resolveInsertVerb();
        $update = $this->isSqlite() ? '' : ' ON DUPLICATE KEY UPDATE `display_name` = VALUES(`display_name`)';
        $stmtWithId = null;
        $stmtNoId = null;
        foreach ($positions as $pos) {
            $hasId = isset($pos['id']) && $pos['id'] > 0;
            if ($hasId) {
                $stmtWithId ??= $this->pdo->prepare(
                    "{$verb} {$table} (`id`, `theme_name`, `position_code`, `display_name`, `created_by`, `owner`) "
                    . "VALUES (:id, :theme, :pos, :disp, :uid1, :uid2){$update}"
                );
                $stmt = $stmtWithId;
            } else {
                $stmtNoId ??= $this->pdo->prepare(
                    "{$verb} {$table} (`theme_name`, `position_code`, `display_name`, `created_by`, `owner`) "
                    . "VALUES (:theme, :pos, :disp, :uid1, :uid2){$update}"
                );
                $stmt = $stmtNoId;
            }
            $params = [
                ':theme' => $pos['theme_name'], ':pos' => $pos['position_code'],
                ':disp' => $pos['display_name'], ':uid1' => $userId, ':uid2' => $userId,
            ] + ($hasId ? [':id' => $pos['id']] : []);
            $stmt->execute($params);
        }
        return count($positions);
    }

    public function upsertLayoutAssignments(array $items, int $userId = 1): int
    {
        $rawTable = $this->tablePrefix . 'core_layout_assignments';
        if ($items === [] || !$this->tableExists($rawTable)) {
            return 0;
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $verb = $this->resolveInsertVerb();
        $update = $this->isSqlite() ? '' : ' ON DUPLICATE KEY UPDATE `block_class` = VALUES(`block_class`), '
            . '`sort_order` = VALUES(`sort_order`), `is_active` = VALUES(`is_active`)';
        $stmtWithId = null;
        $stmtNoId = null;
        foreach ($items as $item) {
            $hasId = isset($item['id']) && (int) $item['id'] > 0;
            if ($hasId) {
                $stmtWithId ??= $this->pdo->prepare(
                    "{$verb} {$table} (`id`, `position_id`, `block_class`, `sort_order`, `is_active`, "
                    . "`created_by`, `owner`) VALUES (:id, :pos, :cls, :sort, :act, :uid1, :uid2){$update}"
                );
                $stmt = $stmtWithId;
            } else {
                $stmtNoId ??= $this->pdo->prepare(
                    "{$verb} {$table} (`position_id`, `block_class`, `sort_order`, `is_active`, "
                    . "`created_by`, `owner`) VALUES (:pos, :cls, :sort, :act, :uid1, :uid2){$update}"
                );
                $stmt = $stmtNoId;
            }
            $params = [
                ':pos' => (int) $item['position_id'], ':cls' => (string) $item['block_class'],
                ':sort' => (int) ($item['sort_order'] ?? 10),
                ':act' => isset($item['is_active']) ? (int) $item['is_active'] : 1,
                ':uid1' => $userId, ':uid2' => $userId,
            ] + ($hasId ? [':id' => (int) $item['id']] : []);
            $stmt->execute($params);
        }
        return count($items);
    }

    public function upsertViewTemplates(
        string $packageCode, array $templates, int $userId = 1, string $version = '1.0.0',
    ): int {
        return (new ViewTemplatePackageUpserter($this->pdo, $this->tablePrefix))
            ->upsertMany($packageCode, $templates, $userId, $version);
    }

    public function findLanguagePackageRecord(string $codeOrPackage): ?array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_language_records');
        $cols = self::LANGUAGE_COLUMNS;
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$table} WHERE `code` = :c OR `package_name` = :p LIMIT 1");
        $stmt->execute([':c' => $codeOrPackage, ':p' => $codeOrPackage]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findViewTemplatesByPackage(string $codeOrPackage): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_view_template_records');
        $cols = self::VIEW_TEMPLATE_COLUMNS;
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM {$table} WHERE `code` = :c OR `package_code` = :p ORDER BY `id` ASC"
        );
        $stmt->execute([':c' => $codeOrPackage, ':p' => $codeOrPackage]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function findModuleRecordByName(string $name): ?array
    {
        $rawTable = $this->tablePrefix . 'core_module_records';
        if (!$this->tableExists($rawTable)) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = self::MODULE_COLUMNS;
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$table} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array{id?: int, theme_name: string, position_code: string, display_name: string}> */
    private function resolveNormalizedPositions(TemplatePackageManifestInterface $manifest): array
    {
        $explicit = $manifest->getPositions();
        if ($explicit === []) {
            return array_map(static fn(string $r): array => [
                'theme_name' => $manifest->getThemeName(), 'position_code' => $r,
                'display_name' => ucwords(str_replace(['-', '_'], ' ', $r)),
            ], $manifest->getRegions());
        }

        $out = [];
        foreach ($explicit as $pos) {
            $code = trim((string) ($pos['position_code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $entry = [
                'theme_name' => trim((string) ($pos['theme_name'] ?? $manifest->getThemeName())),
                'position_code' => $code,
                'display_name' => trim((string) (
                    $pos['display_name'] ?? ucwords(str_replace(['-', '_'], ' ', $code))
                )),
            ];
            if (isset($pos['id']) && (int) $pos['id'] > 0) {
                $entry['id'] = (int) $pos['id'];
            }
            $out[] = $entry;
        }

        return $out;
    }

    private function tableExists(string $rawTable): bool
    {
        if (!SqlIdentifierValidator::isValid($rawTable)) {
            return false;
        }
        $sql = $this->isSqlite()
            ? "SELECT `name` FROM `sqlite_master` WHERE `type` = 'table' AND `name` = :t"
            : 'SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` '
                . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :t LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':t' => $rawTable]);

        return $stmt->fetchColumn() !== false;
    }

    private function isSqlite(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function resolveInsertVerb(): string
    {
        return $this->isSqlite() ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
    }
}
