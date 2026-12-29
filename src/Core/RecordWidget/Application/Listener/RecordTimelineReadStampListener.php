<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Application\Service\RecordTimelineReadStateService;
use App\Core\RecordWidget\Domain\Repository\RecordTimelineReadRepositoryInterface;
use App\Core\RecordWidget\Infrastructure\Repository\SqlRecordTimelineReadRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Advances the acting user's `last_read_at` watermark on linked parent records whenever
 * the user actively adds or mutates a timeline activity (`comments`, `calendar`, `documents`,
 * or outbound `emails`) — while strictly ignoring background/unauthenticated/inbound events.
 */
final readonly class RecordTimelineReadStampListener
{
    private const array ACTIVITY_MODULES = ['comments', 'calendar', 'documents', 'emails'];
    private const array POLY_REF_KEYS = [
        'related_party_ref', 'contact_ref', 'process_ref', 'subprocess_ref',
    ];
    private const array FK_TO_MODULE_MAP = [
        'company_id'     => 'companies',
        'partner_id'     => 'partners',
        'supplier_id'    => 'suppliers',
        'contact_id'     => 'contacts',
        'opportunity_id' => 'opportunities',
        'project_id'     => 'projects',
        'contract_id'    => 'contracts',
        'ticket_id'      => 'tickets',
        'quote_id'       => 'quotes',
        'order_id'       => 'orders',
        'invoice_id'     => 'invoices',
    ];

    private RecordTimelineReadStateService $readStateService;
    private RecordTimelineReadRepositoryInterface $readRepository;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        ?RecordTimelineReadStateService $readStateService = null,
        ?RecordTimelineReadRepositoryInterface $readRepository = null,
    ) {
        $this->readRepository = $readRepository ?? new SqlRecordTimelineReadRepository($pdo);
        $this->readStateService = $readStateService
            ?? new RecordTimelineReadStateService($pdo, $defaultPrefix, $this->readRepository);
    }

    public function onRecordCreated(RecordCreatedEvent $event): void
    {
        $this->stampLinkedTargets($event->moduleName, $event->recordId, $event->payload, $event->context);
    }

    public function onRecordUpdated(RecordUpdatedEvent $event): void
    {
        $mod = $this->normalizeModule($event->moduleName);
        if (!in_array($mod, self::ACTIVITY_MODULES, true) || !$event->context->isAuthenticated()) {
            return;
        }
        $prefix = $this->resolvePrefix($event->context, null);
        $payload = $this->loadPersistedActivityRow($prefix, $mod, $event->recordId);
        foreach ($event->diff as $fieldKey => $change) {
            if (is_array($change) && array_key_exists('new', $change)) {
                $payload[$fieldKey] = $change['new'];
            }
        }
        $this->stampLinkedTargets($mod, $event->recordId, $payload, $event->context, $prefix);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function stampLinkedTargets(
        string $activityModule,
        int $activityRecordId,
        array $payload,
        PermissionContext $context,
        ?string $explicitPrefix = null,
    ): void {
        $auditId = $context->getAuditActorUserId();
        $resolvedUserId = $auditId > 0 ? $auditId : $context->actorUserId;
        $actorUserId = $context->isAuthenticated() ? $resolvedUserId : 0;
        $mod = $this->normalizeModule($activityModule);
        $isInboundEmail = $mod === 'emails' && strtolower(trim((string) ($payload['direction'] ?? ''))) !== 'outbound';
        if ($actorUserId <= 0 || !in_array($mod, self::ACTIVITY_MODULES, true) || $isInboundEmail) {
            return;
        }

        $prefix = $this->resolvePrefix($context, $explicitPrefix);
        $targets = $this->extractPayloadTargets($payload);
        foreach ($this->readRepository->fetchCompanionRelationTargets($prefix, $mod, $activityRecordId) as $k => $p) {
            $targets[$k] = $p;
        }

        foreach ($targets as ['module' => $targetMod, 'id' => $targetId]) {
            if ($targetMod !== $mod || $targetId !== $activityRecordId) {
                $this->readStateService->markRead($targetMod, $targetId, $actorUserId, $prefix);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadPersistedActivityRow(string $prefix, string $mod, int $recordId): array
    {
        if ($this->pdo === null || $recordId <= 0) {
            return [];
        }
        $table = RecordCompanionTableResolver::resolveModuleRecordsTable($this->pdo, $prefix, null, $mod);
        if ($table === null) {
            return [];
        }
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));

        return $cols !== []
            ? ((new RecordSecurityRowReader())->fetch($this->pdo, $table, $recordId, $cols) ?? [])
            : [];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, array{module: string, id: int}>
     */
    private function extractPayloadTargets(array $payload): array
    {
        $targets = [];
        $directMod = $this->normalizeModule((string) ($payload['target_module'] ?? ''));
        $directId = (int) ($payload['target_record_id'] ?? 0);
        if ($directMod !== '' && $directId > 0) {
            $targets["{$directMod}:{$directId}"] = ['module' => $directMod, 'id' => $directId];
        }

        foreach (self::POLY_REF_KEYS as $refKey) {
            $raw = trim((string) ($payload[$refKey] ?? ''));
            if (preg_match('/^([a-z0-9_]{1,64}):(\d+)$/i', $raw, $m) === 1 && (int) $m[2] > 0) {
                $tMod = strtolower($m[1]);
                $tId = (int) $m[2];
                $targets["{$tMod}:{$tId}"] = ['module' => $tMod, 'id' => $tId];
            }
        }

        foreach (self::FK_TO_MODULE_MAP as $fkCol => $targetMod) {
            $fkId = (int) ($payload[$fkCol] ?? 0);
            if ($fkId > 0) {
                $targets["{$targetMod}:{$fkId}"] = ['module' => $targetMod, 'id' => $fkId];
            }
        }

        return $targets;
    }

    private function normalizeModule(string $moduleName): string
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            $clean = explode('.', $clean, 2)[1];
        }

        return preg_match('/^[a-z0-9_]{1,64}$/', $clean) === 1 ? $clean : '';
    }

    private function resolvePrefix(PermissionContext $context, ?string $explicitPrefix): string
    {
        if ($explicitPrefix !== null && TierRegistry::isValidPrefix(trim($explicitPrefix))) {
            return trim($explicitPrefix);
        }
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier !== null && !$actorTier->isControlPlane()) {
            return $actorTier->prefix();
        }

        return TierPrefixResolver::explicitOrActive(null);
    }
}
