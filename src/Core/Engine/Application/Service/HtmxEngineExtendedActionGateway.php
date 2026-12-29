<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlTicketExtendedActionsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Sync\Application\Service\RecordSyncAuditService;
use App\Core\Sync\Application\Service\SyncRecordIdMapperService;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use LogicException;
use PDO;

/**
 * Application Service Gateway mediating persistence & domain services for Engine HTMX Web Dispatchers
 * (`HtmxRecordMergeDispatcher`, `HtmxRecordSyncAuditDispatcher`, `HtmxTicketExtendedActionsDispatcher`)
 * so Presentation Web dispatchers hold zero direct `PDO` or `Sql*Repository` references and Core Engine
 * holds zero `App\Modules\*` imports.
 *
 * @package App\Core\Engine\Application\Service
 */
final class HtmxEngineExtendedActionGateway implements ResettableCacheInterface
{
    /** @var array<string, callable(PDO, PermissionGuard): object> */
    private static array $globalFactories = [];

    /** @var array<string, callable(PDO, PermissionGuard): object> */
    private array $serviceFactories = [];

    /** @param array<string, mixed> $serviceFactories */
    public function __construct(
        private readonly ?PDO $pdo,
        private readonly PermissionGuard $guard,
        array $serviceFactories = [],
    ) {
        foreach ($serviceFactories as $key => $factory) {
            if (is_string($key) && $key !== '' && is_callable($factory)) {
                $this->serviceFactories[$key] = $factory;
            }
        }
    }

    /** @param callable(PDO, PermissionGuard): object $factory */
    public static function registerGlobalFactory(string $key, callable $factory): void
    {
        $cleanKey = trim($key);
        if ($cleanKey !== '') {
            RuntimeMemoryRegistry::register(self::class);
            self::$globalFactories[$cleanKey] = $factory;
        }
    }

    public static function clearGlobalFactories(): void
    {
        self::$globalFactories = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearGlobalFactories();
    }

    public function isAvailable(): bool
    {
        return $this->pdo !== null;
    }

    public function getGuard(): PermissionGuard
    {
        return $this->guard;
    }

    public function createMergeService(): UniversalRecordMergeService
    {
        return new UniversalRecordMergeService($this->requirePdo(), $this->guard);
    }

    public function createLockService(): RecordLockApplicationService
    {
        return new RecordLockApplicationService($this->requirePdo(), $this->guard);
    }

    public function createTicketSplitService(): object
    {
        return $this->resolveModuleService('ticket_split');
    }

    public function createSyncAuditService(): RecordSyncAuditService
    {
        $pdo = $this->requirePdo();
        $idMapper = new SyncRecordIdMapperService(new SqlSyncIdentityMapRepository($pdo), $pdo);

        return new RecordSyncAuditService($pdo, $idMapper);
    }

    public function createKbPublisherService(): object
    {
        return $this->resolveModuleService('kb_publisher');
    }

    public function createEmailSmartExtractorService(): object
    {
        return $this->resolveModuleService('email_smart_extractor');
    }

    public function createSlaPauseService(): object
    {
        return $this->resolveModuleService('sla_pause');
    }

    private function resolveModuleService(string $key): object
    {
        $pdo = $this->requirePdo();
        $factory = $this->serviceFactories[$key] ?? self::$globalFactories[$key] ?? null;
        if ($factory === null) {
            throw new LogicException(sprintf("Extended action factory '%s' is not registered.", $key));
        }

        return $factory($pdo, $this->guard);
    }

