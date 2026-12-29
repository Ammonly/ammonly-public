<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Security\ShareGrantEnvelopeSigner;
use App\Core\Sync\Vault\Application\Service\OnDemandLeaseContextFactory;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Sync\Vault\Domain\Contract\WriteOnlyIntakeRepositoryInterface;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlWriteOnlyIntakeRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsSharedGrantSubmitDto;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Coordinates Stateless Edge Share-Grant Verification, Password Unlocking, Sandboxed File
 * Downloads, and Write-Only Submissions (`quote_sign`, `shared_form`) on an `On-Demand` Tier.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Service
 */
final readonly class CmsSharedGrantAccessService
{
    private ShareGrantEnvelopeSigner $signer;
    private OnDemandLeaseContextFactory $leaseFactory;
    private OnDemandVaultReadService $vaultReadService;
    private PostSyncEvictionService $evictionService;
    private WriteOnlyIntakeRepositoryInterface $intakeRepo;
    private AppTier $tier;

    public function __construct(
        private PDO $pdo,
        ?ShareGrantEnvelopeSigner $signer = null,
        ?OnDemandLeaseContextFactory $leaseFactory = null,
        ?OnDemandVaultReadService $vaultReadService = null,
        ?PostSyncEvictionService $evictionService = null,
        ?WriteOnlyIntakeRepositoryInterface $intakeRepo = null,
        ?AppTier $tier = null,
        private ?string $storageRoot = null,
    ) {
        $this->tier = $tier ?? CmsTierContext::tier();
        $this->signer = $signer ?? new ShareGrantEnvelopeSigner();
        $this->leaseFactory = $leaseFactory ?? new OnDemandLeaseContextFactory($this->pdo);
        $this->vaultReadService = $vaultReadService ?? new OnDemandVaultReadService($this->pdo);
        $this->evictionService = $evictionService ?? new PostSyncEvictionService($this->pdo, null, $this->storageRoot);
        $this->intakeRepo = $intakeRepo ?? new SqlWriteOnlyIntakeRepository($this->pdo, $this->tier);
    }

    /**
     * Inspects a share envelope for `GET /shop/s/{envelope}` with zero outbox cost when invalid/expired.
     *
     * @return array{
     *     mode: string,
     *     claims?: array<string, mixed>,
     *     lease?: ?OnDemandLeaseContext,
     *     resource?: ?array<string, mixed>,
     *     content?: array<string, mixed>
     * }
     */
    public function inspectGrantEnvelope(string $rawEnvelope, ?SessionInterface $session = null): array
    {
        $claims = $this->signer->verifyEnvelope($rawEnvelope);
        if ($claims === null) {
            return ['mode' => 'not_found'];
        }

        $lease = $this->leaseFactory->resolveOrIssueDedicatedLinkLease($this->tier, $claims, $session);
        if ($lease === null || !$lease->isReady()) {
            return [
                'mode'   => $this->resolveNonReadyGrantMode($lease),
                'claims' => $claims,
                'lease'  => $lease,
            ];
        }

        $resource = $this->vaultReadService->fetchSharedResourceForLease($lease);
        $decoded = is_array($resource) ? json_decode((string) ($resource['content_json'] ?? '{}'), true) : null;

        return [
            'mode'     => $resource !== null ? 'ready' : 'denied',
            'claims'   => $claims,
            'lease'    => $lease,
            'resource' => $resource,
            'content'  => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * Issues a password-bearing hydration request for `POST /shop/s/{envelope}/unlock`.
     *
     * @return array{accepted: bool, lease_uuid: ?string}
     */
    public function submitPasswordUnlock(
        string $rawEnvelope,
        string $plainPassword,
        ?SessionInterface $session = null,
    ): array {
        $claims = $this->signer->verifyEnvelope($rawEnvelope);
        if ($claims === null || !$claims['requires_password'] || trim($plainPassword) === '') {
            return ['accepted' => false, 'lease_uuid' => null];
        }

        $lease = $this->leaseFactory->resolveOrIssueDedicatedLinkLease(
            $this->tier,
            $claims,
            $session,
            $plainPassword,
            $this->signer
        );

        return ['accepted' => $lease !== null, 'lease_uuid' => $lease?->leaseUuid];
    }

    /**
     * Persists a `Write-Only` quote decision or shared-form submission and schedules outbox replication.
     */
    public function submitGrantAction(
        string $rawEnvelope,
        CmsSharedGrantSubmitDto $dto,
        ?SessionInterface $session = null,
    ): bool {
        if ($dto->website !== '') {
            return true;
        }
        $state = $this->inspectGrantEnvelope($rawEnvelope, $session);
        $resource = $state['resource'] ?? null;
        $lease = $state['lease'] ?? null;
        if (($state['mode'] ?? '') !== 'ready' || !is_array($resource) || !$lease instanceof OnDemandLeaseContext) {
            return false;
        }

        $dispatched = $this->dispatchValidatedGrantSubmission($dto, $resource, $lease);
        if ($dispatched) {
            $this->evictionService->evictLeaseByUuid($this->tier, $lease->leaseUuid);
        }

        return $dispatched;
    }

    /**
     * Resolves a sandboxed file download for an active `document_access` / `quote_sign` lease.
     *
     * @return array{path: string, filename: string, mime_type: string}|null
     */
    public function resolveDownloadableVaultFile(string $rawEnvelope, ?SessionInterface $session = null): ?array
    {
        $state = $this->inspectGrantEnvelope($rawEnvelope, $session);
        $resource = ($state['mode'] ?? '') === 'ready' ? ($state['resource'] ?? null) : null;
        $rel = is_array($resource) && is_string($resource['vault_relative_path'] ?? null)
            ? trim($resource['vault_relative_path'])
            : '';
        if (!is_array($resource) || $rel === '') {
            return null;
        }

        $root = rtrim($this->storageRoot ?? InstanceConfigPaths::rootDir(), '/\\');
        $vaultBase = $root . '/storage/' . $this->tier->folderName() . '/ephemeral_vault';
        $safeFile = SafeStoragePathResolver::resolve($vaultBase, $rel);
        if ($safeFile === null || !is_file($safeFile)) {
            return null;
        }

        $cleaned = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($safeFile));
        $cleanFilename = (is_string($cleaned) && $cleaned !== '') ? $cleaned : 'document.bin';
        $rawMime = trim((string) ($resource['mime_type'] ?? ''));
        $mime = $rawMime !== '' ? $rawMime : 'application/octet-stream';

        return ['path' => $safeFile, 'filename' => $cleanFilename, 'mime_type' => $mime];
    }

    private function resolveNonReadyGrantMode(?OnDemandLeaseContext $lease): string
    {
        if ($lease === null) {
            return 'password_required';
        }
        if (!$lease->isDenied()) {
            return 'pending';
        }

        return match ($lease->denialReason) {
            'password_locked'  => 'locked',
            'invalid_password' => 'password_invalid',
            default            => 'denied',
        };
    }

    /** @param array<string, mixed> $resource */
    private function dispatchValidatedGrantSubmission(
        CmsSharedGrantSubmitDto $dto,
        array $resource,
        OnDemandLeaseContext $lease,
    ): bool {
        unset($lease);
        $kind = (string) ($resource['grant_kind'] ?? '');
        $selector = (string) ($resource['grant_selector'] ?? '');
        $targetMod = (string) ($resource['source_module'] ?? '');
        $targetId = (int) ($resource['source_record_id'] ?? 0);
        $resId = (int) ($resource['id'] ?? 0);
        $outbox = new SqlCoreSyncOutboxRepository($this->pdo, $this->tier);

        if ($dto->action === 'quote_sign' && $kind === 'quote_sign') {
            $outbox->enqueue('quote_sign_submission', $resId, 'create', [
                'grant_selector' => $selector, 'target_record_id' => $targetId,
                'decision' => $dto->decision, 'signer_name' => trim($dto->signerName),
            ]);

            return true;
        }
        if ($dto->action === 'submit_form' && $kind === 'shared_form') {
            $signer = trim($dto->signerName);
            $this->intakeRepo->insertIntakeRecord('ephemeral_form_submissions', [
                'submission_uuid' => self::generateUuidV4(), 'grant_selector' => $selector,
                'target_module' => $targetMod !== '' ? $targetMod : 'forms', 'target_record_id' => $targetId,
                'submitted_by_name' => $signer !== '' ? $signer : null, 'answers_json' => $dto->answers,
            ]);

            return true;
        }

        return $this->dispatchNewsletterOrInquiryGrantSubmission($dto, $outbox, $kind, $selector, $resId);
    }

    private function dispatchNewsletterOrInquiryGrantSubmission(
        CmsSharedGrantSubmitDto $dto,
        SqlCoreSyncOutboxRepository $outbox,
        string $kind,
        string $selector,
        int $resId,
    ): bool {
        $msg = trim($dto->message);
        $dispatched = true;
        if ($dto->action === 'newsletter_confirm' && $kind === 'newsletter_confirm') {
            $outbox->enqueue('newsletter_confirm_submission', $resId, 'create', ['grant_selector' => $selector]);
        } elseif ($dto->action === 'newsletter_manage' && $kind === 'newsletter_manage') {
            $outbox->enqueue('newsletter_manage_submission', $resId, 'create', [
                'grant_selector'  => $selector,
                'unsubscribe_all' => $dto->unsubscribeAll,
                'keep_campaigns'  => array_values(array_filter(array_map('strval', $dto->campaigns))),
            ]);
        } elseif ($dto->action === 'inquiry_reply' && $kind === 'inquiry_thread' && mb_strlen($msg) >= 2) {
            $outbox->enqueue('inquiry_reply_submission', $resId, 'create', [
                'grant_selector' => $selector,
                'sender_name'    => trim($dto->signerName) ?: 'Customer',
                'message'        => $msg,
            ]);
        } else {
            $dispatched = false;
        }

        return $dispatched;
    }

    private static function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
