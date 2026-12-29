<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailProtocolException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\{MailFolderDto, MailFolderStatusDto, MailMessageDetailDto};
use App\Modules\Workspace\Desk\Emails\Domain\Model\{MailMessageSummaryDto, MailMimePartDto, MailOutgoingMessageDto};
use App\Modules\Workspace\Desk\Emails\Domain\Model\{MailSearchCriteriaDto, MailSendResultDto, MailServer, UserMailbox};
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client\ImapBodyStructureNavigator;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client\ImapFolderManager;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client\{ImapMessageMutationHandler, ImapMimeParser};
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client\{ImapResponseParser, ImapSearchResolver};
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client\ImapSocketClient;
use Exception;
use InvalidArgumentException;

/**
 * IMAP Protocol Driver Implementation (RFC 3501 / RFC 4959 / RFC 6855 / RFC 9051).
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
    private ?int $selectedFolderExists = null;
    private ?MailFolderStatusDto $selectedFolderStatus = null;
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
        $this->resetSelectionState();
    }

    public function connect(UserMailbox $mailbox, ?MailServer $server = null): void
    {
        $this->resetSelectionState();
        $this->activeMailbox = $mailbox;
        $host = $server !== null ? $server->imapHost : 'localhost';
        $port = $server !== null ? $server->imapPort : 993;
        $enc  = $server !== null ? $server->imapEncryption : 'ssl';
        $selfSigned = $server !== null ? $server->allowSelfSigned : false;

        if ($server !== null && $server->requireTls && strtolower(trim($enc)) === 'none') {
            throw new WebmailProtocolException('Mail server requires TLS encryption for IMAP connections.');
        }

        $this->client->connect($host, $port, $enc, $selfSigned);
        $this->authenticateMailbox($mailbox);

        if ($this->client->hasCapability('ENABLE') && $this->client->hasCapability('UTF8=ACCEPT')) {
            $this->client->queuePrefaceCommand('ENABLE UTF8=ACCEPT');
            $this->utf8AcceptEnabled = true;
        }
    }

    private function authenticateMailbox(UserMailbox $mailbox): void
    {
        if ($mailbox->isOAuth2()) {
            $this->client->authenticateOAuth2($mailbox->username, $mailbox->password);
            return;
        }
        $canSaslIrPlain = $this->client->hasCapability('SASL-IR')
            && $this->client->hasCapability('AUTH=PLAIN')
            && !str_contains($mailbox->username . $mailbox->password, "\x00");
        if ($canSaslIrPlain) {
            $token = base64_encode("\x00" . $mailbox->username . "\x00" . $mailbox->password);
            $this->client->executeCommand('AUTHENTICATE PLAIN ' . $token);
            return;
        }

        $loginUser = addcslashes($mailbox->username, '"\\');
        $loginPass = addcslashes($mailbox->password, '"\\');
        $this->client->executeCommand(sprintf('LOGIN "%s" "%s"', $loginUser, $loginPass));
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
        $this->resetSelectionState();
    }

    /** Returns folder status metadata captured directly from the most recent `SELECT` response. */
    public function getSelectedFolderStatus(?string $folderPath = null): ?MailFolderStatusDto
    {
        return ($folderPath === null || $this->selectedFolder === $folderPath) ? $this->selectedFolderStatus : null;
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
        return $this->folderManager->createFolder($this->client, $folderName, $parentFolder, $this->utf8AcceptEnabled);
    }

    public function renameFolder(string $oldPath, string $newPath): void
    {
        $this->folderManager->renameFolder($this->client, $oldPath, $newPath, $this->utf8AcceptEnabled);
    }

    public function deleteFolder(string $folderPath): void
    {
        $this->folderManager->deleteFolder($this->client, $folderPath, $this->utf8AcceptEnabled);
    }

    public function fetchMessages(string $folderPath, MailSearchCriteriaDto $criteria, int $page, int $perPage): array
    {
        $this->selectFolder($folderPath);
        if ($this->selectedFolderExists === 0) {
            return ['messages' => [], 'total' => 0];
        }

        [$searchLines, $usedServerSort] = $this->executeUidQuery($criteria);
        $uids = $this->searchResolver->sanitizeUids(
            $this->searchResolver->resolveSearchUids($searchLines, $criteria->sortDirection)
        );
        $total = count($uids);
        $pageUids = $total > 0 ? array_slice($uids, max(0, ($page - 1) * $perPage), $perPage) : [];
        if ($pageUids === []) {
            return ['messages' => [], 'total' => $total];
        }

        $fetchCmd = sprintf(
            'UID FETCH %s (UID RFC822.SIZE FLAGS INTERNALDATE ENVELOPE BODYSTRUCTURE)',
            implode(',', $pageUids)
        );
        $messages = $this->searchResolver->parseFetchBlocks(
            $this->client->executeCommand($fetchCmd), $folderPath, $pageUids, $this->responseParser
        );
        if (!$usedServerSort && strtolower(trim($criteria->sortField)) !== 'date') {
            $messages = $this->searchResolver->sortMessages($messages, $criteria->sortField, $criteria->sortDirection);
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

        return [
            $this->runQuerySegments($this->searchResolver->buildSearchSegments($criteria, $this->utf8AcceptEnabled)),
            false,
        ];
    }

    /** @param list<string> $segments @return array<string> */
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
            $fetchBlock = implode("\n", $this->client->executeCommand($fetchCmd));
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
        return $this->searchResolver->cleanRawMessageLines(
            $this->client->executeCommand(sprintf('UID FETCH %s (BODY.PEEK[])', $messageUid))
        );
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
        if ($this->selectedFolder === $folderPath) {
            return;
        }
        $wireFolder = $this->charsetConverter->encodeImapPathForWire($folderPath, $this->utf8AcceptEnabled);
        $lines = $this->client->executeCommand(sprintf('SELECT "%s"', addcslashes($wireFolder, '"\\')));
        $this->selectedFolder = $folderPath;
        [$this->selectedFolderExists, $this->selectedFolderStatus] = ImapResponseParser::parseSelectSnapshot(
            $folderPath,
            $lines
        );
    }

    private function resetSelectionState(): void
    {
        $this->activeMailbox = null;
        $this->selectedFolder = null;
        $this->selectedFolderExists = null;
        $this->selectedFolderStatus = null;
        $this->utf8AcceptEnabled = false;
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
