<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlTicketExtendedActionsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\RecordSyncAuditService;
use App\Core\Sync\Application\Service\SyncRecordIdMapperService;
use App\Core\Sync\Application\Service\TicketEmailSyncBridgeService;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\User\KnowledgeBase\Application\Service\KnowledgeBaseTicketPublisherService;
use App\Modules\User\Tickets\Application\Service\SlaPauseLifecycleService;
use App\Modules\User\Tickets\Application\Service\TicketSplitApplicationService;
use App\Modules\User\Webmail\Application\Service\EmailSmartRecordExtractorService;
use PDO;

/**
 * Application Service Gateway mediating persistence & domain services for Engine HTMX Web Dispatchers
 * (`HtmxRecordMergeDispatcher`, `HtmxRecordSyncAuditDispatcher`, `HtmxTicketExtendedActionsDispatcher`)
 * so Presentation Web dispatchers hold zero direct `PDO` or `Sql*Repository` references.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class HtmxEngineExtendedActionGateway
{
    public function __construct(
        private ?PDO $pdo,
        private PermissionGuard $guard,
    ) {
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

    public function createTicketSplitService(): TicketSplitApplicationService
    {
        return new TicketSplitApplicationService($this->requirePdo(), $this->guard);
    }

    public function createSyncAuditService(): RecordSyncAuditService
    {
        $pdo = $this->requirePdo();
        $idMapper = new SyncRecordIdMapperService(new SqlSyncIdentityMapRepository($pdo), $pdo);

        return new RecordSyncAuditService($pdo, $idMapper, null, new TicketEmailSyncBridgeService($pdo, $idMapper));
    }

    public function createKbPublisherService(): KnowledgeBaseTicketPublisherService
    {
        return new KnowledgeBaseTicketPublisherService($this->requirePdo(), $this->guard);
    }

    public function createEmailSmartExtractorService(): EmailSmartRecordExtractorService
    {
        return new EmailSmartRecordExtractorService($this->requirePdo(), $this->guard);
    }

    public function createSlaPauseService(): SlaPauseLifecycleService
    {
        return new SlaPauseLifecycleService($this->requirePdo());
    }

    /** @return array<string, mixed>|null */
    public function fetchAvailableRecord(string $tableName, int $recordId, PermissionContext $ctx): ?array
    {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($tableName) || $recordId <= 0) {
            return null;
        }
        $row = SqlTableSchemaHelper::fetchRecordById($this->pdo, $tableName, $recordId);
        if ($row === null || !$this->isRecordAccessibleInScope($row, $ctx, $tableName)) {
            return null;
        }

        return $row;
    }

    public function resolveActiveTierPrefix(PermissionContext $ctx): string
    {
        return match ($ctx->actorTierId) {
            2       => AppTier::helpdesk()->prefix(),
            3       => AppTier::crm()->prefix(),
            4       => AppTier::shop()->prefix(),
            default => SqlTicketExtendedActionsRepository::normalizeTierPrefix(
                (new TierPrefixResolver())->resolvePrefix()
            ),
        };
    }

    public function resolveTicketsTable(string $prefix): string
    {
        return $this->ticketRepo($prefix)->resolveTicketsTable($prefix);
    }

    public function resolveEmailsTable(string $prefix): string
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
        if ($accessible && $ctx->actorTierId === 2 && array_key_exists('company_id', $row)
            && !$this->guard->canAction($ctx, 'all_companies')
        ) {
            $actorCompanyId = $ctx->actorCompanyId;
            $accessible = $actorCompanyId !== null
                && $actorCompanyId > 0
                && (int) $row['company_id'] === $actorCompanyId;
        }
        if ($accessible && $tableName !== ''
            && TierRegistry::extractTablePrefix($tableName) !== null
            && preg_match('/^[a-z][a-z0-9]{0,6}_(?:mod|core)_([a-z0-9_]+)_records$/', $tableName, $m) === 1
        ) {
            $accessible = $this->guard->canRecord($ctx, $row + ['module_name' => $m[1]], 'read');
        }

        return $accessible;
    }
}
