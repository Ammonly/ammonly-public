<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Infrastructure\Protocol\Imap;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Mail\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Mail\Application\Service\MimeDecoderService;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Mail\Domain\Exception\WebmailProtocolException;
use App\Modules\Mail\Domain\Model\MailFolderDto;
use App\Modules\Mail\Domain\Model\MailFolderStatusDto;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
use App\Modules\Mail\Domain\Model\MailMessageSummaryDto;
use App\Modules\Mail\Domain\Model\MailMimePartDto;
use App\Modules\Mail\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Mail\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Mail\Domain\Model\MailSendResultDto;
use App\Modules\Mail\Domain\Model\MailServer;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapBodyStructureNavigator;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapFolderManager;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapMessageMutationHandler;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapMimeParser;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapResponseParser;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapSearchResolver;
use App\Modules\Mail\Infrastructure\Protocol\Imap\Client\ImapSocketClient;
use Exception;
use InvalidArgumentException;

/**
 * IMAP Protocol Driver Implementation (RFC 3501 / RFC 6855 / RFC 9051).
 */
final class ImapProtocolDriver implements MailProtocolDriverInterface
{
    private ImapSocketClient $client;
    private ImapFolderManager $folderManager;
    private ImapSearchResolver $searchResolver;
    private ImapMessageMutationHandler $mutationHandler;
    private MailCharsetConverter $charsetConverter;
    private ?UserMailbox $activeMailbox = null;
    private ?string $selectedFolder = null;
    private bool $utf8AcceptEnabled = false;

    public function __construct(
        ?ImapSocketClient $client = null,
        private readonly ?ImapResponseParser $responseParser = null,
        private readonly ?ImapMimeParser $mimeParser = null,
        ?ImapFolderManager $folderManager = null,
        ?ImapSearchResolver $searchResolver = null,
        ?ImapMessageMutationHandler $mutationHandler = null
    ) {
        $this->client = $client ?? new ImapSocketClient();
        $this->folderManager = $folderManager ?? new ImapFolderManager();
        $this->searchResolver = $searchResolver ?? new ImapSearchResolver();
        $this->mutationHandler = $mutationHandler ?? new ImapMessageMutationHandler();
        $this->charsetConverter = new MailCharsetConverter();
    }

    public function __clone(): void
    {
        $this->client = clone $this->client;
        $this->activeMailbox = null;
        $this->selectedFolder = null;
        $this->utf8AcceptEnabled = false;
    }

    public function connect(UserMailbox $mailbox, ?MailServer $server = null): void
    {
        $this->activeMailbox = $mailbox;
        $this->utf8AcceptEnabled = false;
        $host = $server !== null ? $server->imapHost : 'localhost';
        $port = $server !== null ? $server->imapPort : 993;
        $enc  = $server !== null ? $server->imapEncryption : 'ssl';
        $selfSigned = $server !== null ? $server->allowSelfSigned : false;

        if ($server !== null && $server->requireTls && strtolower(trim($enc)) === 'none') {
            throw new WebmailProtocolException('Mail server requires TLS encryption for IMAP connections.');
        }

        $this->client->connect($host, $port, $enc, $selfSigned);

        if ($mailbox->isOAuth2()) {
            $this->client->authenticateOAuth2($mailbox->username, $mailbox->password);
        } else {
            $loginUser = addcslashes($mailbox->username, '"\\');
            $loginPass = addcslashes($mailbox->password, '"\\');
            $this->client->executeCommand(sprintf('LOGIN "%s" "%s"', $loginUser, $loginPass));
        }

        if ($this->client->hasCapability('ENABLE') && $this->client->hasCapability('UTF8=ACCEPT')) {
            try {
                $this->client->executeCommand('ENABLE UTF8=ACCEPT');
                $this->utf8AcceptEnabled = true;
            } catch (Exception) {
                $this->utf8AcceptEnabled = false;
            }
        }
    }

    public function ping(): bool
    {
        try {
            $this->client->executeCommand('NOOP');
            return true;
        } catch (Exception $e) {
            error_log('[ImapProtocolDriver] Ping failed: ' . $e->getMessage());
            return false;
        }
    }

    public function disconnect(): void
    {
        $this->client->disconnect();
        $this->activeMailbox = null;
        $this->selectedFolder = null;
        $this->utf8AcceptEnabled = false;
    }

    public function listFolders(): array
    {
        return $this->folderManager->listFolders($this->client, $this->responseParser, $this->utf8AcceptEnabled);
    }

    public function getFolderStatus(string $folderPath): MailFolderStatusDto
    {
        return $this->folderManager->getFolderStatus(
            $this->client, $folderPath, $this->responseParser, $this->utf8AcceptEnabled
        );
    }

    public function createFolder(string $folderName, ?string $parentFolder = null): MailFolderDto
    {
        return $this->folderManager->createFolder(
            $this->client, $folderName, $parentFolder, $this->utf8AcceptEnabled
        );
    }

