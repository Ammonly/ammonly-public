<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Infrastructure SQL repository for tier-isolated HTMX ticket and knowledge base operations
 * with fail-closed Helpdesk `company_id` enforcement.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlTicketExtendedActionsRepository
{
    public const int ALL_COMPANIES_SCOPE = -1;

    private const string COND_ID_EQ = '`id` = :id';
    private const string COND_AVAILABLE = '`special_access` = 1';
    private const string COND_SHARED_COMPANY = '(`company_id` IS NULL OR `company_id` = :cid)';
    private const string SQL_AND = ' AND ';

    private ?string $defaultPrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tierPrefix = null,
    ) {
        $this->defaultPrefix = self::normalizeTierPrefix(
            $tierPrefix ?? (new TierPrefixResolver())->resolvePrefix()
        );
    }

    public static function normalizeTierPrefix(string $raw): ?string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '') {
            return null;
        }
        $tier = ctype_digit($clean)
            ? AppTier::tryFromTierId((int) $clean)
            : (AppTier::tryFromProfile($clean)
                ?? AppTier::tryFromPrefix($clean)
                ?? AppTier::tryFromPrefix(rtrim($clean, '_') . '_'));

        return $tier?->prefix();
    }

    public function resolveTicketsTable(?string $tierPrefix = null): ?string
    {
        return $this->resolveModuleTable($tierPrefix, 'mod_tickets_records', 'id');
    }

    public function resolveEmailsTable(?string $tierPrefix = null): ?string
    {
        return $this->resolveModuleTable($tierPrefix, 'mod_emails_records', 'id');
    }

    public function resolveKbTable(?string $tierPrefix = null): ?string
    {
        return $this->resolveModuleTable($tierPrefix, 'mod_knowledge_base_records', 'title');
    }

    private function resolveModuleTable(?string $tierPrefix, string $suffix, string $requiredColumn): ?string
    {
        $prefix = $tierPrefix !== null ? self::normalizeTierPrefix($tierPrefix) : $this->defaultPrefix;
        if ($prefix === null) {
            return null;
        }
        $table = $prefix . $suffix;

        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, $requiredColumn) ? $table : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchKbArticle(
        int $articleId,
        ?string $tierPrefix = null,
        ?int $helpdeskCompanyId = null
    ): ?array {
        $prefix = $tierPrefix !== null ? self::normalizeTierPrefix($tierPrefix) : $this->defaultPrefix;
        if ($prefix === null || $this->isCompanyScopeMissing($prefix, $helpdeskCompanyId)) {
            return null;
        }
        $table = $this->resolveKbTable($prefix);
        $row = $table !== null ? $this->fetchRow($table, $articleId, null, true, true, $helpdeskCompanyId) : null;
        if (
            $row !== null
            && TierAccessPolicy::hasCompanyIsolationForPrefix($prefix)
            && array_key_exists('visibility_scope', $row)
        ) {
            $scope = (string) ($row['visibility_scope'] ?? '');
            if (!in_array($scope, ['public', 'public_helpdesk', ''], true)) {
                return null;
            }
        }

        return $row;
    }

    public function incrementKbVote(
        int $articleId,
        bool $helpful,
        ?string $tierPrefix = null,
        ?int $helpdeskCompanyId = null
    ): bool {
        $prefix = $tierPrefix !== null ? self::normalizeTierPrefix($tierPrefix) : $this->defaultPrefix;
        $table = ($prefix === null || $this->isCompanyScopeMissing($prefix, $helpdeskCompanyId))
            ? null
            : $this->resolveKbTable($prefix);
        $col = $helpful ? 'helpful_yes_count' : 'helpful_no_count';
        if ($table === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $col)) {
            return false;
        }

        $where = [self::COND_ID_EQ];
        $params = [':id' => $articleId];
        if (!$this->appendKbVoteConditions($table, $prefix, $helpdeskCompanyId, $where, $params)) {
            return false;
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $safeCol = SqlIdentifierValidator::quote($col);
        $sql = "UPDATE {$safeTable} SET {$safeCol} = COALESCE({$safeCol}, 0) + 1 WHERE "
            . implode(self::SQL_AND, $where);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private function appendKbVoteConditions(
        string $table,
        string $prefix,
        ?int $helpdeskCompanyId,
        array &$where,
        array &$params
    ): bool {
        $isolated = TierAccessPolicy::hasCompanyIsolationForPrefix($prefix);
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')) {
            $where[] = self::COND_AVAILABLE;
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'article_status')) {
            $where[] = "`article_status` = 'published'";
        }
        if ($isolated && SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'visibility_scope')) {
            $where[] = "(`visibility_scope` IN ('public', 'public_helpdesk', '') OR `visibility_scope` IS NULL)";
        }
        if ($isolated && $helpdeskCompanyId !== self::ALL_COMPANIES_SCOPE) {
            if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'company_id')) {
                return false;
            }
            $where[] = self::COND_SHARED_COMPANY;
            $params[':cid'] = $helpdeskCompanyId;
        }

        return true;
    }

    public function updatePendingTimer(
        string $table,
        int $ticketId,
        string $status,
        string $until,
        ?int $helpdeskCompanyId = null
    ): void {
        if ($this->isCompanyScopeMissing($table, $helpdeskCompanyId)) {
            return;
        }
        $safeTable = SqlIdentifierValidator::quote($table);
        $where = [self::COND_ID_EQ];
        $params = [':st' => $status, ':pu' => $until, ':id' => $ticketId];

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')) {
            $where[] = self::COND_AVAILABLE;
        }
        if ($this->isCompanyIsolatedTable($table) && $helpdeskCompanyId !== self::ALL_COMPANIES_SCOPE) {
            if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'company_id')) {
                return;
            }
            $where[] = '`company_id` = :cid';
            $params[':cid'] = $helpdeskCompanyId;
        }

        $sql = "UPDATE {$safeTable} SET `ticket_status` = :st, `pending_until` = :pu WHERE "
            . implode(self::SQL_AND, $where);
        $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function searchKbArticles(
        string $search,
        ?string $tierPrefix = null,
        ?int $helpdeskCompanyId = null
    ): array {
        $prefix = $tierPrefix !== null ? self::normalizeTierPrefix($tierPrefix) : $this->defaultPrefix;
        $table = ($prefix === null || $this->isCompanyScopeMissing($prefix, $helpdeskCompanyId))
            ? null
            : $this->resolveKbTable($prefix);
        if ($table === null) {
            return [];
        }

        $isolated = TierAccessPolicy::hasCompanyIsolationForPrefix($prefix);
        $where = [self::COND_AVAILABLE, "`article_status` = 'published'"];
        $params = [];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'visibility_scope')) {
            $where[] = $isolated
                ? "(`visibility_scope` IN ('public', 'public_helpdesk', '') OR `visibility_scope` IS NULL)"
                : "(`visibility_scope` IN ('public', 'public_helpdesk', 'internal', '') OR `visibility_scope` IS NULL)";
        }
        if ($isolated && $helpdeskCompanyId !== self::ALL_COMPANIES_SCOPE) {
            if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'company_id')) {
                return [];
            }
            $where[] = self::COND_SHARED_COMPANY;
            $params[':cid'] = $helpdeskCompanyId;
        }
        if ($search !== '') {
            $where[] = '(`title` LIKE :q OR `summary` LIKE :q2 OR `solution_content` LIKE :q3)';
            $params[':q'] = SqlParameterSanitizer::likeContains($search);
            $params[':q2'] = SqlParameterSanitizer::likeContains($search);
            $params[':q3'] = SqlParameterSanitizer::likeContains($search);
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $sql = 'SELECT `id`, `article_no`, `title`, `summary`, `solution_content`, `helpful_yes_count` '
            . "FROM {$safeTable} WHERE " . implode(self::SQL_AND, $where)
            . ' ORDER BY `helpful_yes_count` DESC, `id` DESC LIMIT 15';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function searchCannedResponses(
        string $search,
        ?string $tierPrefix = null,
        ?int $helpdeskCompanyId = null
    ): array {
        $prefix = $tierPrefix !== null ? self::normalizeTierPrefix($tierPrefix) : $this->defaultPrefix;
        if ($prefix === null || $this->isCompanyScopeMissing($prefix, $helpdeskCompanyId)) {
            return [];
        }
        $table = $prefix . 'mod_mail_template_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'code')) {
            return [];
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $where = [self::COND_AVAILABLE];
        $params = [];

        if (
            TierAccessPolicy::hasCompanyIsolationForPrefix($prefix)
            && $helpdeskCompanyId !== self::ALL_COMPANIES_SCOPE
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'company_id')
        ) {
            $where[] = self::COND_SHARED_COMPANY;
            $params[':cid'] = $helpdeskCompanyId;
        }
        if ($search !== '') {
            $where[] = '(`name` LIKE :q OR `code` LIKE :q2 OR `subject` LIKE :q3)';
            $params[':q'] = SqlParameterSanitizer::likeContains($search);
            $params[':q2'] = SqlParameterSanitizer::likeContains($search);
            $params[':q3'] = SqlParameterSanitizer::likeContains($search);
        }

        $sql = 'SELECT `id`, `code`, `name`, `subject`, `body_text`, `body_html` '
            . "FROM {$safeTable} WHERE " . implode(self::SQL_AND, $where) . ' ORDER BY `id` ASC LIMIT 10';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchRow(
        string $table,
        int $id,
        ?int $helpdeskCompanyId = null,
        bool $requireAvailable = true,
        bool $allowSharedNullCompany = false,
        ?int $sharedCompanyId = null
    ): ?array {
        $effectiveCompanyId = $allowSharedNullCompany ? $sharedCompanyId : $helpdeskCompanyId;
        $cols = $this->isCompanyScopeMissing($table, $effectiveCompanyId)
            ? []
            : array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        if ($cols === []) {
            return null;
        }
        $safeTable = SqlIdentifierValidator::quote($table);
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $where = [self::COND_ID_EQ];
        $params = [':id' => $id];

        if ($requireAvailable && in_array('special_access', $cols, true)) {
            $where[] = self::COND_AVAILABLE;
        }
        if ($this->isCompanyIsolatedTable($table) && $effectiveCompanyId !== self::ALL_COMPANIES_SCOPE) {
            if (!in_array('company_id', $cols, true)) {
                return null;
            }
            $where[] = $allowSharedNullCompany ? self::COND_SHARED_COMPANY : '`company_id` = :cid';
            $params[':cid'] = $effectiveCompanyId;
        }

        $sql = "SELECT {$colSql} FROM {$safeTable} WHERE " . implode(self::SQL_AND, $where) . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function isCompanyScopeMissing(string $prefixOrTable, ?int $companyId): bool
    {
        if ($companyId === self::ALL_COMPANIES_SCOPE || !$this->isCompanyIsolatedTable($prefixOrTable)) {
            return false;
        }

        return $companyId === null || $companyId <= 0;
    }

    private function isCompanyIsolatedTable(string $prefixOrTable): bool
    {
        $prefix = TierRegistry::extractTablePrefix($prefixOrTable) ?? $prefixOrTable;

        return TierAccessPolicy::hasCompanyIsolationForPrefix($prefix);
    }
}
