<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Aggregates a unified 360-degree chronological stream (`comments`, `calendar`, `checklist`,
 * `emails`, `audit`) strictly within the active tier with fail-closed CBAC (`canView` + `canRecord`)
 * and Helpdesk `company_id` isolation across every source.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordTimelineAggregatorService
{
    public const array DEFAULT_SOURCES = ['comments', 'calendar', 'checklist', 'emails', 'documents', 'audit'];
    private const string SQL_FROM = 'FROM ';
    private const string MOD_AUDIT = 'logs_audit_update';

    private string $defaultPrefix;
    private RecordTimelineSecurityFilter $securityFilter;
    private RecordTimelineSourceLoader $sourceLoader;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        private ?PermissionGuard $guard = null,
        ?RecordTimelineSecurityFilter $securityFilter = null,
        ?RecordTimelineSourceLoader $sourceLoader = null,
    ) {
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
        $this->securityFilter = $securityFilter ?? new RecordTimelineSecurityFilter();
        $this->sourceLoader = $sourceLoader ?? new RecordTimelineSourceLoader($pdo, $this->securityFilter);
    }

    /**
     * Fetches the underlying PDO handle if configured (used by read-state annotators in the same tier).
     */
    public function getPdo(): ?PDO
    {
        return $this->pdo;
    }

    public function withGuard(PermissionGuard $guard): self
    {
        return new self($this->pdo, $this->defaultPrefix, $guard, $this->securityFilter, $this->sourceLoader);
    }

    /**
     * Resolves and fetches the parent record row strictly from the active tier.
     *
     * @return array<string, mixed>|null
     */
    public function findModuleRecord(string $moduleName, int $recordId, ?string $tablePrefix = null): ?array
    {
        $mod = strtolower(trim($moduleName));
        if ($this->pdo === null || $mod === '' || $recordId <= 0 || preg_match('/^\w+$/', $mod) !== 1) {
            return null;
        }
        $prefix = $this->resolveActivePrefix($tablePrefix);
        $table = $this->resolveModuleRecordTable($prefix, $mod);

        return $table !== null ? SqlTableSchemaHelper::fetchRecordById($this->pdo, $table, $recordId) : null;
    }

    /**
     * Fetches merged chronological timeline entries for `(moduleName, recordId)`.
     * Fails closed when `$context` is null/unauthenticated, `$guard` is omitted, or parent access is denied.
     *
     * @param list<string>|null $sources
     * @return list<array<string, mixed>>
     */
    public function aggregateStream(
        string $moduleName,
        int $recordId,
        ?array $sources = null,
        ?string $typeFilter = null,
        int $limit = 30,
        ?string $tablePrefix = null,
        ?PermissionContext $context = null,
    ): array {
        $mod = strtolower(trim($moduleName));
        if (
            $this->pdo === null || $mod === '' || $recordId <= 0
            || $context === null || $this->guard === null
            || !$this->securityFilter->canViewModule($context, $this->guard, $mod)
        ) {
            return [];
        }

        $prefix = $this->resolveActivePrefix($tablePrefix);
        $parentTable = $this->resolveModuleRecordTable($prefix, $mod);
        if (!$this->securityFilter->canAccessParentRecord(
            $this->pdo, $parentTable, $mod, $recordId, $context, $this->guard
        )) {
            return [];
        }

        $activeSources = $sources !== null && $sources !== [] ? $sources : self::DEFAULT_SOURCES;
        $entries = $this->collectAuthorizedSourceEntries($prefix, $mod, $recordId, $activeSources, $context);

        return $this->finalizeSortedEntries($entries, $prefix, $typeFilter, max(1, min(100, $limit)), $context);
    }

    /**
     * Loads timeline entries for an already BOLA-authorized child relation record without re-querying
     * parent record table metadata or resolving author names per child (caller resolves authors in one batch).
     *
     * @param list<string> $sources
     * @return list<array<string, mixed>>
     */
    public function aggregateAuthorizedChildStream(
        string $moduleName,
        int $recordId,
        array $sources,
        int $limit,
        ?string $tablePrefix,
        PermissionContext $context,
    ): array {
        $mod = strtolower(trim($moduleName));
        if (
            $this->pdo === null || $mod === '' || $recordId <= 0
            || $this->guard === null || !$this->securityFilter->canViewModule($context, $this->guard, $mod)
        ) {
            return [];
        }
        $prefix = $this->resolveActivePrefix($tablePrefix);
        $entries = $this->collectAuthorizedSourceEntries($prefix, $mod, $recordId, $sources, $context);
        usort($entries, static function (array $a, array $b): int {
            $pinCmp = ((int) ($b['is_pinned'] ?? false)) <=> ((int) ($a['is_pinned'] ?? false));
            $dateCmp = strcmp((string) ($b['occurred_at'] ?? ''), (string) ($a['occurred_at'] ?? ''));

            return $pinCmp !== 0 ? $pinCmp : $dateCmp;
        });

        return array_slice($entries, 0, max(1, min(100, $limit)));
    }

    /**
     * Hydrates missing `author_name` fields across a batch of timeline entries in a single SQL query.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    public function hydrateEntryAuthors(string $prefix, array $entries, PermissionContext $context): array
    {
        $missing = array_values(array_filter($entries, static fn(array $e): bool => !isset($e['author_name'])));
        if ($missing === []) {
            return $entries;
        }
        $authors = $this->resolveAuthorIdentities($this->resolveActivePrefix($prefix), $missing, $context);
        foreach ($entries as &$entry) {
            if (!isset($entry['author_name'])) {
                $uid = (int) ($entry['author_id'] ?? 0);
                $entry['author_name'] = $authors[$uid]['name'] ?? ($uid > 0 ? ('User #' . $uid) : 'System');
                $entry['author_username'] = $authors[$uid]['username'] ?? '';
            }
        }
        unset($entry);

        return $entries;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchAuditStream(
        string $tablePrefix,
        string $moduleName,
        int $recordId,
        ?PermissionContext $context = null,
    ): array {
        $mod = strtolower(trim($moduleName));
        $prefix = $this->resolveActivePrefix($tablePrefix);
        if (
            $context === null
            || $this->guard === null
            || !$this->canReadAuditForParent($prefix, $mod, $recordId, $context)
        ) {
            return [];
        }

        return $this->sourceLoader->loadAuditEntries($prefix, $mod, $recordId, $context, $this->guard);
    }

    private function canReadAuditForParent(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
    ): bool {
        if (
            $this->pdo === null || $mod === '' || $recordId <= 0 || $this->guard === null
            || !$this->securityFilter->canViewModule($context, $this->guard, $mod)
            || !$this->securityFilter->canViewModule($context, $this->guard, self::MOD_AUDIT)
        ) {
            return false;
        }

        return $this->securityFilter->canAccessParentRecord(
            $this->pdo, $this->resolveModuleRecordTable($prefix, $mod), $mod, $recordId, $context, $this->guard
        );
    }

    /**
     * @param list<string> $activeSources
     * @return list<array<string, mixed>>
     */
    private function collectAuthorizedSourceEntries(
        string $prefix,
        string $mod,
        int $recordId,
        array $activeSources,
        PermissionContext $context,
    ): array {
        $guard = $this->guard;
        if ($guard === null) {
            return [];
        }
        $entries = [];
        if (in_array('comments', $activeSources, true)) {
            $items = $this->sourceLoader->loadCommentEntries($prefix, $mod, $recordId, $context, $guard);
            array_push($entries, ...$items);
        }
        if (in_array('calendar', $activeSources, true)) {
            $items = $this->sourceLoader->loadCalendarEntries($prefix, $mod, $recordId, $context, $guard);
            array_push($entries, ...$items);
        }
        if (in_array('checklist', $activeSources, true)) {
            $items = $this->sourceLoader->loadChecklistEntries($prefix, $mod, $recordId, $context, $guard);
            array_push($entries, ...$items);
        }
        if (in_array('emails', $activeSources, true)) {
            $items = $this->sourceLoader->loadEmailEntries($prefix, $mod, $recordId, $context, $guard);
            array_push($entries, ...$items);
        }
        if (in_array('documents', $activeSources, true)) {
            $items = $this->sourceLoader->loadDocumentEntries($prefix, $mod, $recordId, $context, $guard);
            array_push($entries, ...$items);
        }
        if (in_array('audit', $activeSources, true)) {
            array_push($entries, ...$this->fetchAuditStream($prefix, $mod, $recordId, $context));
        }

        return $entries;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function finalizeSortedEntries(
        array $entries,
        string $prefix,
        ?string $typeFilter,
        int $limit,
        PermissionContext $context,
    ): array {
        if ($typeFilter !== null && $typeFilter !== '' && $typeFilter !== 'all') {
            $entries = array_values(array_filter(
                $entries,
                static fn(array $e): bool => ($e['type'] ?? '') === $typeFilter
            ));
        }

        usort($entries, static function (array $a, array $b): int {
            $pinCmp = ((int) ($b['is_pinned'] ?? false)) <=> ((int) ($a['is_pinned'] ?? false));
            $dateCmp = strcmp((string) ($b['occurred_at'] ?? ''), (string) ($a['occurred_at'] ?? ''));

            return $pinCmp !== 0 ? $pinCmp : $dateCmp;
        });

        $sliced = array_slice($entries, 0, $limit);
        $authors = $this->resolveAuthorIdentities($prefix, $sliced, $context);
        foreach ($sliced as &$entry) {
            $uid = (int) ($entry['author_id'] ?? 0);
            $entry['author_name'] = $authors[$uid]['name'] ?? ($uid > 0 ? ('User #' . $uid) : 'System');
            $entry['author_username'] = $authors[$uid]['username'] ?? '';
        }
        unset($entry);

        return $sliced;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array<int, array{name: string, username: string}>
     */
    private function resolveAuthorIdentities(string $prefix, array $entries, PermissionContext $context): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn(array $e): int => (int) ($e['author_id'] ?? 0),
            $entries
        ))));
        $usrTable = $this->findTierTable($prefix . 'mod_users_records');
        if ($ids === [] || $usrTable === null || $this->pdo === null || $this->guard === null) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $usrTable);
        $params = [];
        $placeholders = [];
        foreach ($ids as $idx => $id) {
            $ph = ':au_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $id;
        }
        $hdSuffix = $this->securityFilter->buildHelpdeskCompanySuffix(
            $prefix, $cols, 'users', $context, $this->guard, $params
        );
        if ($hdSuffix === null) {
            return [];
        }
        $inSql = implode(', ', $placeholders);
        $sql = 'SELECT `id`, `first_name`, `last_name`, `username` ' . self::SQL_FROM
             . SqlIdentifierValidator::quote($usrTable) . " WHERE `id` IN ({$inSql}){$hdSuffix}";
        $map = [];
        foreach ($this->safeFetchAll($sql, $params) as $r) {
            $uname = trim((string) ($r['username'] ?? ''));
            $full = trim(((string) ($r['first_name'] ?? '')) . ' ' . ((string) ($r['last_name'] ?? '')));
            $map[(int) $r['id']] = ['name' => $full !== '' ? $full : $uname, 'username' => $uname];
        }

        return $map;
    }

    private function resolveModuleRecordTable(string $prefix, string $mod): ?string
    {
        $coreTable = $this->findTierTable($prefix . 'core_module_records');
        if ($coreTable !== null && $this->pdo !== null) {
            $rows = $this->safeFetchAll(
                'SELECT `table_name` ' . self::SQL_FROM . SqlIdentifierValidator::quote($coreTable)
                . ' WHERE `name` = :m AND `special_access` = 1 LIMIT 1',
                [':m' => $mod]
            );
            $mapped = isset($rows[0]['table_name']) ? trim((string) $rows[0]['table_name']) : '';
            if ($mapped !== '' && str_starts_with($mapped, $prefix) && $this->findTierTable($mapped) !== null) {
                return $mapped;
            }
        }

        return $this->findTierTable($prefix . 'mod_' . $mod . '_records');
    }

    private function findTierTable(string $tableName): ?string
    {
        return ($this->pdo !== null && SqlIdentifierValidator::isValid($tableName)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== []) ? $tableName : null;
    }

    /** @param array<int|string, mixed> $params @return list<array<string, mixed>> */
    private function safeFetchAll(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo?->prepare($sql);
            $stmt?->execute($params);
            return $stmt !== null ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[RecordTimelineAggregatorService] ' . $e->getMessage());
            return [];
        }
    }

    private function resolveActivePrefix(?string $tablePrefix): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';

        return TierRegistry::isValidPrefix($candidate) ? $candidate : $this->defaultPrefix;
    }
}
