<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Auth;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Application\DTO\WebmailPasswordChangeRequestDto;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailPasswordTransitCipher;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailCircuitBreakerService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailPasswordQueueRepository;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Orchestrates Immediate Local Credential Updates and Dual-Envelope Queued Server Password Changes.
 *
 * Pre-validates current credentials over IMAP before enqueuing, stores zero passwords in
 * `{prefix}mod_queue_records`, and stages an AAD-bound local autologin transition envelope
 * alongside an encrypted 15-minute outbox command for the Panel Control Plane.
 */
final readonly class WebmailPasswordChangeService
{
    public const string JOB_TYPE = 'webmail_password_change';
    public const string OUTBOX_MODULE_REQUEST = 'webmail_password_change_request';
    private const int MIN_PASSWORD_LENGTH = 8;

    private string $tablePrefix;
    private AppTier $activeTier;
    private WebmailPasswordTransitCipher $transitCipher;
    private WebmailCircuitBreakerService $circuitBreaker;
    private SqlWebmailPasswordQueueRepository $queueRepository;

    public function __construct(
        private PDO $pdo,
        private WebmailAuthService $authService,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        ?string $tablePrefix = null,
        ?WebmailPasswordTransitCipher $transitCipher = null,
        ?WebmailCircuitBreakerService $circuitBreaker = null,
        ?SqlWebmailPasswordQueueRepository $queueRepository = null,
    ) {
        $resolvedTier = $tablePrefix !== null
            ? (AppTier::tryFromPrefix($tablePrefix) ?? AppTier::from('workspace'))
            : (new TierPrefixResolver(AppTier::from('workspace'), $this->pdo))->resolveTier();
        $this->activeTier = $resolvedTier;
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix ?? $resolvedTier->prefix());
        $this->transitCipher = $transitCipher ?? new WebmailPasswordTransitCipher();
        $this->circuitBreaker = $circuitBreaker ?? new WebmailCircuitBreakerService();
        $this->queueRepository = $queueRepository ?? new SqlWebmailPasswordQueueRepository($this->pdo);
    }

    /**
     * Executes immediate local reauthentication or enqueues a remote mail-server password change.
     *
     * @return array{
     *     status: 'updated_immediately'|'queued',
     *     message: string,
     *     queue_job_id?: int,
     *     request_uuid?: string
     * }
     */
    public function execute(
        int $mailboxId,
        int $userId,
        WebmailPasswordChangeRequestDto $dto,
    ): array {
        if ($dto->mode === WebmailPasswordChangeRequestDto::MODE_LOCAL_REAUTH) {
            $targetPwd = $dto->resolvedNewPassword();
            if ($targetPwd === '') {
                throw new InvalidArgumentException('New mailbox password is required.');
            }
            $this->authService->reauthenticateMailbox($mailboxId, $userId, $targetPwd, $dto->rememberCredentials);
            $this->circuitBreaker->recordSuccess($mailboxId);

            return [
                'status'  => 'updated_immediately',
                'message' => 'Saved mailbox password has been verified and updated.',
            ];
        }

        return $this->enqueueRemotePasswordChange($mailboxId, $userId, $dto);
    }

    /**
     * Returns any active password change queue job for the given mailbox.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveQueueTaskForMailbox(int $mailboxId, int $userId): ?array
    {
        if ($mailboxId <= 0 || $userId <= 0) {
            return null;
        }
        $rows = $this->queueRepository->fetchActivePasswordQueueRows($this->tablePrefix, self::JOB_TYPE, $userId);
        foreach ($rows as $row) {
            $decoded = json_decode((string) ($row['payload'] ?? '{}'), true);
            if (is_array($decoded) && (int) ($decoded['mailbox_id'] ?? 0) === $mailboxId) {
                return [
                    'id'           => (int) ($row['id'] ?? 0),
                    'label'        => (string) ($row['label'] ?? ''),
                    'status'       => (string) ($row['status'] ?? 'queued_control_plane'),
                    'request_uuid' => (string) ($decoded['request_uuid'] ?? ''),
                    'created_at'   => (string) ($row['created_at'] ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * @return array{status: 'queued', message: string, queue_job_id: int, request_uuid: string}
     */
    private function enqueueRemotePasswordChange(
        int $mailboxId,
        int $userId,
        WebmailPasswordChangeRequestDto $dto,
    ): array {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $server = $this->assertRemoteChangeEligible($mailbox, $userId);

        [$currentPassword, $newPassword] = $this->resolveAndVerifyPasswords($mailbox, $server, $dto);
        $requestUuid = $this->generateUuidV4();
        $expiresAtUnix = time() + WebmailPasswordTransitCipher::DEFAULT_TTL_SECONDS;
        $queueJobId = $this->persistQueuedEnvelopeAtomically(
            $mailbox,
            $server->id,
            $userId,
            $dto,
            $requestUuid,
            $expiresAtUnix,
            ['current_password' => $currentPassword, 'new_password' => $newPassword]
        );

        return [
            'status'       => 'queued',
            'queue_job_id' => $queueJobId,
            'request_uuid' => $requestUuid,
            'message'      => 'Password change task has been queued. Your mailbox remains active until completion, '
                . 'and you will receive a system notification once the new password is active.',
        ];
    }

    /**
     * @param array{current_password: string, new_password: string} $secrets
     */
    private function persistQueuedEnvelopeAtomically(
        UserMailbox $mailbox,
        int $serverId,
        int $userId,
        WebmailPasswordChangeRequestDto $dto,
        string $requestUuid,
        int $expiresAtUnix,
        array $secrets,
    ): int {
        $autoRotated = $dto->mode === WebmailPasswordChangeRequestDto::MODE_AUTO_ROTATE;
        $shouldRemember = $autoRotated || $dto->rememberCredentials;
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $locked = $this->queueRepository->fetchMailboxPendingRow($this->tablePrefix, $mailbox->id, true);
            $pendingUuid = trim((string) ($locked['pending_password_request_uuid'] ?? ''));
            $pendingExp = trim((string) ($locked['pending_password_expires_at'] ?? ''));
            if ($pendingUuid !== '' && $pendingExp !== '' && (int) strtotime($pendingExp) > time()) {
                throw new WebmailException('A password change task is already queued for this mailbox.');
            }

            $encryptedPending = $shouldRemember
                ? MailboxSecretCipher::encrypt(
                    $this->encryption,
                    $secrets['new_password'],
                    $this->tablePrefix,
                    $mailbox->id,
                    'pending_rotation:' . $requestUuid
                )
                : null;
            $this->queueRepository->stagePendingMailboxEnvelope(
                $this->tablePrefix,
                $mailbox->id,
                $encryptedPending,
                $requestUuid,
                $expiresAtUnix
            );

            $payloadJson = (string) json_encode([
                'mailbox_id'   => $mailbox->id,
                'email'        => $mailbox->email,
                'request_uuid' => $requestUuid,
                'auto_rotated' => $autoRotated,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $queueJobId = $this->queueRepository->insertControlPlaneQueueRecord(
                $this->tablePrefix,
                self::JOB_TYPE,
                sprintf('Mailbox password change: %s', $mailbox->email),
                $payloadJson,
                $userId
            );

            $transitEnvelope = $this->transitCipher->encryptForControlPlane(
                $this->activeTier,
                $mailbox->id,
                $requestUuid,
                $expiresAtUnix,
                $secrets
            );

            (new SqlCoreSyncOutboxRepository($this->pdo, $this->activeTier))->enqueue(
                self::OUTBOX_MODULE_REQUEST,
                $mailbox->id,
                'execute',
                [
                    'request_uuid'    => $requestUuid,
                    'queue_job_id'    => $queueJobId,
                    'mailbox_id'      => $mailbox->id,
                    'mail_server_id'  => $serverId,
                    'owner_user_id'   => $userId,
                    'email'           => $mailbox->email,
                    'username'        => $mailbox->username !== '' ? $mailbox->username : $mailbox->email,
                    'expires_at_unix' => $expiresAtUnix,
                    'secret_envelope' => $transitEnvelope,
                ],
                $requestUuid
            );

            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $queueJobId;
        } catch (WebmailException | PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function assertRemoteChangeEligible(UserMailbox $mailbox, int $userId): MailServer
    {
        if ($mailbox->owner !== $userId) {
            throw new WebmailAuthException('Only the primary mailbox owner can change the mail server password.');
        }
        if ($mailbox->isOAuth2()) {
            throw new WebmailException('OAuth 2.0 (XOAUTH2) mailboxes manage credentials at the identity provider.');
        }
        $server = $this->authService->findMailServerById($mailbox->mailServerId);
        if ($server === null || !$server->passwordChangeEnabled) {
            throw new WebmailException('Remote password change is not enabled for this mail server.');
        }
        if ($mailbox->pendingPasswordRequestUuid !== null && $mailbox->pendingPasswordExpiresAt !== null) {
            $expTs = strtotime($mailbox->pendingPasswordExpiresAt);
            if ($expTs !== false && $expTs > time()) {
                throw new WebmailException('A password change task is already queued for this mailbox.');
            }
        }

        return $server;
    }

    /** @return array{0: string, 1: string} */
    private function resolveAndVerifyPasswords(
        UserMailbox $mailbox,
        MailServer $server,
        WebmailPasswordChangeRequestDto $dto,
    ): array {
        if ($dto->mode === WebmailPasswordChangeRequestDto::MODE_AUTO_ROTATE) {
            if (!$mailbox->hasAutoLogin()) {
                throw new InvalidArgumentException('Current password is not stored; enter your current password.');
            }
            $currentPwd = MailboxSecretCipher::decrypt(
                $this->encryption,
                $mailbox->password,
                $this->tablePrefix,
                $mailbox->id
            );
            $newPwd = $this->generateStrongMachinePassword();
        } else {
            $currentPwd = $dto->currentPassword;
            $newPwd = $dto->resolvedNewPassword();
            $this->assertValidManualPasswordInput($currentPwd, $newPwd, $dto->newPasswordConfirm);
        }

        $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
        $probe = new UserMailbox(
            id: $mailbox->id,
            name: $mailbox->name,
            email: $mailbox->email,
            fromName: $mailbox->fromName,
            mailServerId: $mailbox->mailServerId,
            username: $mailbox->username,
            password: $currentPwd
        );
        $driver->connect($probe, $server);
        $driver->disconnect();

        return [$currentPwd, $newPwd];
    }

    private function assertValidManualPasswordInput(string $currentPwd, string $newPwd, string $confirmPwd): void
    {
        if ($currentPwd === '' || $newPwd === '') {
            throw new InvalidArgumentException('Current password and new password are required.');
        }
        if (!hash_equals($newPwd, $confirmPwd)) {
            throw new InvalidArgumentException('New password confirmation does not match.');
        }
        if (mb_strlen($newPwd) < self::MIN_PASSWORD_LENGTH) {
            throw new InvalidArgumentException('New password must be at least 8 characters long.');
        }
        if (hash_equals($currentPwd, $newPwd)) {
            throw new InvalidArgumentException('New password must differ from the current password.');
        }
    }

    private function generateStrongMachinePassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*()-_=+';
        $max = strlen($alphabet) - 1;
        $chars = [];
        for ($i = 0; $i < 32; ++$i) {
            $chars[] = $alphabet[random_int(0, $max)];
        }

        return implode('', $chars);
    }

    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
