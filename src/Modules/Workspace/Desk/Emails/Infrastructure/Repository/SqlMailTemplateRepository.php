<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailTemplateRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL persistence implementation of email templates repository.
 *
 * Operates exclusively on the single canonical `{prefix}mod_mail_template_records` table per tier.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Repository
 */
final class SqlMailTemplateRepository implements MailTemplateRepositoryInterface
{
    private const string SQL_AND_TIER_ID = ' AND `tier_id` = :tier_id';

    /** @var array<string, bool> */
    private array $columnCache = [];

    /**
     * SqlMailTemplateRepository constructor.
     *
     * @param PDO                                   $pdo         Active database connection.
     * @param string|null                           $tablePrefix Optional tier table prefix ('p_', 'h_', 'c_', 's_').
     * @param int|null                              $tierId      Optional architectural tier ID (1..4).
     * @param AdminTierContextServiceInterface|null $tierContext Optional tier switcher context service.
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $tablePrefix = null,
        private readonly ?int $tierId = null,
        private readonly ?AdminTierContextServiceInterface $tierContext = null
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function findById(
        int $templateId,
        ?string $prefixOverride = null,
        ?PermissionContext $context = null,
    ): ?array {
        if ($templateId <= 0) {
            return null;
        }

        $result = null;
        try {
            $prefix = $this->resolvePrefix($prefixOverride);
            $tierId = $this->resolveTierId($prefix, $prefixOverride !== null);
            $table = $this->resolveTable($prefix);
            if ($table !== null) {
                $where = '`id` = :id';
                $params = [':id' => $templateId];
                if ($this->hasColumn($table, 'tier_id')) {
                    $where .= self::SQL_AND_TIER_ID;
                    $params[':tier_id'] = $tierId;
                }
                if ($context !== null) {
                    if ($this->hasColumn($table, 'special_access')) {
                        $where .= ' AND `special_access` = 1';
                    }
                    $this->appendOwnerScopeCondition($table, $context, $where, $params);
                }

                $colList = $this->buildTemplateSelectList($table);
                $stmt = $this->pdo->prepare("SELECT {$colList} FROM `{$table}` WHERE {$where} LIMIT 1");
                $stmt->execute($params);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $row['_table'] = $table;
                    $result = $row;
                }
            }
        } catch (Exception $e) {
            error_log('Failed to find mail template by ID: ' . $e->getMessage());
        }

        return $result;
    }

    /** @param array<string, mixed> $params */
    private function appendOwnerScopeCondition(
        string $table,
        ?PermissionContext $context,
        string &$where,
        array &$params,
    ): void {
        if ($context === null || !$this->hasColumn($table, 'owner')) {
            return;
        }
        $hasCategory = $this->hasColumn($table, 'category');
        if ($context->ownerScopeEnabled) {
            if ($context->actorUserId > 0) {
                $where .= ' AND (`owner` IS NULL OR `owner` = 0 OR `owner` = :actor_owner_id)';
                $params[':actor_owner_id'] = $context->actorUserId;
            } else {
                $where .= ' AND (`owner` IS NULL OR `owner` = 0)';
            }
        } elseif ($hasCategory) {
            if ($context->actorUserId > 0) {
                $where .= " AND (`category` != 'quick_response' OR `owner` IS NULL"
                    . ' OR `owner` = 0 OR `owner` = :actor_owner_id)';
                $params[':actor_owner_id'] = $context->actorUserId;
            } else {
                $where .= " AND (`category` != 'quick_response' OR `owner` IS NULL OR `owner` = 0)";
            }
        }
    }

    private function buildTemplateSelectList(string $table): string
    {
        $candidateCols = [
            'id', 'code', 'name', 'category', 'subject', 'body_html', 'body_text',
            'blocks_json', 'css_styles', 'language_code', 'status', 'special_access',
            'created_by', 'owner', 'tier_id',
        ];
        $selectCols = [];
        foreach ($candidateCols as $col) {
            if ($col === 'id' || $this->hasColumn($table, $col)) {
                $selectCols[] = "`{$col}`";
            }
        }
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $coExpr = in_array($driver, ['mysql', 'sqlite'], true)
            ? (new CoOwnerSnapshotColumn())->expressionForTable(
                $this->pdo,
                $table,
                SqlIdentifierValidator::quote($table)
            )
            : null;
        if ($coExpr !== null) {
            $selectCols[] = $coExpr;
        } elseif ($this->hasColumn($table, CoOwnerSnapshotColumn::COLUMN)) {
            $selectCols[] = SqlIdentifierValidator::quote(CoOwnerSnapshotColumn::COLUMN);
        }

        return implode(', ', $selectCols);
    }