    public function renameFolder(string $oldPath, string $newPath): void
    {
        $this->folderManager->renameFolder($this->client, $oldPath, $newPath, $this->utf8AcceptEnabled);
    }

    public function deleteFolder(string $folderPath): void
    {
        $this->folderManager->deleteFolder($this->client, $folderPath, $this->utf8AcceptEnabled);
    }

    public function fetchMessages(
        string $folderPath,
        MailSearchCriteriaDto $criteria,
        int $page,
        int $perPage
    ): array {
        $this->selectFolder($folderPath);
        [$searchLines, $usedServerSort] = $this->executeUidQuery($criteria);
        $uids = $this->searchResolver->sanitizeUids(
            $this->searchResolver->resolveSearchUids($searchLines, $criteria->sortDirection)
        );

        $total = count($uids);
        if ($total === 0) {
            return ['messages' => [], 'total' => 0];
        }

        $pageUids = array_slice($uids, max(0, ($page - 1) * $perPage), $perPage);
        if ($pageUids === []) {
            return ['messages' => [], 'total' => $total];
        }

        $fetchCmd = sprintf(
            'UID FETCH %s (UID RFC822.SIZE FLAGS INTERNALDATE ENVELOPE BODYSTRUCTURE)',
            implode(',', $pageUids)
        );
        $fetchLines = $this->client->executeCommand($fetchCmd);
        $messages = $this->searchResolver->parseFetchBlocks(
            $fetchLines,
            $folderPath,
            $pageUids,
            $this->responseParser
        );
        if (!$usedServerSort && strtolower(trim($criteria->sortField)) !== 'date') {
            $messages = $this->searchResolver->sortMessages(
                $messages,
                $criteria->sortField,
                $criteria->sortDirection
            );
        }

        return ['messages' => $messages, 'total' => $total];
    }

    /** @return array{0: array<string>, 1: bool} */
    private function executeUidQuery(MailSearchCriteriaDto $criteria): array
    {
        if (strtolower($criteria->listMode) === 'threads') {
            $alg = $this->resolveThreadCapability();
            if ($alg !== null) {
                try {
                    $segs = $this->searchResolver->buildThreadSegments($criteria, $alg, $this->utf8AcceptEnabled);
                    return [$this->runQuerySegments($segs), true];
                } catch (Exception $e) {
                    error_log('[ImapProtocolDriver] THREAD fallback: ' . $e->getMessage());
                }
            }
        }
        if ($this->client->hasCapability('SORT')) {
            try {
                $segs = $this->searchResolver->buildSortSegments($criteria, $this->utf8AcceptEnabled);
                return [$this->runQuerySegments($segs), true];
            } catch (Exception $e) {
                error_log('[ImapProtocolDriver] SORT fallback: ' . $e->getMessage());
            }
        }

        $segs = $this->searchResolver->buildSearchSegments($criteria, $this->utf8AcceptEnabled);

        return [$this->runQuerySegments($segs), false];
    }

    /**
     * @param list<string> $segments
     * @return array<string>
     */
    private function runQuerySegments(array $segments): array
    {
        return count($segments) === 1
            ? $this->client->executeCommand($segments[0])
            : $this->client->executeSynchronizedCommand($segments);
    }

    private function resolveThreadCapability(): ?string
    {
        if ($this->client->hasCapability('THREAD=REFS')) {
            return 'REFS';
        }

        return $this->client->hasCapability('THREAD=REFERENCES') ? 'REFERENCES' : null;
    }

    /** {@inheritdoc} */
    public function getMessageDetail(
        string $folderPath,
        string $messageUid,
        bool $markAsSeen = true,
        ?string $charsetOverride = null
    ): MailMessageDetailDto {
        $this->assertValidUid($messageUid);
        $this->selectFolder($folderPath);

        if ($markAsSeen) {
            $this->setFlags($folderPath, [$messageUid], ['\\Seen'], true);
        }

        $decoder = new MimeDecoderService();
        $parser = $this->responseParser ?? new ImapResponseParser($decoder);
        $fetchBlock = '';
        $summary = null;
        try {
            $fetchCmd = sprintf(
                'UID FETCH %s (UID RFC822.SIZE FLAGS INTERNALDATE ENVELOPE BODYSTRUCTURE)',
                $messageUid
            );
            $fetchLines = $this->client->executeCommand($fetchCmd);
            $fetchBlock = implode("\n", $fetchLines);
            $summary = $parser->parseFetchSummary($folderPath, $fetchBlock);
        } catch (Exception $e) {
            error_log('[ImapProtocolDriver] ENVELOPE fetch fallback: ' . $e->getMessage());
        }

        $summary ??= new MailMessageSummaryDto($messageUid, null, '(No Subject)', '', '', folder: $folderPath);
        $navigator = new ImapBodyStructureNavigator($decoder);
        $leaves = $fetchBlock !== '' ? $navigator->parseLeafPartsFromFetchBlock($fetchBlock) : [];
        if ($navigator->shouldUseSelectiveFetch($summary->size, $leaves, $fetchBlock)) {
            $selLines = $this->client->executeCommand($navigator->buildSelectiveFetchCommand($messageUid, $leaves));
            return $navigator->assembleSelectiveDetail($selLines, $leaves, $summary, $charsetOverride);
        }

        $rawSource = $this->getRawMessageSource($folderPath, $messageUid);
        $mimeParser = $this->mimeParser ?? new ImapMimeParser($decoder);

        return $mimeParser->parseMessage($rawSource, $summary, $charsetOverride);
    }

