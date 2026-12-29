<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMimePartDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailProtocolException;

/**
 * Base protocol driver providing shared connection state management and folder helpers.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol
 */
abstract class AbstractMailProtocolDriver implements MailProtocolDriverInterface
{
    protected bool $connected = false;
    protected ?UserMailbox $mailbox = null;

    /** {@inheritdoc} */
    public function connect(UserMailbox $mailbox, ?MailServer $server = null): void
    {
        throw new WebmailProtocolException('Protocol not yet implemented.');
    }

    /** {@inheritdoc} */
    public function ping(): bool
    {
        return $this->connected && $this->mailbox !== null;
    }

    /** {@inheritdoc} */
    public function disconnect(): void
    {
        $this->connected = false;
        $this->mailbox   = null;
    }

    /** {@inheritdoc} */
    public function getFolderStatus(string $folderPath): MailFolderStatusDto
    {
        return new MailFolderStatusDto($folderPath);
    }

    /** {@inheritdoc} */
    public function createFolder(string $folderName, ?string $parentFolder = null): MailFolderDto
    {
        return new MailFolderDto(id: strtolower($folderName), name: $folderName, path: $folderName);
    }

    /** {@inheritdoc} */
    public function renameFolder(string $oldPath, string $newPath): void
    {
        // No-op by default for lightweight API drivers
    }

    /** {@inheritdoc} */
    public function deleteFolder(string $folderPath): void
    {
        // No-op by default for lightweight API drivers
    }

    /** {@inheritdoc} */
    public function fetchMessages(
        string $folderPath,
        MailSearchCriteriaDto $criteria,
        int $page,
        int $perPage
    ): array {
        return ['messages' => [], 'total' => 0];
    }

    /** {@inheritdoc} */
    public function getMimePartStream(string $folderPath, string $messageUid, string $partId): MailMimePartDto
    {
        return new MailMimePartDto($partId, 'application/octet-stream', '', 0);
    }

    /** {@inheritdoc} */
    public function getRawMessageSource(string $folderPath, string $messageUid): string
    {
        return '';
    }

    /** {@inheritdoc} */
    public function setFlags(string $folderPath, array $messageUids, array $flags, bool $add = true): void
    {
        // No-op by default for lightweight API drivers
    }

    /** {@inheritdoc} */
    public function moveMessages(string $sourceFolder, string $targetFolder, array $messageUids): void
    {
        // No-op by default for lightweight API drivers
    }

    /** {@inheritdoc} */
    public function copyMessages(string $sourceFolder, string $targetFolder, array $messageUids): void
    {
        // No-op by default for lightweight API drivers
    }

    /** {@inheritdoc} */
    public function deleteMessages(string $folderPath, array $messageUids, bool $expunge = true): void
    {
        // No-op by default for lightweight API drivers
    }

    /** {@inheritdoc} */
    public function saveDraft(MailOutgoingMessageDto $message, ?string $existingDraftUid = null): string
    {
        return (string) time();
    }

    /** {@inheritdoc} */
    public function getQuota(): ?array
    {
        return null;
    }

    /** {@inheritdoc} */
    public function appendRawMessage(string $folderPath, string $rawPayload, array $flags = []): string
    {
        return (string) time();
    }

    /**
     * Resets connection state on instance clone.
     */
    public function __clone(): void
    {
        $this->disconnect();
    }
}
