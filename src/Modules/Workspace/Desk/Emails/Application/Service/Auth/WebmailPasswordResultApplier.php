<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Auth;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Application\Service\UserTaskNotificationBridgeService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailCircuitBreakerService;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailPasswordQueueRepository;
use Exception;
use PDO;

/**
 * Applies inbound Control-Plane password change results (`webmail_password_change_result`) on workload tiers.
 *
 * Atomically promotes the local AAD-bound `pending_password_encrypted` buffer into `password` and
 * `smtp_password` for seamless autologin, scrubs all transient `pending_password_*` columns to `NULL`,
 * updates the user's queue task record (`#20 automation_queue`), and emits a private Bell notification.
 */
final readonly class WebmailPasswordResultApplier
{
    public const string INBOX_MODULE_RESULT = 'webmail_password_change_result';

    private EncryptionServiceInterface $encryption;
    private WebmailCircuitBreakerService $circuitBreaker;
    private SqlWebmailPasswordQueueRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?EncryptionServiceInterface $encryption = null,
        ?WebmailCircuitBreakerService $circuitBreaker = null,
        ?SqlWebmailPasswordQueueRepository $repository = null,
    ) {
        $this->encryption = $encryption ?? AesGcmEncryptionService::fromEnvironment();
        $this->circuitBreaker = $circuitBreaker ?? new WebmailCircuitBreakerService();
        $this->repository = $repository ?? new SqlWebmailPasswordQueueRepository($this->pdo);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function applyResult(AppTier $tier, array $payload): int
    {
        $mailboxId = (int) ($payload['mailbox_id'] ?? 0);
        $queueJobId = (int) ($payload['queue_job_id'] ?? 0);
        $requestUuid = trim((string) ($payload['request_uuid'] ?? ''));
        $succeeded = strtolower(trim((string) ($payload['status'] ?? 'failed'))) === 'completed';
        $errorMsg = trim((string) ($payload['error_message'] ?? 'Remote mail server rejected password change.'));

        $prefix = SqlIdentifierValidator::assertIdentifier($tier->prefix());
        if ($mailboxId <= 0 || $requestUuid === '') {
            return 0;
        }

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $appliedId = $this->applyResultUnderLock(
                $tier,
                $prefix,
                $mailboxId,
                $queueJobId,
                $requestUuid,
                $succeeded,
                $errorMsg
            );
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $appliedId;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function applyResultUnderLock(
        AppTier $tier,
        string $prefix,
        int $mailboxId,
        int $queueJobId,
        string $requestUuid,
        bool $succeeded,
        string $errorMsg,
    ): int {
        $mboxRow = $this->repository->fetchMailboxPendingRow($prefix, $mailboxId, true);
        $storedUuid = is_array($mboxRow) ? trim((string) ($mboxRow['pending_password_request_uuid'] ?? '')) : '';
        if ($mboxRow === null || $storedUuid === '' || !hash_equals($storedUuid, $requestUuid)) {
            return 0;
        }

        if ($succeeded) {
            $this->promotePendingPasswordToAutologin($prefix, $mailboxId, $requestUuid, $mboxRow);
            $this->circuitBreaker->recordSuccess($mailboxId);
        } else {
            $this->repository->scrubPendingPasswordColumns($prefix, $mailboxId);
        }

        $ownerId = (int) ($mboxRow['owner'] ?? 0);
        $email = (string) ($mboxRow['email'] ?? ('#' . $mailboxId));
        $this->repository->finalizeQueueRecord($prefix, $queueJobId, $email, $succeeded, $errorMsg);
        $this->emitBellNotification($tier, $ownerId, $email, $succeeded, $errorMsg);

        return $mailboxId;
    }

    /** @param array<string, mixed> $mboxRow */
    private function promotePendingPasswordToAutologin(
        string $prefix,
        int $mailboxId,
        string $requestUuid,
        array $mboxRow,
    ): void {
        $pendingCipher = (string) ($mboxRow['pending_password_encrypted'] ?? '');
        $newAutologinCipher = '';
        if ($pendingCipher !== '') {
            $plainNew = MailboxSecretCipher::decrypt(
                $this->encryption,
                $pendingCipher,
                $prefix,
                $mailboxId,
                'pending_rotation:' . $requestUuid
            );
            $newAutologinCipher = MailboxSecretCipher::encrypt(
                $this->encryption,
                $plainNew,
                $prefix,
                $mailboxId
            );
        }

        $this->repository->promoteAutologinAndScrubPending($prefix, $mailboxId, $newAutologinCipher);
    }

    private function emitBellNotification(
        AppTier $tier,
        int $ownerId,
        string $email,
        bool $succeeded,
        string $errorMsg,
    ): void {
        $bridge = new UserTaskNotificationBridgeService($this->pdo, $tier);
        $title = $succeeded
            ? sprintf('Mailbox password changed: %s', $email)
            : sprintf('Mailbox password change failed: %s', $email);
        $body = $succeeded
            ? sprintf(
                'The password for %s has been changed on the mail server and autologin credentials are updated.',
                $email
            )
            : sprintf('The queued password change for %s could not be completed: %s', $email, $errorMsg);

        $bridge->notifyTaskOutcome($ownerId, $title, $body, $succeeded, '/mail');
    }
}
