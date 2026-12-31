<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Forms\Domain\Service\NewsletterPluginConsentSpecParser;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowNewsletterLifecycleRepository;
use PDO;

/**
 * Executes composable `#65 Workflows` DAG nodes for `#95 Newsletter` consent event processing in CRM:
 * - `action_newsletter_resolve_contact`: finds or creates Contact by email (`fill-empty-only`).
 * - `action_newsletter_evaluate_campaign`: validates active vs closed campaign & prior subscription state.
 * - `action_newsletter_link_campaign_mm`: links `(campaign_id, contact_id)` in `c_rel_campaigns_contacts_records`.
 * - `action_newsletter_finalize_status`: persists final `subscribed`/`confirmed`/`unsubscribed` or `error` state.
 */
final readonly class WorkflowNewsletterLifecycleActionHandler
{
    public const array NODE_TYPES = [
        'action_newsletter_resolve_contact',
        'action_newsletter_evaluate_campaign',
        'action_newsletter_link_campaign_mm',
        'action_newsletter_finalize_status',
    ];

    private SqlWorkflowNewsletterLifecycleRepository $repository;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowNewsletterLifecycleRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlWorkflowNewsletterLifecycleRepository($this->pdo, $tablePrefix);
    }

    /** @param array<string, mixed> $params */
    public function executeNode(
        string $nodeType,
        WorkflowExecutionContext $execContext,
        array $params = [],
    ): WorkflowExecutionContext {
        $rawType = strtolower(trim((string) ($execContext->currentData['form_type'] ?? '')));
        if ($this->pdo === null || ($rawType !== '' && $rawType !== 'newsletter')) {
            return $execContext;
        }
        $nodeId = (string) ($params['_node_id'] ?? $nodeType);

        return match ($nodeType) {
            'action_newsletter_resolve_contact'   => $this->resolveContact($nodeId, $execContext),
            'action_newsletter_evaluate_campaign' => $this->evaluateCampaign($nodeId, $execContext),
            'action_newsletter_link_campaign_mm'  => $this->linkCampaignMm($nodeId, $execContext),
            'action_newsletter_finalize_status'   => $this->finalizeStatus($nodeId, $execContext),
            default                               => $execContext,
        };
    }

    /**
     * Convenience pipeline runner executing the 4 lifecycle steps in deterministic order.
     */
    public function executeFullPipeline(WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        $ctx = $this->resolveContact('1', $execContext);
        $ctx = $this->evaluateCampaign('2', $ctx);
        if ((int) ($ctx->currentData['is_campaign_valid'] ?? 0) === 1) {
            $ctx = $this->linkCampaignMm('3', $ctx);
        }

        return $this->finalizeStatus('4', $ctx);
    }

    private function resolveContact(string $nodeId, WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        $data = $this->hydrateCurrentEventData($execContext);
        $recordId = (int) ($execContext->recordId ?? ($data['id'] ?? 0));
        $existingContactId = (int) ($data['contact_id'] ?? 0);

        $existingContact = $existingContactId > 0
            ? $this->repository->findActiveContactIdentity($existingContactId)
            : null;
        if ($existingContact !== null) {
            return $this->completeExistingContactResolution(
                $nodeId,
                $execContext,
                $data,
                $recordId,
                $existingContactId,
                $existingContact,
            );
        }

        $payload = $this->extractContactPayload($data);
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $data['contact_id'] = null;
            $data['is_contact_valid'] = 0;
            $data['error_reason'] = 'invalid_contact_payload';

            return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
                'contact_id'       => null,
                'is_contact_valid' => 0,
                'error_reason'     => 'invalid_contact_payload',
            ]);
        }

        [$contactId, $mode] = $this->repository->findOrCreateContactByEmail($email, $payload, $data);
        $data['contact_id'] = $contactId;
        $data['is_contact_valid'] = 1;
        if (($data['error_reason'] ?? null) === 'invalid_contact_payload') {
            $data['error_reason'] = null;
        }
        $firstSrc = trim((string) ($data['first_name'] ?? '')) ?: trim((string) ($payload['first_name'] ?? ''));
        $lastSrc = trim((string) ($data['last_name'] ?? '')) ?: trim((string) ($payload['last_name'] ?? ''));
        $first = substr($firstSrc, 0, 64);
        $lastRaw = substr($lastSrc, 0, 64);
        $last = $lastRaw !== '' ? $lastRaw : null;
        $data['email'] = $email;
        $data['first_name'] = $first;
        $data['last_name'] = $last;
        $this->repository->updateNewsletterColumns($recordId, [
            'contact_id' => $contactId,
            'email'      => $email,
            'first_name' => $first,
            'last_name'  => $last,
        ]);

        return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
            'contact_id'       => $contactId,
            'is_contact_valid' => 1,
            'resolution'       => $mode,
        ]);
    }

    /**
     * @param array<string, mixed>                                          $data
     * @param array{email: string, first_name: string, last_name: ?string} $existingContact
     */
    private function completeExistingContactResolution(
        string $nodeId,
        WorkflowExecutionContext $execContext,
        array $data,
        int $recordId,
        int $existingContactId,
        array $existingContact,
    ): WorkflowExecutionContext {
        $data['contact_id'] = $existingContactId;
        $data['is_contact_valid'] = 1;
        $identityPatch = [];
        foreach (['email', 'first_name', 'last_name'] as $field) {
            $fallback = $existingContact[$field] ?? null;
            if (trim((string) ($data[$field] ?? '')) === '' && $fallback !== null && $fallback !== '') {
                $data[$field] = $fallback;
                $identityPatch[$field] = $fallback;
            }
        }
        if ($identityPatch !== []) {
            $this->repository->updateNewsletterColumns($recordId, $identityPatch);
        }

        return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
            'contact_id'       => $existingContactId,
            'is_contact_valid' => 1,
            'resolution'       => 'existing_id',
        ]);
    }

    private function evaluateCampaign(string $nodeId, WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        $data = $this->hydrateCurrentEventData($execContext);
        $recordId = (int) ($execContext->recordId ?? ($data['id'] ?? 0));
        $contactId = (int) ($data['contact_id'] ?? 0);

        if ((int) ($data['is_contact_valid'] ?? ($contactId > 0 ? 1 : 0)) !== 1 || $contactId <= 0) {
            $data['is_campaign_valid'] = 0;
            $data['resolved_campaign_id'] = null;
            $data['error_reason'] = 'invalid_contact_payload';

            return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
                'is_campaign_valid' => 0,
                'error_reason'      => 'invalid_contact_payload',
            ]);
        }

        $action = $this->resolveRequestedAction($data);
        $data['requested_action'] = $action;
        $campaign = $this->repository->findTargetNewsletterCampaign(
            (int) ($data['campaign_id'] ?? 0),
            trim((string) ($data['campaign_public_name'] ?? ''))
        );

        if ($campaign === null) {
            $data['is_campaign_valid'] = 0;
            $data['resolved_campaign_id'] = null;
            $data['error_reason'] = 'campaign_not_found';

            return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
                'is_campaign_valid' => 0,
                'error_reason'      => 'campaign_not_found',
            ]);
        }

        $campId = (int) $campaign['id'];
        $isActive = strtolower(trim((string) ($campaign['campaign_status'] ?? ''))) === 'active';
        $hasPrior = $this->repository->hasPriorValidSubscription($contactId, $campId, $recordId);

        $errorReason = match ($action) {
            'subscribe'   => $isActive ? null : 'campaign_inactive',
            'confirm'     => ($isActive || $hasPrior) ? null : 'campaign_inactive',
            'unsubscribe' => $hasPrior ? null : 'no_prior_subscription',
            default       => 'campaign_inactive',
        };

        $isValid = $errorReason === null ? 1 : 0;
        $pubName = trim((string) ($campaign['public_name'] ?? ''));
        if ($pubName === '') {
            $pubName = trim((string) ($campaign['name'] ?? ''));
        }
        $data['is_campaign_valid'] = $isValid;
        $data['resolved_campaign_id'] = $isValid === 1 ? $campId : null;
        $data['resolved_campaign_public_name'] = $pubName !== '' ? $pubName : null;
        $data['resolved_processing_purpose'] = trim((string) ($campaign['processing_purpose'] ?? ''));
        $data['resolved_consent_text'] = trim((string) ($campaign['consent_text'] ?? ''));
        $data['error_reason'] = $errorReason;

        return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
            'is_campaign_valid'    => $isValid,
            'resolved_campaign_id' => $data['resolved_campaign_id'],
            'error_reason'         => $errorReason,
        ]);
    }

    private function linkCampaignMm(string $nodeId, WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        $data = $execContext->currentData;
        $recordId = (int) ($execContext->recordId ?? ($data['id'] ?? 0));
        $contactId = (int) ($data['contact_id'] ?? 0);
        $campaignId = (int) ($data['resolved_campaign_id'] ?? ($data['campaign_id'] ?? 0));

        if ((int) ($data['is_campaign_valid'] ?? 0) !== 1 || $contactId <= 0 || $campaignId <= 0) {
            return $execContext->withNodeOutput($nodeId, ['linked' => false]);
        }

        $isUnsubscribe = $this->resolveRequestedAction($data) === 'unsubscribe';
        if ($isUnsubscribe) {
            $this->repository->deleteCampaignContactMmLink($campaignId, $contactId);
        } else {
            $this->repository->insertCampaignContactMmLink($campaignId, $contactId);
        }

        $pubName = $data['resolved_campaign_public_name'] ?? ($data['campaign_public_name'] ?? null);
        $data['campaign_id'] = $campaignId;
        if (is_string($pubName) && $pubName !== '') {
            $data['campaign_public_name'] = $pubName;
        }
        $columns = [
            'campaign_id'          => $campaignId,
            'campaign_public_name' => $data['campaign_public_name'] ?? null,
        ] + $this->buildCampaignFallbackConsentPatch($data, !$isUnsubscribe);
        $this->repository->updateNewsletterColumns($recordId, $columns);

        return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
            'linked'      => !$isUnsubscribe,
            'unlinked'    => $isUnsubscribe,
            'campaign_id' => $campaignId,
            'contact_id'  => $contactId,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    private function buildCampaignFallbackConsentPatch(array $data, bool $granted): array
    {
        $existingJson = trim((string) ($data['consents_json'] ?? ''));
        $purpose = trim((string) ($data['resolved_processing_purpose'] ?? ''));
        $clause = trim((string) ($data['resolved_consent_text'] ?? ''));
        if (($existingJson !== '' && $existingJson !== '[]') || ($purpose === '' && $clause === '')) {
            return [];
        }
        $cmpName = trim((string) ($data['campaign_public_name'] ?? 'newsletter'));
        $frozen = NewsletterPluginConsentSpecParser::freezeDecision(
            $cmpName !== '' ? $cmpName : 'newsletter',
            ['processing_purpose' => $purpose, 'consent_text' => $clause],
            $granted,
            gmdate('Y-m-d H:i:s.u'),
        );

        return ['consent_version' => $frozen['version'], 'consents_json' => $frozen['json']];
    }

    private function finalizeStatus(string $nodeId, WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        $data = $execContext->currentData;
        $recordId = (int) ($execContext->recordId ?? ($data['id'] ?? 0));
        $contactValid = (int) ($data['is_contact_valid'] ?? ((int) ($data['contact_id'] ?? 0) > 0 ? 1 : 0)) === 1;
        $campaignValid = (int) ($data['is_campaign_valid'] ?? 0) === 1;
        $action = $this->resolveRequestedAction($data);

        if ($contactValid && $campaignValid) {
            $finalStatus = match ($action) {
                'confirm'     => 'confirmed',
                'unsubscribe' => 'unsubscribed',
                default       => 'subscribed',
            };
            $campaignId = (int) ($data['resolved_campaign_id'] ?? ($data['campaign_id'] ?? 0));
            $data['newsletter_status'] = $finalStatus;
            $data['submission_status'] = $finalStatus;
            $data['error_reason'] = null;
            $data['campaign_id'] = $campaignId > 0 ? $campaignId : null;
            $this->repository->updateNewsletterColumns($recordId, [
                'newsletter_status' => $finalStatus,
                'requested_action'  => $action,
                'error_reason'      => null,
                'campaign_id'       => $data['campaign_id'],
            ]);
        } else {
            $reason = trim((string) ($data['error_reason'] ?? ''));
            $safeReason = $reason !== '' ? $reason : 'campaign_not_found';
            $data['newsletter_status'] = 'error';
            $data['submission_status'] = 'error';
            $data['error_reason'] = $safeReason;
            $data['campaign_id'] = null;
            $this->repository->updateNewsletterColumns($recordId, [
                'newsletter_status' => 'error',
                'requested_action'  => $action,
                'error_reason'      => $safeReason,
                'campaign_id'       => null,
            ]);
        }

        return $execContext->withCurrentData($data)->withNodeOutput($nodeId, [
            'newsletter_status' => $data['newsletter_status'],
            'error_reason'      => $data['error_reason'],
            'campaign_id'       => $data['campaign_id'],
        ]);
    }

    /** @return array<string, mixed> */
    private function hydrateCurrentEventData(WorkflowExecutionContext $execContext): array
    {
        $data = $execContext->currentData;
        $recordId = (int) ($execContext->recordId ?? ($data['id'] ?? 0));
        $row = $recordId > 0 ? $this->repository->fetchEventRow($recordId) : null;

        return is_array($row) ? array_merge($row, $data) : $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    private function extractContactPayload(array $data): array
    {
        $rawJson = $data['raw_contact_payload_json'] ?? null;
        $decoded = (is_string($rawJson) && trim($rawJson) !== '') ? json_decode($rawJson, true) : null;
        $nonEmptyData = array_filter(
            $data,
            static fn(mixed $val): bool => $val !== null && (!is_string($val) || trim($val) !== '')
        );
        $merged = is_array($decoded) ? array_merge($decoded, $nonEmptyData) : $nonEmptyData;
        $out = ['email' => trim((string) ($merged['email'] ?? ''))];
        foreach (SqlWorkflowNewsletterLifecycleRepository::ALLOWED_CONTACT_FILL_COLUMNS as $col) {
            $val = trim((string) ($merged[$col] ?? ''));
            if ($val !== '') {
                $out[$col] = $val;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    private function resolveRequestedAction(array $data): string
    {
        $req = strtolower(trim((string) ($data['requested_action'] ?? '')));
        if (in_array($req, ['subscribe', 'confirm', 'unsubscribe'], true)) {
            return $req;
        }

        $rawSt = strtolower(trim((string) (
            $data['newsletter_status'] ?? ($data['submission_status'] ?? 'subscribed')
        )));

        return match ($rawSt) {
            'confirmed'    => 'confirm',
            'unsubscribed' => 'unsubscribe',
            default        => 'subscribe',
        };
    }
}
