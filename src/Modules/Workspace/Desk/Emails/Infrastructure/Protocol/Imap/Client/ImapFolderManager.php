<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use Exception;

/**
 * Enterprise IMAP Mailbox Folder Manager.
 *
 * Handles IMAP folder discovery (with RFC 5819 `LIST-STATUS` single round-trip support),
 * `UTF7-IMAP` / `UTF8=ACCEPT` wire encoding, creation, renaming, deletion, and STATUS queries.
 */
final readonly class ImapFolderManager
{
    private const string STATUS_ITEMS_CONDSTORE = 'MESSAGES UNSEEN UIDNEXT UIDVALIDITY HIGHESTMODSEQ';
    private const string STATUS_ITEMS_BASE = 'MESSAGES UNSEEN UIDNEXT UIDVALIDITY';
    private const string STATUS_CMD_FMT = 'STATUS "%s" (%s)';

    private MailCharsetConverter $charsetConverter;

    public function __construct(?MailCharsetConverter $charsetConverter = null)
    {
        $this->charsetConverter = $charsetConverter ?? new MailCharsetConverter();
    }

    /**
     * Lists mailbox folders with message status counters.
     *
     * @return array<MailFolderDto>
     */
    public function listFolders(
        ImapSocketClient $client,
        ?ImapResponseParser $responseParser = null,
        bool $utf8AcceptEnabled = false
    ): array {
        $parser = $responseParser ?? new ImapResponseParser(new MimeDecoderService());
        if ($client->hasCapability('LIST-STATUS')) {
            try {
                $statusItems = $client->hasCapability('CONDSTORE')
                    ? self::STATUS_ITEMS_CONDSTORE
                    : self::STATUS_ITEMS_BASE;
                $lines = $client->executeCommand(sprintf('LIST "" "*" RETURN (STATUS (%s))', $statusItems));

                return $parser->parseListResponse($lines);
            } catch (Exception $e) {
                error_log('[ImapFolderManager] LIST-STATUS fallback: ' . $e->getMessage());
            }
        }

        $lines = $client->executeCommand('LIST "" "*"');
        $folders = $parser->parseListResponse($lines);

        return $this->enrichFoldersWithPipelinedStatus($client, $folders, $parser, $utf8AcceptEnabled);
    }

    /**
     * @param array<MailFolderDto> $folders
     * @return array<MailFolderDto>
     */
    private function enrichFoldersWithPipelinedStatus(
        ImapSocketClient $client,
        array $folders,
        ImapResponseParser $parser,
        bool $utf8AcceptEnabled,
    ): array {
        $statusItems = $client->hasCapability('CONDSTORE') ? self::STATUS_ITEMS_CONDSTORE : self::STATUS_ITEMS_BASE;
        $selectableIdx = [];
        $commands = [];
        foreach ($folders as $idx => $folder) {
            $nonSelectable = in_array('\\Noselect', $folder->attributes, true)
                || in_array('\\NonExistent', $folder->attributes, true);
            if ($nonSelectable) {
                continue;
            }
            $encoded = $this->charsetConverter->encodeImapPathForWire($folder->path, $utf8AcceptEnabled);
            $selectableIdx[] = $idx;
            $commands[] = sprintf(self::STATUS_CMD_FMT, addcslashes($encoded, '"\\'), $statusItems);
        }
        if ($commands === []) {
            return $folders;
        }

        $batched = [];
        foreach (array_chunk($commands, 50) as $chunk) {
            foreach ($client->executePipelinedCommands($chunk) as $respLines) {
                $batched[] = $respLines;
            }
        }
        if ($batched === []) {
            return $this->enrichFoldersSequentially($client, $folders, $parser, $utf8AcceptEnabled);
        }

        $result = $folders;
        foreach ($selectableIdx as $pos => $folderIdx) {
            $folder = $folders[$folderIdx];
            $status = $this->extractStatusFromLines($folder->path, $batched[$pos] ?? [], $parser);
            $result[$folderIdx] = $this->mergeFolderStatus($folder, $status);
        }

        return $result;
    }

    /**
     * @param array<MailFolderDto> $folders
     * @return array<MailFolderDto>
     */
    private function enrichFoldersSequentially(
        ImapSocketClient $client,
        array $folders,
        ImapResponseParser $parser,
        bool $utf8AcceptEnabled,
    ): array {
        $result = [];
        foreach ($folders as $folder) {
            $nonSelectable = in_array('\\Noselect', $folder->attributes, true)
                || in_array('\\NonExistent', $folder->attributes, true);
            $result[] = $nonSelectable
                ? $folder
                : $this->mergeFolderStatus(
                    $folder,
                    $this->getFolderStatus($client, $folder->path, $parser, $utf8AcceptEnabled)
                );
        }

        return $result;
    }

    /** @param array<string> $lines */
    private function extractStatusFromLines(
        string $folderPath,
        array $lines,
        ImapResponseParser $parser,
    ): MailFolderStatusDto {
        foreach ($lines as $line) {
            if (str_starts_with($line, '* STATUS')) {
                return $parser->parseStatusResponse($folderPath, $line);
            }
        }

        return new MailFolderStatusDto($folderPath);
    }

    private function mergeFolderStatus(MailFolderDto $folder, MailFolderStatusDto $status): MailFolderDto
    {
        return new MailFolderDto(
            id: $folder->id,
            name: $folder->name,
            path: $folder->path,
            delimiter: $folder->delimiter,
            attributes: $folder->attributes,
            specialUse: $folder->specialUse,
            totalMessages: $status->totalMessages,
            unseenMessages: $status->unseenMessages,
            uidNext: $status->uidNext,
            uidValidity: $status->uidValidity,
            highestModseq: $status->highestModseq
        );
    }

    /**
     * Retrieves folder message status counters (total, unseen, UIDNEXT, UIDVALIDITY, HIGHESTMODSEQ).
     */
    public function getFolderStatus(
        ImapSocketClient $client,
        string $folderPath,
        ?ImapResponseParser $responseParser = null,
        bool $utf8AcceptEnabled = false
    ): MailFolderStatusDto {
        $parser = $responseParser ?? new ImapResponseParser(new MimeDecoderService());
        $wireFolder = addcslashes(
            $this->charsetConverter->encodeImapPathForWire($folderPath, $utf8AcceptEnabled),
            '"\\'
        );
        $useCondstore = $client->getCapabilities() === [] || $client->hasCapability('CONDSTORE');
        $items = $useCondstore ? self::STATUS_ITEMS_CONDSTORE : self::STATUS_ITEMS_BASE;
        $status = new MailFolderStatusDto($folderPath);

        try {
            $lines = $client->executeCommand(sprintf(self::STATUS_CMD_FMT, $wireFolder, $items));
            $status = $this->extractStatusFromLines($folderPath, $lines, $parser);
        } catch (Exception $e) {
            if ($useCondstore) {
                try {
                    $lines = $client->executeCommand(
                        sprintf(self::STATUS_CMD_FMT, $wireFolder, self::STATUS_ITEMS_BASE)
                    );
                    $status = $this->extractStatusFromLines($folderPath, $lines, $parser);
                } catch (Exception $fallbackErr) {
                    error_log($fallbackErr->getMessage());
                }
            } else {
                error_log($e->getMessage());
            }
        }

        return $status;
    }

    /**
     * Creates new mailbox folder.
     */
    public function createFolder(
        ImapSocketClient $client,
        string $folderName,
        ?string $parentFolder = null,
        bool $utf8AcceptEnabled = false
    ): MailFolderDto {
        $path = $parentFolder !== null && $parentFolder !== ''
            ? sprintf('%s/%s', rtrim($parentFolder, '/'), $folderName)
            : $folderName;

        $wirePath = $this->charsetConverter->encodeImapPathForWire($path, $utf8AcceptEnabled);
        $client->executeCommand(sprintf('CREATE "%s"', addcslashes($wirePath, '"\\')));

        return new MailFolderDto(
            id: base64_encode($path),
            name: $folderName,
            path: $path
        );
    }

    /**
     * Renames existing mailbox folder.
     */
    public function renameFolder(
        ImapSocketClient $client,
        string $oldPath,
        string $newPath,
        bool $utf8AcceptEnabled = false
    ): void {
        $wireOld = addcslashes($this->charsetConverter->encodeImapPathForWire($oldPath, $utf8AcceptEnabled), '"\\');
        $wireNew = addcslashes($this->charsetConverter->encodeImapPathForWire($newPath, $utf8AcceptEnabled), '"\\');
        $client->executeCommand(sprintf('RENAME "%s" "%s"', $wireOld, $wireNew));
    }

    /**
     * Deletes mailbox folder.
     */
    public function deleteFolder(
        ImapSocketClient $client,
        string $folderPath,
        bool $utf8AcceptEnabled = false
    ): void {
        $wirePath = addcslashes($this->charsetConverter->encodeImapPathForWire($folderPath, $utf8AcceptEnabled), '"\\');
        $client->executeCommand(sprintf('DELETE "%s"', $wirePath));
    }
}
