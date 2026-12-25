<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Tier\Policy\VisibilitySqlFilterBuilder;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;
use App\Modules\Shop\Pages\Domain\Repository\ShopPageRepositoryInterface;
use DateTimeImmutable;
use PDO;

/**
 * SQL PDO repository managing queries against s_mod_pages_records.
 *
 * Enforces `is_active = 1 AND special_access = 1`, publication scheduling windows
 * (`publish_up..publish_down`), featured scheduling windows (`featured_up..featured_down`),
 * language filtering, and contextual sort modes across all storefront queries.
 *
 * @package App\Modules\Shop\Pages\Infrastructure\Repository
 */
final readonly class SqlShopPageRepository implements ShopPageRepositoryInterface
{
    private const string SELECT_FIELDS =
        'p.`id`, p.`title`, p.`slug`, p.`category_id`, p.`language_code`, p.`association_key`, '
        . 'p.`template_id`, p.`view_access`, p.`content`, p.`excerpt`, p.`image_url`, p.`author_name`, '
        . 'p.`meta_title`, p.`meta_description`, p.`schema_type`, p.`is_active`, p.`is_featured`, '
        . 'p.`featured_order`, p.`featured_up`, p.`featured_down`, p.`publish_up`, p.`publish_down`, '
        . 'p.`hits`, p.`version`, p.`sort_order`, p.`special_access`, p.`owner`, '
        . 'p.`created_at`, p.`updated_at`';

    /** @var list<string> */
    private const array EXTENDED_COLUMNS = [
        'subtitle', 'title_tag', 'intro_display_mode', 'intro_tag', 'info_block_position',
        'show_toc', 'sidebar_position', 'image_alt', 'icon_class', 'meta_robots', 'canonical_url',
        'layout_config_json', 'display_options_json', 'form_schema_json', 'tags',
        'allowed_profile_ids', 'allowed_access_ids',
    ];

    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string SQL_LIMIT_ONE = ' LIMIT 1';
    private const string SQL_WHERE = 'WHERE ';

    private const string PUBLISH_WINDOW_SQL =
        'p.`is_active` = 1 AND p.`special_access` = 1 '
        . 'AND (p.`publish_up` IS NULL OR p.`publish_up` <= :now_up) '
        . 'AND (p.`publish_down` IS NULL OR p.`publish_down` >= :now_down)';
    private const string LANGUAGE_FILTER_SQL =
        " AND (p.`language_code` = :lang OR p.`language_code` = '*' OR p.`language_code` IS NULL)";

    private function publishWindowSql(): string
    {
        $cols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns(
            $this->pdo,
            $this->rawPagesTable
        );

        return isset($cols['status'])
            ? self::PUBLISH_WINDOW_SQL . " AND (p.`status` IS NULL OR p.`status` = '' OR p.`status` = 'active')"
            : self::PUBLISH_WINDOW_SQL;
    }

    private string $rawPagesTable;
    private string $quotedPagesTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $prefix = $tablePrefix ?? AppTier::shop()->prefix();
        $this->rawPagesTable = $prefix . 'mod_pages_records';
        $this->quotedPagesTable = SqlIdentifierValidator::quote($this->rawPagesTable);
    }

    /** {@inheritdoc} */
    public function findBySlug(string $slug, ?string $languageCode = null, ?DateTimeImmutable $now = null): ?ShopPage
    {
        $nowStr = ($now ?? new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $baseSelect = $this->baseSelectSql();

        if ($languageCode !== null && $languageCode !== '' && $languageCode !== '*') {
            $sql = "{$baseSelect} FROM {$this->quotedPagesTable} p "
                . 'WHERE p.`slug` = :slug AND ' . $this->publishWindowSql() . ' '
                . "AND (p.`language_code` = :lang OR p.`language_code` = '*' OR p.`language_code` IS NULL) "
                . 'ORDER BY CASE WHEN p.`language_code` = :lang_exact THEN 0 ELSE 1 END ASC' . self::SQL_LIMIT_ONE;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':slug'       => $slug,
                ':now_up'     => $nowStr,
                ':now_down'   => $nowStr,
                ':lang'       => $languageCode,
                ':lang_exact' => $languageCode,
            ]);
        } else {
            $sql = "{$baseSelect} FROM {$this->quotedPagesTable} p "
                . 'WHERE p.`slug` = :slug AND ' . $this->publishWindowSql() . self::SQL_LIMIT_ONE;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':slug'     => $slug,
                ':now_up'   => $nowStr,
                ':now_down' => $nowStr,
            ]);
        }

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return ShopPage::fromRow($row);
        }

        if ($languageCode !== null && $languageCode !== '' && $languageCode !== '*') {
            return $this->findAssociatedOrFallbackBySlug($slug, $languageCode, $nowStr);
        }

        return null;
    }

    private function findAssociatedOrFallbackBySlug(
        string $slug,
        string $languageCode,
        string $nowStr
    ): ?ShopPage {
        $baseSelect = $this->baseSelectSql();
        $anyStmt = $this->pdo->prepare(
            "{$baseSelect} FROM {$this->quotedPagesTable} p WHERE p.`slug` = :slug AND "
            . $this->publishWindowSql() . self::SQL_LIMIT_ONE
        );
        $anyStmt->execute([
            ':slug'     => $slug,
            ':now_up'   => $nowStr,
            ':now_down' => $nowStr,
        ]);
        /** @var array<string, mixed>|false $anyRow */
        $anyRow = $anyStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($anyRow)) {
            return null;
        }

        $assocKey = trim((string) ($anyRow['association_key'] ?? ''));
        if ($assocKey !== '') {
            $transStmt = $this->pdo->prepare(
                "{$baseSelect} FROM {$this->quotedPagesTable} p "
                . 'WHERE p.`association_key` = :assoc AND p.`language_code` = :lang AND '
                . $this->publishWindowSql() . self::SQL_LIMIT_ONE
            );
            $transStmt->execute([
                ':assoc'    => $assocKey,
                ':lang'     => $languageCode,
                ':now_up'   => $nowStr,
                ':now_down' => $nowStr,
            ]);
            /** @var array<string, mixed>|false $transRow */
            $transRow = $transStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($transRow)) {
                return ShopPage::fromRow($transRow);
            }
        }

        return ShopPage::fromRow($anyRow);
    }

    /** {@inheritdoc} */
    public function findById(int $id, ?DateTimeImmutable $now = null): ?ShopPage
    {
        $nowStr = ($now ?? new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $sql = $this->baseSelectSql() . " FROM {$this->quotedPagesTable} p "
            . 'WHERE p.`id` = :id AND ' . $this->publishWindowSql() . self::SQL_LIMIT_ONE;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id'       => $id,
            ':now_up'   => $nowStr,
            ':now_down' => $nowStr,
        ]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ShopPage::fromRow($row) : null;
    }

    /** {@inheritdoc} */
    public function findAllActive(?string $languageCode = null, ?DateTimeImmutable $now = null): array
    {
        $nowStr = ($now ?? new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $baseSelect = $this->baseSelectSql();

        if ($languageCode !== null && $languageCode !== '' && $languageCode !== '*') {
            $sql = "{$baseSelect} FROM {$this->quotedPagesTable} p "
                . self::SQL_WHERE . $this->publishWindowSql() . ' '
                . "AND (p.`language_code` = :lang OR p.`language_code` = '*' OR p.`language_code` IS NULL) "
                . 'ORDER BY p.`sort_order` ASC, p.`title` ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':now_up'   => $nowStr,
                ':now_down' => $nowStr,
                ':lang'     => $languageCode,
            ]);
        } else {
            $sql = "{$baseSelect} FROM {$this->quotedPagesTable} p "
                . self::SQL_WHERE . $this->publishWindowSql() . ' '
                . 'ORDER BY p.`sort_order` ASC, p.`title` ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':now_up'   => $nowStr,
                ':now_down' => $nowStr,
            ]);
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $r): ShopPage => ShopPage::fromRow($r), $rows);
    }

    /** {@inheritdoc} */
    public function findByCategoryIds(
        array $categoryIds,
        string $languageCode = '*',
        string $sortMode = 'publish_desc',
        int $limit = 24,
        int $offset = 0,
        ?DateTimeImmutable $now = null
    ): array {
        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $categoryIds),
            static fn(int $id): bool => $id > 0
        )));
        if ($cleanIds === []) {
            return [];
        }

        $nowStr = ($now ?? new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $params = [
            ':now_up'   => $nowStr,
            ':now_down' => $nowStr,
        ];
        $placeholders = [];
        foreach ($cleanIds as $idx => $cid) {
            $key = ':cid_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $cid;
        }

        $where = $this->publishWindowSql()
            . ' AND p.`category_id` IN (' . implode(', ', $placeholders) . ')';

        if ($languageCode !== '' && $languageCode !== '*') {
            $where .= self::LANGUAGE_FILTER_SQL;
            $params[':lang'] = $languageCode;
        }

        $orderBy = $this->resolveOrderByClause($sortMode);
        $sql = $this->baseSelectSql() . " FROM {$this->quotedPagesTable} p "
            . self::SQL_WHERE . $where . ' '
            . 'ORDER BY ' . $orderBy . ' '
            . 'LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $r): ShopPage => ShopPage::fromRow($r), $rows);
    }

    /** {@inheritdoc} */
    public function findFeaturedArticles(
        string $languageCode = '*',
        int $limit = 6,
        ?DateTimeImmutable $now = null
    ): array {
        $nowStr = ($now ?? new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $where = $this->publishWindowSql()
            . ' AND p.`is_featured` = 1 '
            . 'AND (p.`featured_up` IS NULL OR p.`featured_up` <= :feat_up) '
            . 'AND (p.`featured_down` IS NULL OR p.`featured_down` >= :feat_down)';

        $params = [
            ':now_up'    => $nowStr,
            ':now_down'  => $nowStr,
            ':feat_up'   => $nowStr,
            ':feat_down' => $nowStr,
        ];
        if ($languageCode !== '' && $languageCode !== '*') {
            $where .= self::LANGUAGE_FILTER_SQL;
            $params[':lang'] = $languageCode;
        }

        $sql = $this->baseSelectSql() . " FROM {$this->quotedPagesTable} p "
            . self::SQL_WHERE . $where . ' '
            . 'ORDER BY p.`featured_order` ASC, p.`sort_order` ASC, p.`id` DESC '
            . 'LIMIT ' . max(1, $limit);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $r): ShopPage => ShopPage::fromRow($r), $rows);
    }

    /**
     * Queries active pages pre-filtered in SQL by multi-value `view_access` and multi-profile/access scopes.
     *
     * @param array<string, mixed> $visitorContext
     * @return list<ShopPage>
     */
    public function findAccessibleActive(
        array $visitorContext,
        ?string $languageCode = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $nowStr = ($now ?? new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $params = [':now_up' => $nowStr, ':now_down' => $nowStr];
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->rawPagesTable);
        $hasScopeCols = $cols === [] || (isset($cols['allowed_profile_ids']) && isset($cols['allowed_access_ids']));
        $visSql = (new VisibilitySqlFilterBuilder())->buildWherePredicate(
            $visitorContext,
            $params,
            'p',
            $hasScopeCols,
            'spvis'
        );
        $where = $this->publishWindowSql() . ' AND ' . $visSql;
        if ($languageCode !== null && $languageCode !== '' && $languageCode !== '*') {
            $where .= self::LANGUAGE_FILTER_SQL;
            $params[':lang'] = $languageCode;
        }
        $sql = $this->baseSelectSql() . " FROM {$this->quotedPagesTable} p "
            . self::SQL_WHERE . $where . ' ORDER BY p.`sort_order` ASC, p.`title` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $r): ShopPage => ShopPage::fromRow($r), $rows);
    }

    /** {@inheritdoc} */
    public function incrementHits(int $pageId): void
    {
        if ($pageId <= 0) {
            return;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE {$this->quotedPagesTable} SET `hits` = `hits` + 1 WHERE `id` = :id"
        );
        $stmt->execute([':id' => $pageId]);
    }

    private function baseSelectSql(): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->rawPagesTable);
        $extra = [
            (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
                ->selectOrNull($this->pdo, $this->rawPagesTable, '`p`'),
        ];
        foreach (self::EXTENDED_COLUMNS as $col) {
            if ($cols === [] || isset($cols[$col])) {
                $extra[] = 'p.`' . $col . '`';
            }
        }

        return 'SELECT ' . self::SELECT_FIELDS . ', ' . implode(', ', $extra);
    }

    private function resolveOrderByClause(string $sortMode): string
    {
        return match ($sortMode) {
            'manual_order'   => 'p.`sort_order` ASC, p.`id` DESC',
            'featured_order' => 'p.`is_featured` DESC, p.`featured_order` ASC, p.`sort_order` ASC',
            'publish_asc'    => 'COALESCE(p.`publish_up`, p.`created_at`) ASC, p.`id` ASC',
            'title_asc'      => 'p.`title` ASC, p.`id` ASC',
            'title_desc'     => 'p.`title` DESC, p.`id` DESC',
            'hits_desc'      => 'p.`hits` DESC, p.`id` DESC',
            default          => 'COALESCE(p.`publish_up`, p.`created_at`) DESC, p.`id` DESC',
        };
    }
}
