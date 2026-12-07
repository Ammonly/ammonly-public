<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * SQL Repository for ViewTemplate definitions (`{prefix}core_view_template_records`).
 *
 * Resolves the active tier table dynamically (`p_`, `h_`, `c_`, `s_`) so restricted tier DB credentials
 * (such as `usr_shop`) never cross-query `p_core_view_template_records`, and caches lookups per request.
 *
 * @package App\Core\Template\Infrastructure\Repository
 */
final class SqlViewTemplateRepository implements ResettableCacheInterface
{
    private const string BASE_COLUMNS = '`id`, `code`, `name`, `view_type`, `layout_mode`, `twig_template`, '
        . '`header_variant`, `container_width`, `color_primary`, `color_accent`, `font_family`, '
        . '`style_config_json`, `widgets_enabled`, `is_default`, `is_active`, `special_access`';
    private const array OPTIONAL_COLUMNS = [
        'package_code', 'version', 'updated_at', 'description',
        'sticky_header', 'fluid_container', 'color_header_bg', 'color_body_bg', 'logo_url',
        'login_twig_template', 'component_twig_template', 'error_twig_template', 'params_schema_json',
    ];
    private const string SAFE_CODE_PATTERN = '/^[a-z0-9_.-]{2,80}$/i';

    private static int $globalGeneration = 0;
    private int $cacheGeneration = 0;

    /** @var array<int, array<string, mixed>|null> */
    private array $byIdCache = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $byTypeCache = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $byCodeCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $listByTypeCache = [];

    private ?string $selectFromSql = null;
    private readonly string $tableName;

    public static function resetMemoryState(): void
    {
        ++self::$globalGeneration;
    }

    public function __construct(
        private readonly ?PDO $pdo = null,
        AppTier|string|null $tierOrPrefix = null
    ) {
        $prefix = $this->resolveTablePrefix($tierOrPrefix);
        $this->tableName = SqlIdentifierValidator::assertIdentifier($prefix . 'core_view_template_records');
        $this->cacheGeneration = self::$globalGeneration;
        RuntimeMemoryRegistry::register(self::class);
    }

    private function resolveTablePrefix(AppTier|string|null $tierOrPrefix): string
    {
        if ($tierOrPrefix instanceof AppTier) {
            return $tierOrPrefix->prefix();
        }
        if ($tierOrPrefix === null || trim($tierOrPrefix) === '') {
            return (new TierPrefixResolver())->resolvePrefix();
        }

        return str_ends_with($tierOrPrefix, '_')
            ? $tierOrPrefix
            : (new TierPrefixResolver())->resolvePrefix($tierOrPrefix);
    }

    public function getTableName(): string
    {
        return $this->tableName;
    }

