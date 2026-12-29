<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use Exception;

/**
 * Service for retrieving storage quota statistics for mailbox accounts.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Folder
 */
final readonly class WebmailFolderQuotaService
{
    public function __construct(
        private MailRepositoryInterface $mailRepo,
        private WebmailAuthService $authService,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
    ) {
    }

    /**
     * Retrieves storage quota statistics for the mailbox.
     *
     * @param int $mailboxId Mailbox ID.
     * @param int $userId    User ID.
     * @return array{
     *     used_kb: int,
     *     limit_kb: int,
     *     percent: float,
     *     used_human: string,
     *     limit_human: string,
     *     supported: bool
     * }
     */
    public function getMailboxQuota(int $mailboxId, int $userId): array
    {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
        $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
        try {
            $plainPass = $this->encryption->decrypt($mailbox->password);
        } catch (EncryptionException) {
            $plainPass = '';
        }

        $activeMailbox = new UserMailbox(
            id: $mailbox->id,
            name: $mailbox->name,
            email: $mailbox->email,
            fromName: $mailbox->fromName,
            mailServerId: $mailbox->mailServerId,
            protocolType: $mailbox->protocolType,
            username: $mailbox->username,
            password: $plainPass,
            folderInbox: $mailbox->folderInbox,
            folderSent: $mailbox->folderSent,
            folderDrafts: $mailbox->folderDrafts,
            folderTrash: $mailbox->folderTrash,
            folderSpam: $mailbox->folderSpam,
            folderArchive: $mailbox->folderArchive,
            signatureHtml: $mailbox->signatureHtml,
            folderOrder: $mailbox->folderOrder
        );

        try {
            $driver->connect($activeMailbox, $server);
            try {
                $quota = $driver->getQuota();
            } finally {
                $driver->disconnect();
            }

            if ($quota !== null) {
                $usedKb = max(0, (int) ($quota['used_kb'] ?? 0));
                $limitKb = max(0, (int) ($quota['limit_kb'] ?? $quota['total_kb'] ?? 0));
                $percent = $this->computeQuotaPercent($quota, $usedKb, $limitKb);
                $supported = $limitKb > 0 || (bool) ($quota['supported'] ?? true);

                return [
                    'used_kb'     => $usedKb,
                    'limit_kb'    => $limitKb,
                    'total_kb'    => $limitKb,
                    'percent'     => min(100.0, max(0.0, $percent)),
                    'used_human'  => (string) (($quota['used_human'] ?? '') ?: $this->formatKb($usedKb)),
                    'limit_human' => $this->resolveLimitHuman($quota, $limitKb),
                    'supported'   => $supported,
                ];
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return [
            'used_kb'     => 0,
            'limit_kb'    => 0,
            'total_kb'    => 0,
            'percent'     => 0.0,
            'used_human'  => '0 KB',
            'limit_human' => 'Unlimited',
            'supported'   => false,
        ];
    }

    private function formatKb(int $kb): string
    {
        if ($kb >= 1048576) {
            return round($kb / 1048576, 2) . ' GB';
        }
        if ($kb >= 1024) {
            return round($kb / 1024, 2) . ' MB';
        }

        return $kb . ' KB';
    }

    /** @param array<string, mixed> $quota */
    private function computeQuotaPercent(array $quota, int $usedKb, int $limitKb): float
    {
        if (isset($quota['percent'])) {
            return round((float) $quota['percent'], 1);
        }

        return $limitKb > 0 ? round(($usedKb / $limitKb) * 100, 1) : 0.0;
    }

    /** @param array<string, mixed> $quota */
    private function resolveLimitHuman(array $quota, int $limitKb): string
    {
        $explicit = trim((string) ($quota['limit_human'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }

        return $limitKb > 0 ? $this->formatKb($limitKb) : 'Unlimited';
    }
}