    /** @return array<string, mixed>|null */
    public function fetchAvailableRecord(string $tableName, int $recordId, PermissionContext $ctx): ?array
    {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($tableName) || $recordId <= 0) {
            return null;
        }
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName));
        $row = $cols !== []
            ? (new RecordSecurityRowReader())->fetch($this->pdo, $tableName, $recordId, $cols)
            : null;

        return ($row !== null && $this->isRecordAccessibleInScope($row, $ctx, $tableName)) ? $row : null;
    }

    public function resolveActiveTierPrefix(PermissionContext $ctx): ?string
    {
        return $ctx->actorTierId > 0
            ? AppTier::tryFromTierId($ctx->actorTierId)?->prefix()
            : null;
    }

    public function resolveTicketsTable(string $prefix): ?string
    {
        return $this->ticketRepo($prefix)->resolveTicketsTable($prefix);
    }

    public function resolveEmailsTable(string $prefix): ?string
    {
        return $this->ticketRepo($prefix)->resolveEmailsTable($prefix);
    }

    public function hasTableColumn(string $table, string $column): bool
    {
        return $this->pdo !== null && SqlTableSchemaHelper::hasColumn($this->pdo, $table, $column);
    }

    /** @return array<string, mixed>|null */
    public function fetchScopedRow(string $table, int $id, string $prefix, ?int $companyId = null): ?array
    {
        return $this->ticketRepo($prefix)->fetchRow($table, $id, $companyId);
    }

    /** @return list<array<string, mixed>> */
    public function searchKbArticles(string $search, string $prefix, ?int $companyId = null): array
    {
        return $this->ticketRepo($prefix)->searchKbArticles($search, $prefix, $companyId);
    }

    /** @return list<array<string, mixed>> */
    public function searchCannedResponses(string $search, string $prefix, ?int $companyId = null): array
    {
        return $this->ticketRepo($prefix)->searchCannedResponses($search, $prefix, $companyId);
    }

    /** @return array<string, mixed>|null */
    public function fetchKbArticle(int $articleId, string $prefix, ?int $companyId = null): ?array
    {
        return $this->ticketRepo($prefix)->fetchKbArticle($articleId, $prefix, $companyId);
    }

    public function incrementKbVote(int $articleId, bool $helpful, string $prefix, ?int $companyId = null): void
    {
        $this->ticketRepo($prefix)->incrementKbVote($articleId, $helpful, $prefix, $companyId);
    }

    public function updatePendingTimer(
        string $table,
        int $id,
        string $status,
        string $until,
        string $prefix,
        ?int $companyId = null,
    ): void {
        $this->ticketRepo($prefix)->updatePendingTimer($table, $id, $status, $until, $companyId);
    }

    private function ticketRepo(string $prefix): SqlTicketExtendedActionsRepository
    {
        return new SqlTicketExtendedActionsRepository($this->requirePdo(), $prefix);
    }

    private function requirePdo(): PDO
    {
        if ($this->pdo === null) {
            throw new \LogicException('Database connection is unavailable.');
        }

        return $this->pdo;
    }

    /** @param array<string, mixed> $row */
    private function isRecordAccessibleInScope(array $row, PermissionContext $ctx, string $tableName = ''): bool
    {
        $accessible = $ctx->isAuthenticated()
            && (!array_key_exists('special_access', $row) || (int) $row['special_access'] === 1);
        if (
            $accessible
            && TierAccessPolicy::hasCompanyIsolationForContext($ctx)
            && array_key_exists('company_id', $row)
            && !$this->guard->canAction($ctx, 'all_companies')
        ) {
            $actorCompanyId = $ctx->actorCompanyId;
            $accessible = $actorCompanyId !== null
                && $actorCompanyId > 0
                && (int) $row['company_id'] === $actorCompanyId;
        }
        $prefix = $tableName !== '' ? TierRegistry::extractTablePrefix($tableName) : null;
        if ($accessible && $prefix !== null) {
            $rest = substr($tableName, strlen($prefix));
            if (preg_match('/^(?:mod|core)_([a-z0-9_]+)_records$/', $rest, $m) === 1) {
                $accessible = $this->guard->canRecord($ctx, $row + ['module_name' => $m[1]], 'read');
            }
        }

        return $accessible;
    }
}