    public function getPdo(): ?PDO
    {
        return $this->pdo;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveById(int $templateId): ?array
    {
        $this->syncGeneration();
        if ($this->pdo === null || $templateId <= 0) {
            return null;
        }
        if (array_key_exists($templateId, $this->byIdCache)) {
            return $this->byIdCache[$templateId];
        }

        $row = $this->querySingleRow(
            $this->pdo,
            $this->resolveSelectFromSql()
            . 'WHERE `id` = :id AND `is_active` = 1 AND `special_access` = 1 LIMIT 1',
            [':id' => $templateId]
        );
        $this->byIdCache[$templateId] = $row;

        return $row;
    }

    /**
     * Loads a non-deleted template by ID (including inactive/draft records) for HMAC-authorized previews.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdForPreview(int $templateId): ?array
    {
        $this->syncGeneration();
        if ($this->pdo === null || $templateId <= 0) {
            return null;
        }

        return $this->querySingleRow(
            $this->pdo,
            $this->resolveSelectFromSql() . 'WHERE `id` = :id AND `special_access` != 3 LIMIT 1',
            [':id' => $templateId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findDefaultActiveByType(string $viewType): ?array
    {
        $this->syncGeneration();
        $cleanType = trim($viewType);
        if ($this->pdo === null || $cleanType === '') {
            return null;
        }
        if (array_key_exists($cleanType, $this->byTypeCache)) {
            return $this->byTypeCache[$cleanType];
        }

        $row = $this->querySingleRow(
            $this->pdo,
            $this->resolveSelectFromSql()
            . 'WHERE `view_type` = :vtype AND `is_active` = 1 AND `special_access` = 1 '
            . 'ORDER BY `is_default` DESC, `id` ASC LIMIT 1',
            [':vtype' => $cleanType]
        );
        $this->byTypeCache[$cleanType] = $row;

        return $row;
    }

    /**
     * Lists all active templates matching `$viewType` ordered with default first (`is_default DESC, id ASC`).
     *
     * @return list<array<string, mixed>>
     */
    public function findAllActiveByType(string $viewType): array
    {
        $this->syncGeneration();
        $cleanType = trim($viewType);
        if ($this->pdo === null || $cleanType === '') {
            return [];
        }
        if (isset($this->listByTypeCache[$cleanType])) {
            return $this->listByTypeCache[$cleanType];
        }

        $sql = $this->resolveSelectFromSql()
            . 'WHERE `view_type` = :vtype AND `is_active` = 1 AND `special_access` = 1 '
            . 'ORDER BY `is_default` DESC, `id` ASC';
        $rows = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':vtype' => $cleanType]);
            /** @var list<array<string, mixed>> $fetched */
            $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $rows = $fetched;
            $this->listByTypeCache[$cleanType] = $rows;
        } catch (PDOException $e) {
            error_log("[SqlViewTemplateRepository] list query error on {$this->tableName}: " . $e->getMessage());
        }

        return $rows;
    }

    /**
     * Finds the active default master shell template (`tier_shell` or `storefront_theme`) for the tier.
     *
     * @return array<string, mixed>|null
     */
    public function findDefaultActiveShell(): ?array
    {
        $shells = $this->findAllActiveShells();

        return $shells[0] ?? null;
    }

    /**
     * Lists all active master shell templates (`tier_shell` and `storefront_theme`) ordered with default first.
     *
     * @return list<array<string, mixed>>
     */
    public function findAllActiveShells(): array
    {
        $this->syncGeneration();
        if ($this->pdo === null) {
            return [];
        }
        $cacheKey = '__master_shells__';
        if (isset($this->listByTypeCache[$cacheKey])) {
            return $this->listByTypeCache[$cacheKey];
        }

        $sql = $this->resolveSelectFromSql()
            . "WHERE `view_type` IN ('tier_shell', 'storefront_theme') "
            . 'AND `is_active` = 1 AND `special_access` = 1 '
            . 'ORDER BY `is_default` DESC, `id` ASC';
        $rows = [];
        try {
            $stmt = $this->pdo->query($sql);
            /** @var list<array<string, mixed>> $fetched */
            $fetched = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $rows = $fetched;
            $this->listByTypeCache[$cacheKey] = $rows;
        } catch (PDOException $e) {
            error_log("[SqlViewTemplateRepository] shell list error on {$this->tableName}: " . $e->getMessage());
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveByCode(string $code): ?array
    {
        $this->syncGeneration();
        $cleanCode = trim($code);
        if ($this->pdo === null || preg_match(self::SAFE_CODE_PATTERN, $cleanCode) !== 1) {
            return null;
        }
        if (array_key_exists($cleanCode, $this->byCodeCache)) {
            return $this->byCodeCache[$cleanCode];
        }

        $row = $this->querySingleRow(
            $this->pdo,
            $this->resolveSelectFromSql()
            . 'WHERE `code` = :code AND `is_active` = 1 AND `special_access` = 1 LIMIT 1',
            [':code' => $cleanCode]
        );
        $this->byCodeCache[$cleanCode] = $row;

        return $row;
    }

    /**
     * Loads a non-deleted template by code (including inactive/draft records) for HMAC-authorized previews.
     *
     * @return array<string, mixed>|null
     */
    public function findByCodeForPreview(string $code): ?array
    {
        $this->syncGeneration();
        $cleanCode = trim($code);
        if ($this->pdo === null || preg_match(self::SAFE_CODE_PATTERN, $cleanCode) !== 1) {
            return null;
        }

        return $this->querySingleRow(
            $this->pdo,
            $this->resolveSelectFromSql() . 'WHERE `code` = :code AND `special_access` != 3 LIMIT 1',
            [':code' => $cleanCode]
        );
    }

    public function clearCache(): void
    {
        $this->byIdCache = [];
        $this->byTypeCache = [];
        $this->byCodeCache = [];
        $this->listByTypeCache = [];
        $this->selectFromSql = null;
        $this->cacheGeneration = self::$globalGeneration;
    }

    public static function findUserPreferredTemplateColumn(PDO $pdo, string $prefix, int $userId): ?string
    {
        $usersTable = $prefix . 'mod_users_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $usersTable);
        if (!isset($cols['preferred_template_code'])) {
            return null;
        }
        try {
            $qTable = SqlIdentifierValidator::quote($usersTable);
            $stmt = $pdo->prepare("SELECT `preferred_template_code` FROM {$qTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $val = $stmt->fetchColumn();
            if (is_string($val) && preg_match(self::SAFE_CODE_PATTERN, trim($val)) === 1) {
                return trim($val);
            }
        } catch (PDOException $e) {
            error_log('[SqlViewTemplateRepository] load user template error: ' . $e->getMessage());
        }

        return null;
    }

    public static function saveUserPreferredTemplateColumn(
        PDO $pdo,
        string $prefix,
        int $userId,
        string $templateCode,
    ): void {
        $usersTable = $prefix . 'mod_users_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $usersTable);
        if (!isset($cols['preferred_template_code'])) {
            return;
        }
        try {
            $qTable = SqlIdentifierValidator::quote($usersTable);
            $stmt = $pdo->prepare("UPDATE {$qTable} SET `preferred_template_code` = :code WHERE `id` = :id");
            $stmt->execute([':code' => $templateCode, ':id' => $userId]);
        } catch (PDOException $e) {
            error_log('[SqlViewTemplateRepository] save user template error: ' . $e->getMessage());
        }
    }

    private function syncGeneration(): void
    {
        if ($this->cacheGeneration !== self::$globalGeneration) {
            $this->clearCache();
        }
    }

    private function resolveSelectFromSql(): string
    {
        if ($this->selectFromSql !== null) {
            return $this->selectFromSql;
        }
        $cols = self::BASE_COLUMNS;
        if ($this->pdo !== null) {
            $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tableName);
            foreach (self::OPTIONAL_COLUMNS as $extra) {
                if (isset($schemaCols[$extra])) {
                    $cols .= ", `{$extra}`";
                }
            }
        }
        $this->selectFromSql = "SELECT {$cols} FROM `{$this->tableName}` ";

        return $this->selectFromSql;
    }

    /**
     * @param array<string, int|string> $params
     * @return array<string, mixed>|null
     */
    private function querySingleRow(PDO $pdo, string $sql, array $params): ?array
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log("[SqlViewTemplateRepository] query error on {$this->tableName}: " . $e->getMessage());
            return null;
        }
    }
}
