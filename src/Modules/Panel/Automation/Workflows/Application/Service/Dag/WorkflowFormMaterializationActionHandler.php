<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Infrastructure\Repository\SqlWorkspaceLeadSyncTargetRepository;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowFormMaterializationRepository;
use PDO;

/**
 * Executes the decoupled `#65 Workflows` DAG node `action_materialize_form_submission`.
 *
 * Reads an immutable `#145 forms` submission, deduplicates/creates target business entities
 * (`Contact`, `Company`/`Partner` `status='lead'`, `Campaign` M:M, `Inquiry`, or `Ticket` with automatic
 * `CRM -> Helpdesk` outbox sync when `Company.is_helpdesk_enabled = 1`), and stamps correlated IDs.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service\Dag
 */
final readonly class WorkflowFormMaterializationActionHandler
{
    private SqlWorkflowFormMaterializationRepository $repository;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowFormMaterializationRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlWorkflowFormMaterializationRepository($this->pdo, $tablePrefix);
    }

    /** @param array<string, mixed> $params */
    public function execute(WorkflowExecutionContext $execContext, array $params = []): WorkflowExecutionContext
    {
        if ($this->pdo === null) {
            return $execContext;
        }
        $nodeId = (string) ($params['_node_id'] ?? 'action_materialize_form_submission');
        $submissionId = (int) ($execContext->recordId ?? ($execContext->currentData['id'] ?? 0));
        $stored = $submissionId > 0 ? $this->repository->fetchSubmissionRow($submissionId) : [];
        $data = array_merge($stored, $execContext->currentData);

        if (($data['submission_status'] ?? '') === 'processed' && (int) ($data['target_record_id'] ?? 0) > 0) {
            return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
                'status'           => 'already_processed',
                'target_module'    => $data['target_module'] ?? null,
                'target_record_id' => (int) $data['target_record_id'],
            ]);
        }

        $targetMode = self::resolveTargetMode($data, $params);
        $outcome = $this->materializeEntities($submissionId, $data, $targetMode, $params);
        $this->repository->stampMaterializedOutcome($submissionId, (string) ($data['form_key'] ?? ''), $outcome);

        $merged = array_merge($data, $outcome, ['submission_status' => 'processed']);

        return $execContext->withCurrentData($merged)->withNodeOutput($nodeId, ['status' => 'processed'] + $outcome);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $params
     */
    private static function resolveTargetMode(array $data, array $params): string
    {
        $explicit = strtolower(trim((string) ($params['target_mode'] ?? 'auto')));
        if (in_array($explicit, ['lead', 'contact', 'inquiry', 'ticket', 'partner'], true)) {
            return $explicit;
        }

        return match (strtolower(trim((string) ($data['form_type'] ?? 'lead')))) {
            'ticket'                => 'ticket',
            'contact', 'newsletter' => 'contact',
            'inquiry', 'custom'     => 'inquiry',
            default                 => 'lead',
        };
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function materializeEntities(int $submissionId, array $data, string $mode, array $params): array
    {
        assert($this->pdo !== null);
        $payload = self::decodeJsonMap($data['payload_json'] ?? null);
        $contextMap = self::decodeJsonMap($data['context_json'] ?? null);
        $resolver = new WorkspaceIdentityResolverService($this->pdo);
        $leadRepo = new SqlWorkspaceLeadSyncTargetRepository($this->pdo);

        $ownerId = isset($params['owner_id']) && (int) $params['owner_id'] > 0
            ? (int) $params['owner_id']
            : $resolver->resolveDefaultOwnerId();
        $email = WorkspaceIdentityResolverService::normalizeEmail(
            (string) ($data['email'] ?? ($payload['email'] ?? ''))
        );
        $phone = trim((string) ($data['phone'] ?? ($payload['phone'] ?? '')));
        $companyName = trim((string) ($data['company_name'] ?? ($payload['company_name'] ?? '')));
        $taxId = trim((string) ($payload['tax_id'] ?? ($payload['nip'] ?? ($payload['tax_identifier'] ?? ''))));
        [$firstName, $lastName] = self::extractNames($data, $payload);
        $leadType = $mode === 'partner' || strtolower((string) ($contextMap['lead_type'] ?? '')) === 'partner'
            ? 'partner'
            : 'company';

        SyncExecutionContext::enter('contacts', 0);
        try {
            [$partnerId, $companyId, $contactId] = $this->resolveIdentityGraph(
                $resolver, $leadRepo, $leadType, $mode, [
                    'company_name' => $companyName, 'tax_id' => $taxId, 'first_name' => $firstName,
                    'last_name' => $lastName, 'email' => $email, 'phone' => $phone,
                    'locale' => (string) ($data['language_code'] ?? 'en'), 'owner_id' => $ownerId,
                ]
            );
            $campaignName = trim((string) ($data['campaign_public_name'] ?? ''));
            $campaignId = $leadRepo->resolveAndLinkCampaign($campaignName, $contactId);
            if ($campaignId !== null && $submissionId > 0) {
                $this->repository->linkCampaignFormMm($campaignId, $submissionId);
            }
            $target = $this->dispatchTargetRecord($leadRepo, $mode, [
                'data' => $data, 'payload' => $payload, 'params' => $params, 'lead_type' => $leadType,
                'company_name' => $companyName, 'first_name' => $firstName, 'last_name' => $lastName,
                'email' => $email, 'phone' => $phone, 'owner_id' => $ownerId, 'contact_id' => $contactId,
                'company_id' => $companyId, 'partner_id' => $partnerId, 'campaign_id' => $campaignId,
            ]);
        } finally {
            SyncExecutionContext::leave('contacts', 0);
        }

        return [
            'contact_id'       => $contactId,
            'company_id'       => $companyId,
            'partner_id'       => $partnerId,
            'campaign_id'      => $campaignId,
            'inquiry_id'       => $target['inquiry_id'],
            'ticket_id'        => $target['ticket_id'],
            'target_module'    => $target['target_module'],
            'target_record_id' => $target['target_record_id'],
        ];
    }

    /**
     * @param array<string, mixed> $idCtx
     * @return array{0: ?int, 1: ?int, 2: ?int}
     */
    private function resolveIdentityGraph(
        WorkspaceIdentityResolverService $resolver,
        SqlWorkspaceLeadSyncTargetRepository $leadRepo,
        string $leadType,
        string $mode,
        array $idCtx,
    ): array {
        $companyName = (string) $idCtx['company_name'];
        $email = (string) $idCtx['email'];
        $phone = (string) $idCtx['phone'];
        $nullPhone = $phone !== '' ? $phone : null;

        if ($leadType === 'partner' && in_array($mode, ['lead', 'partner'], true)) {
            $contactId = $resolver->resolveOrCreateContact(
                (string) $idCtx['first_name'], (string) $idCtx['last_name'], $email, $nullPhone, null,
                ['company_name' => $companyName]
            );
            $partnerId = $companyName !== ''
                ? $leadRepo->resolveOrCreatePartnerLead(
                    $companyName, $email, $phone, (string) $idCtx['locale'], (int) $idCtx['owner_id']
                )
                : null;
            if ($partnerId !== null && $contactId !== null) {
                $leadRepo->linkPartnerContact($partnerId, $contactId);
            }

            return [$partnerId, null, $contactId];
        }

        $companyStatus = $mode === 'lead' ? 'lead' : 'active';
        $effCompanyName = self::resolveEffectiveCompanyName(
            $companyName,
            $mode,
            (string) $idCtx['first_name'],
            (string) $idCtx['last_name'],
            $email
        );
        $companyId = $effCompanyName !== ''
            ? $resolver->resolveOrCreateCompany(
                $effCompanyName,
                (string) $idCtx['tax_id'],
                ['email' => $email, 'phone' => $phone, 'status' => $companyStatus],
                null,
                false
            )
            : null;
        $contactId = $resolver->resolveOrCreateContact(
            (string) $idCtx['first_name'], (string) $idCtx['last_name'], $email, $nullPhone, $companyId,
            ['company_name' => $effCompanyName]
        );

        return [null, $companyId, $contactId];
    }

    private static function resolveEffectiveCompanyName(
        string $companyName,
        string $mode,
        string $firstName,
        string $lastName,
        string $email,
    ): string {
        if ($companyName !== '' || $mode !== 'ticket') {
            return $companyName;
        }
        $fullName = trim($firstName . ' ' . $lastName);
        if ($fullName !== '') {
            return $fullName;
        }

        return $email !== '' ? $email : 'Support Requester';
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array{inquiry_id: ?int, ticket_id: ?int, target_module: ?string, target_record_id: ?int}
     */
    private function dispatchTargetRecord(
        SqlWorkspaceLeadSyncTargetRepository $leadRepo,
        string $mode,
        array $ctx,
    ): array {
        return match ($mode) {
            'contact' => self::buildTargetOutcome('contacts', (int) ($ctx['contact_id'] ?? 0)),
            'ticket'  => self::buildTargetOutcome('tickets', $this->materializeSupportTicket($ctx)),
            default   => self::buildTargetOutcome('inquiries', $this->materializeInquiry($leadRepo, $ctx)),
        };
    }

    /** @return array{inquiry_id: ?int, ticket_id: ?int, target_module: ?string, target_record_id: ?int} */
    private static function buildTargetOutcome(string $module, int $recordId): array
    {
        $validId = $recordId > 0 ? $recordId : null;

        return [
            'inquiry_id'       => $module === 'inquiries' ? $validId : null,
            'ticket_id'        => $module === 'tickets' ? $validId : null,
            'target_module'    => $validId !== null ? $module : null,
            'target_record_id' => $validId,
        ];
    }

    /** @param array<string, mixed> $ctx */
    private function materializeSupportTicket(array $ctx): int
    {
        $payload = $ctx['payload'];
        $params = $ctx['params'];
        $data = $ctx['data'];
        $subject = trim((string) ($payload['subject'] ?? ($payload['title'] ?? '')));
        if ($subject === '') {
            $subject = '[Form: ' . (string) ($data['form_key'] ?? 'support') . '] Support Request';
        }
        $desc = trim((string) ($payload['description'] ?? ($payload['message'] ?? $subject)));
        $cat = trim((string) ($payload['category'] ?? ($params['ticket_category'] ?? 'general'))) ?: 'general';
        $prio = trim((string) ($payload['priority'] ?? ($params['ticket_priority'] ?? 'normal'))) ?: 'normal';

        return $this->repository->insertSupportTicketAndEnqueueHelpdeskSync([
            'subject'     => $subject,
            'description' => $desc,
            'category'    => $cat,
            'priority'    => $prio,
            'contact_id'  => $ctx['contact_id'],
            'company_id'  => $ctx['company_id'],
            'owner_id'    => $ctx['owner_id'],
        ]);
    }

    /** @param array<string, mixed> $ctx */
    private function materializeInquiry(SqlWorkspaceLeadSyncTargetRepository $leadRepo, array $ctx): int
    {
        $data = $ctx['data'];
        $payload = $ctx['payload'];
        $fullName = trim($ctx['first_name'] . ' ' . $ctx['last_name']);
        $existingId = isset($data['inquiry_id']) && (int) $data['inquiry_id'] > 0 ? (int) $data['inquiry_id'] : null;

        return $leadRepo->upsertInquiryAndInitialMessage([
            'existing_id'   => $existingId,
            'event_uuid'    => (string) ($data['event_uuid'] ?? ''),
            'lead_type'     => $ctx['lead_type'],
            'form_key'      => (string) ($data['form_key'] ?? 'cms_form'),
            'company_name'  => $ctx['company_name'] !== '' ? $ctx['company_name'] : $fullName,
            'full_name'     => $fullName,
            'first_name'    => $ctx['first_name'],
            'last_name'     => $ctx['last_name'],
            'email'         => $ctx['email'],
            'phone'         => $ctx['phone'],
            'message'       => trim((string) ($payload['message'] ?? ($payload['description'] ?? ''))),
            'source_url'    => (string) ($data['source_url'] ?? ''),
            'campaign_name' => (string) ($data['campaign_public_name'] ?? ''),
            'owner_id'      => $ctx['owner_id'],
            'contact_id'    => $ctx['contact_id'],
            'company_id'    => $ctx['company_id'],
            'partner_id'    => $ctx['partner_id'],
            'campaign_id'   => $ctx['campaign_id'],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}
     */
    private static function extractNames(array $data, array $payload): array
    {
        $fn = trim((string) ($data['first_name'] ?? ($payload['first_name'] ?? '')));
        $ln = trim((string) ($data['last_name'] ?? ($payload['last_name'] ?? '')));
        if ($fn !== '' || $ln !== '') {
            return [$fn !== '' ? $fn : 'Form', $ln];
        }
        $full = trim((string) preg_replace('/\s+/', ' ', (string) ($payload['full_name'] ?? '')));
        if ($full === '') {
            return ['Form', 'Contact'];
        }
        $parts = explode(' ', $full, 2);

        return [$parts[0], isset($parts[1]) ? trim($parts[1]) : ''];
    }

    /** @return array<string, mixed> */
    private static function decodeJsonMap(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