    /**
     * {@inheritdoc}
     */
    public function findActiveByCategory(
        string $category,
        ?PermissionContext $context = null,
        ?string $prefixOverride = null
    ): array {
        try {
            $prefix = $this->resolvePrefix($prefixOverride);
            $tierId = $this->resolveTierId($prefix, $prefixOverride !== null);
            $table = $this->resolveTable($prefix);
            if ($table === null) {
                return [];
            }

            $where = "`status` = 'active' AND `special_access` = 1";
            $params = [];
            if ($this->hasColumn($table, 'tier_id')) {
                $where .= self::SQL_AND_TIER_ID;
                $params[':tier_id'] = $tierId;
            }

            $cleanCategory = trim($category);
            if ($cleanCategory !== '' && $this->hasColumn($table, 'category')) {
                $where .= ' AND `category` = :category';
                $params[':category'] = $cleanCategory;
            }

            $this->appendOwnerScopeCondition($table, $context, $where, $params);

            $sql = "SELECT `id`, `code`, `name`, `subject`, `body_html`, `body_text` "
                . "FROM `{$table}` WHERE {$where} ORDER BY `id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Failed to find mail templates by category: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updateBlocks(
        int $templateId,
        ?string $blocksJson,
        string $compiledHtml,
        ?string $cssStyles,
        ?string $prefixOverride = null
    ): bool {
        if ($templateId <= 0) {
            return false;
        }

        $updated = false;
        try {
            $prefix = $this->resolvePrefix($prefixOverride);
            $tierId = $this->resolveTierId($prefix, $prefixOverride !== null);
            $table = $this->resolveTable($prefix);
            if ($table !== null) {
                $where = '`id` = :id';
                $params = [
                    ':blocks' => $blocksJson,
                    ':html'   => $compiledHtml,
                    ':css'    => $cssStyles,
                    ':id'     => $templateId,
                ];
                if ($this->hasColumn($table, 'tier_id')) {
                    $where .= self::SQL_AND_TIER_ID;
                    $params[':tier_id'] = $tierId;
                }

                $stmt = $this->pdo->prepare(
                    "UPDATE `{$table}` SET `blocks_json` = :blocks, `body_html` = :html, "
                    . "`css_styles` = :css, `updated_at` = CURRENT_TIMESTAMP WHERE {$where}"
                );
                if ($stmt->execute($params)) {
                    $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $updated = !is_string($driver) || $driver === '' || $stmt->rowCount() > 0;
                }
            }
        } catch (Exception $e) {
            error_log('Failed to update mail template blocks: ' . $e->getMessage());
        }

        return $updated;
    }

    /**
     * Persists a user-authored Webmail Quick Response into `{prefix}mod_mail_template_records`.
     *
     * @return array{id: int, code: string, name: string, subject: string, body_html: string}|null
     */
    public function createQuickTemplate(
        string $name,
        string $subject,
        string $sanitizedHtml,
        int $actorUserId,
        ?string $prefixOverride = null,
    ): ?array {
        if ($actorUserId <= 0 || trim($name) === '' || trim($sanitizedHtml) === '') {
            return null;
        }
        $created = null;
        try {
            $prefix = $this->resolvePrefix($prefixOverride);
            $table = $this->resolveTable($prefix);
            if ($table !== null) {
                $code = 'QUICK_' . strtoupper(bin2hex(random_bytes(6)));
                $cleanName = mb_substr(trim($name), 0, 120);
                $cleanSubj = mb_substr(trim($subject !== '' ? $subject : $cleanName), 0, 250);
                $plainText = trim(html_entity_decode(strip_tags($sanitizedHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $cols = [
                    '`code`', '`name`', '`category`', '`subject`', '`body_html`',
                    '`body_text`', '`status`', '`special_access`', '`created_by`', '`owner`',
                ];
                $vals = [':code', ':name', ':cat', ':subj', ':html', ':txt', "'active'", '1', ':uid', ':owner'];
                $params = [
                    ':code' => $code, ':name' => $cleanName, ':cat' => 'quick_response',
                    ':subj' => $cleanSubj, ':html' => $sanitizedHtml, ':txt' => $plainText,
                    ':uid' => $actorUserId, ':owner' => $actorUserId,
                ];
                if ($this->hasColumn($table, 'tier_id')) {
                    $cols[] = '`tier_id`';
                    $vals[] = ':tier_id';
                    $params[':tier_id'] = $this->resolveTierId($prefix, $prefixOverride !== null);
                }
                $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $vals));
                $stmt = $this->pdo->prepare($sql);
                if ($stmt->execute($params)) {
                    $created = [
                        'id' => (int) $this->pdo->lastInsertId(), 'code' => $code,
                        'name' => $cleanName, 'subject' => $cleanSubj, 'body_html' => $sanitizedHtml,
                    ];
                }
            }
        } catch (Exception $e) {
            error_log('Failed to create quick mail template: ' . $e->getMessage());
        }

        return $created;
    }

    /**
     * Resolves and validates the canonical mail template table name for the given tier prefix.
     */
    private function resolveTable(string $prefix): ?string
    {
        $table = $prefix . 'mod_mail_template_records';

        return SqlIdentifierValidator::isValid($table) ? $table : null;
    }

    /**
     * Checks if given table has a specific column via single-query cached schema helper.
     */
    private function hasColumn(string $table, string $column): bool
    {
        $cacheKey = $table . '.' . $column;
        if (isset($this->columnCache[$cacheKey])) {
            return $this->columnCache[$cacheKey];
        }

        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $canIntrospect = SqlIdentifierValidator::isValid($table)
            && SqlIdentifierValidator::isValid($column)
            && in_array($driver, ['mysql', 'sqlite'], true);

        $this->columnCache[$cacheKey] = $canIntrospect
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, $column);

        return $this->columnCache[$cacheKey];
    }

    private function resolvePrefix(?string $prefixOverride = null): string
    {
        if ($prefixOverride !== null && $prefixOverride !== '') {
            return $prefixOverride;
        }

        if ($this->tierContext !== null) {
            return $this->tierContext->getActiveTier()->prefix();
        }

        return ($this->tablePrefix !== null && $this->tablePrefix !== '')
            ? $this->tablePrefix
            : (new TierPrefixResolver())->resolvePrefix();
    }

    private function resolveTierId(string $prefix, bool $hasOverride = false): int
    {
        if (!$hasOverride && $this->tierId !== null && $this->tierId > 0) {
            return $this->tierId;
        }

        return AppTier::requireFromPrefix($prefix)->tierId();
    }
}