    public function getMimePartStream(string $folderPath, string $messageUid, string $partId): MailMimePartDto
    {
        $this->assertValidUid($messageUid);
        $this->assertValidPartId($partId);
        $this->selectFolder($folderPath);
        $fetchSpec = preg_match('/\.(HEADER|TEXT|MIME)$/i', $partId) === 1
            ? sprintf('UID FETCH %s (BODY.PEEK[%s])', $messageUid, $partId)
            : sprintf('UID FETCH %s (BODY.PEEK[%s.MIME] BODY.PEEK[%s])', $messageUid, $partId, $partId);

        return $this->searchResolver->parseMimePartFetchLines($this->client->executeCommand($fetchSpec), $partId);
    }

    public function getRawMessageSource(string $folderPath, string $messageUid): string
    {
        $this->assertValidUid($messageUid);
        $this->selectFolder($folderPath);
        $lines = $this->client->executeCommand(sprintf('UID FETCH %s (BODY.PEEK[])', $messageUid));
        return $this->searchResolver->cleanRawMessageLines($lines);
    }

    public function setFlags(string $folderPath, array $messageUids, array $flags, bool $add = true): void
    {
        $this->selectFolder($folderPath);
        $this->mutationHandler->setFlags($this->client, $this->searchResolver, $messageUids, $flags, $add);
    }

    public function moveMessages(string $sourceFolder, string $targetFolder, array $messageUids): void
    {
        $this->selectFolder($sourceFolder);
        $wireTarget = $this->charsetConverter->encodeImapPathForWire($targetFolder, $this->utf8AcceptEnabled);
        $this->mutationHandler->moveMessages(
            $this->client, $this->searchResolver, $sourceFolder, $wireTarget, $messageUids
        );
    }

    public function copyMessages(string $sourceFolder, string $targetFolder, array $messageUids): void
    {
        $this->selectFolder($sourceFolder);
        $wireTarget = $this->charsetConverter->encodeImapPathForWire($targetFolder, $this->utf8AcceptEnabled);
        $this->mutationHandler->copyMessages($this->client, $this->searchResolver, $wireTarget, $messageUids);
    }

    public function deleteMessages(string $folderPath, array $messageUids, bool $expunge = true): void
    {
        $this->selectFolder($folderPath);
        $this->mutationHandler->deleteMessages($this->client, $this->searchResolver, $messageUids, $expunge);
    }

    public function saveDraft(MailOutgoingMessageDto $message, ?string $existingDraftUid = null): string
    {
        return $this->mutationHandler->saveDraft(
            $this->client,
            $this->activeMailbox,
            $message,
            $existingDraftUid,
            fn(string $folder, array $uids) => $this->deleteMessages($folder, $uids, true)
        );
    }

    public function sendMessage(MailOutgoingMessageDto $message): MailSendResultDto
    {
        return $this->mutationHandler->recordSentMessage($this->client, $this->activeMailbox, $message);
    }

    public function getQuota(): ?array
    {
        return $this->mutationHandler->getQuota($this->client);
    }

    public function appendRawMessage(string $folderPath, string $rawPayload, array $flags = []): string
    {
        $wireFolder = $this->charsetConverter->encodeImapPathForWire($folderPath, $this->utf8AcceptEnabled);
        return $this->mutationHandler->appendRawMessage($this->client, $wireFolder, $rawPayload, $flags);
    }

    public function expungeFolder(string $folderPath): void
    {
        $this->selectFolder($folderPath);
        $this->client->executeCommand('EXPUNGE');
    }

    private function selectFolder(string $folderPath): void
    {
        if ($this->selectedFolder !== $folderPath) {
            $wireFolder = $this->charsetConverter->encodeImapPathForWire($folderPath, $this->utf8AcceptEnabled);
            $this->client->executeCommand(sprintf('SELECT "%s"', addcslashes($wireFolder, '"\\')));
            $this->selectedFolder = $folderPath;
        }
    }

    private function assertValidUid(string $uid): void
    {
        if (!ctype_digit($uid) || (int) $uid <= 0) {
            throw new InvalidArgumentException('Invalid IMAP message UID.');
        }
    }

    private function assertValidPartId(string $partId): void
    {
        if (preg_match('/^\d+(\.\d+)*(\.(HEADER|TEXT|MIME))?$/i', $partId) !== 1) {
            throw new InvalidArgumentException('Invalid IMAP MIME part identifier.');
        }
    }
}
