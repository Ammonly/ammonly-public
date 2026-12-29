<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowFormMaterializationRepository;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;
use PDO;

/**
 * CRM Inbox Target Handler for declarative CMS Form submissions (`cms_forms` -> `CRM` `#145 forms`).
 *
 * Strictly preserves 2-step decoupling:
 * 1. Always persists the immutable submission + SHA-256 GDPR consent snapshot idempotently by `event_uuid`
 *    into `c_mod_form_submissions_records` (`submission_status = 'accepted'`).
 * 2. Invokes `#65 Workflows` (`WorkflowDagEngine::executeAfterHook('forms', 'after_create', ...)`) so target
 *    entity materialization (`Lead`, `Contact`, `Inquiry`, `Ticket`) occurs ONLY when an active workflow is enabled.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class FormSubmissionSyncTargetHandler
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private SqlWorkflowFormMaterializationRepository $ledgerRepository;

    public function __construct(
        private PDO $crmPdo,
        private ?WorkspaceIdentityResolverService $identityResolver = null,
        ?SqlWorkflowFormMaterializationRepository $ledgerRepository = null,
    ) {
        $this->ledgerRepository = $ledgerRepository
            ?? new SqlWorkflowFormMaterializationRepository($this->crmPdo, AppTier::workspace()->prefix());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function applyFormSubmissionPayload(
        array $payload,
        string $eventUuid = '',
        ?int $existingRecordId = null,
    ): array {
        $uuid = strtolower(trim($eventUuid !== '' ? $eventUuid : (string) ($payload['event_uuid'] ?? '')));
        if ($uuid === '') {
            $uuid = self::generateUuidV4();
        }

        $resolver = $this->identityResolver ?? new WorkspaceIdentityResolverService($this->crmPdo);
        $ownerId = $resolver->resolveDefaultOwnerId();
        $row = $this->buildLedgerInsertRow($payload, $uuid, $ownerId);
        [$submissionId, $isNew] = $this->ledgerRepository->insertLedgerRowIfMissing($row, $uuid, $existingRecordId);

        if ($submissionId > 0 && $isNew) {
            $this->triggerActiveFormsWorkflows($submissionId, $ownerId);
        }

        return $this->buildCorrelatedResult($submissionId);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildLedgerInsertRow(array $payload, string $uuid, int $ownerId): array
    {
        $now = gmdate(self::TS_MICRO);
        $pageId = isset($payload['page_id']) && (int) $payload['page_id'] > 0 ? (int) $payload['page_id'] : null;

        return [
            'event_uuid'           => $uuid,
            'form_key'             => trim((string) ($payload['form_key'] ?? 'cms_form')) ?: 'cms_form',
            'form_type'            => trim((string) ($payload['form_type'] ?? 'lead')) ?: 'lead',
            'page_id'              => $pageId,
            'campaign_public_name' => self::nullIfEmpty($payload['campaign_public_name'] ?? null),
            'company_name'         => self::nullIfEmpty($payload['company_name'] ?? null),
            'first_name'           => trim((string) ($payload['first_name'] ?? '')),
            'last_name'            => self::nullIfEmpty($payload['last_name'] ?? null),
            'email'                => self::nullIfEmpty($payload['email'] ?? null),
            'phone'                => self::nullIfEmpty($payload['phone'] ?? null),
            'submission_status'    => trim((string) ($payload['submission_status'] ?? 'accepted')) ?: 'accepted',
            'requested_action'     => trim((string) ($payload['requested_action'] ?? 'submit')) ?: 'submit',
            'occurred_at'          => self::nullIfEmpty($payload['occurred_at'] ?? null) ?? $now,
            'ip_address'           => self::nullIfEmpty($payload['ip_address'] ?? null),
            'user_agent'           => self::nullIfEmpty($payload['user_agent'] ?? null),
            'source'               => trim((string) ($payload['source'] ?? 'shop_cms_form')) ?: 'shop_cms_form',
            'source_url'           => self::nullIfEmpty($payload['source_url'] ?? null),
            'language_code'        => trim((string) ($payload['language_code'] ?? 'en')) ?: 'en',
            'consent_version'      => trim((string) ($payload['consent_version'] ?? '2026.1')) ?: '2026.1',
            'consents_json'        => self::encodeJsonColumn($payload['consents_json'] ?? null),
            'payload_json'         => self::encodeJsonColumn($payload['payload_json'] ?? null),
            'context_json'         => self::encodeJsonColumn($payload['context_json'] ?? null),
            'special_access'       => 1,
            'owner'                => $ownerId,
            'created_by'           => $ownerId,
            'created_at'           => $now,
            'updated_at'           => $now,
        ];
    }

    private function triggerActiveFormsWorkflows(int $submissionId, int $ownerId): void
    {
        if (!$this->ledgerRepository->hasWorkflowsTable()) {
            return;
        }
        $row = $this->ledgerRepository->fetchSubmissionRow($submissionId);
        if ($row === []) {
            return;
        }
        $wfRepo = new SqlWorkflowRepository($this->crmPdo, AppTier::workspace()->prefix());
        $engine = new WorkflowDagEngine($wfRepo, $this->crmPdo, AppTier::workspace()->prefix());
        $ctx = new PermissionContext(
            actorUserId: $ownerId,
            actorIp: '127.0.0.1',
            isSuperuser: false,
            ownerScopeEnabled: false,
            actorProfileId: 1,
            realUserId: $ownerId,
            realUserName: 'workflow-sync',
            actorTierId: AppTier::workspace()->tierId(),
            actorAccessId: 1,
        );
        $engine->executeAfterHook('forms', 'after_create', $submissionId, $row, null, $ctx);
    }

    /** @return array<string, mixed> */
    private function buildCorrelatedResult(int $submissionId): array
    {
        $row = $submissionId > 0 ? $this->ledgerRepository->fetchSubmissionRow($submissionId) : [];
        $inquiryId = self::positiveIntOrNull($row['inquiry_id'] ?? null);
        $partnerId = self::positiveIntOrNull($row['partner_id'] ?? null)
            ?? ($inquiryId !== null ? $this->ledgerRepository->fetchInquiryPartnerId($inquiryId) : null);

        return [
            'form_submission_id' => $submissionId,
            'submission_status'  => (string) ($row['submission_status'] ?? 'accepted'),
            'contact_id'         => self::positiveIntOrNull($row['contact_id'] ?? null),
            'company_id'         => self::positiveIntOrNull($row['company_id'] ?? null),
            'partner_id'         => $partnerId,
            'campaign_id'        => self::positiveIntOrNull($row['campaign_id'] ?? null),
            'inquiry_id'         => $inquiryId,
            'ticket_id'          => self::positiveIntOrNull($row['ticket_id'] ?? null),
            'target_module'      => self::nullIfEmpty($row['target_module'] ?? null),
            'target_record_id'   => self::positiveIntOrNull($row['target_record_id'] ?? null),
        ];
    }

    private static function positiveIntOrNull(mixed $val): ?int
    {
        return (is_numeric($val) && (int) $val > 0) ? (int) $val : null;
    }

    private static function nullIfEmpty(mixed $val): ?string
    {
        if (!is_scalar($val)) {
            return null;
        }
        $trimmed = trim((string) $val);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function encodeJsonColumn(mixed $val): ?string
    {
        if ($val === null || $val === '') {
            return null;
        }
        if (is_string($val)) {
            return $val;
        }
        $encoded = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : null;
    }

    private static function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
