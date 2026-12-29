<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailProtocolException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use Exception;

/**
 * Multiplexed Non-Blocking `stream_select()` IMAP `STATUS` Prober (`O(1)` Wall-Clock Multi-Mailbox Sync).
 */
final readonly class ImapConcurrentStatusProber
{
    private const int MAX_CONCURRENCY = 8;
    private const string TAG_FMT = 'A%04d';
    private const string STATUS_CONDSTORE = 'MESSAGES UNSEEN UIDNEXT UIDVALIDITY HIGHESTMODSEQ';
    private const string STATUS_BASE = 'MESSAGES UNSEEN UIDNEXT UIDVALIDITY';

    private ImapTlsSocketOpener $socketOpener;
    private MailCharsetConverter $charsetConverter;
    private ImapResponseParser $responseParser;

    public function __construct(
        bool $allowPrivateHosts = false,
        ?ImapTlsSocketOpener $socketOpener = null,
        ?MailCharsetConverter $charsetConverter = null,
        ?ImapResponseParser $responseParser = null,
    ) {
        $this->socketOpener = $socketOpener ?? new ImapTlsSocketOpener($allowPrivateHosts);
        $this->charsetConverter = $charsetConverter ?? new MailCharsetConverter();
        $this->responseParser = $responseParser ?? new ImapResponseParser(new MimeDecoderService());
    }
    /**
     * @param list<array{key: int, mailbox: UserMailbox, server: ?MailServer}> $items
     * @return array<int, array{status: ?MailFolderStatusDto, error: ?string}>
     */
    public function probeBatch(array $items, int $timeoutSeconds = 8): array
    {
        if ($items === []) {
            return [];
        }
        [$results, $endpointMemo] = [[], []];
        foreach (array_chunk($items, self::MAX_CONCURRENCY) as $chunk) {
            foreach ($this->probeChunk($chunk, max(2, $timeoutSeconds), $endpointMemo) as $key => $res) {
                $results[$key] = $res;
            }
        }
        return $results;
    }
    /**
     * @param list<array{key: int, mailbox: UserMailbox, server: ?MailServer}> $chunk
     * @param array<string, array{0: string, 1: string}>                      $endpointMemo
     * @return array<int, array{status: ?MailFolderStatusDto, error: ?string}>
     */
    private function probeChunk(array $chunk, int $timeoutSeconds, array &$endpointMemo): array
    {
        [$slots, $outcomes] = [[], []];
        foreach ($chunk as $item) {
            $key = $item['key'];
            try {
                $slots[$key] = $this->openSlot($item['mailbox'], $item['server'], $timeoutSeconds, $endpointMemo);
            } catch (Exception $e) {
                $outcomes[$key] = ['status' => null, 'error' => $e->getMessage()];
            }
        }
        $deadline = microtime(true) + $timeoutSeconds;
        while ($slots !== [] && microtime(true) < $deadline) {
            $this->tickEventLoop($slots, $outcomes);
        }
        foreach ($slots as $key => $slot) {
            $this->closeSlotSocket($slot);
            $outcomes[$key] = ['status' => null, 'error' => "IMAP status probe timed out ({$timeoutSeconds}s)."];
        }
        return $outcomes;
    }
    /** @param array<string, array{0: string, 1: string}> $endpointMemo @return array<string, mixed> */
    private function openSlot(
        UserMailbox $mailbox, ?MailServer $server, int $timeoutSeconds, array &$endpointMemo,
    ): array {
        $host = $server !== null ? $server->imapHost : 'localhost';
        $port = $server !== null ? $server->imapPort : 993;
        $enc = $server !== null ? $server->imapEncryption : 'ssl';
        $selfSigned = $server !== null ? $server->allowSelfSigned : false;
        if ($server !== null && $server->requireTls && strtolower(trim($enc)) === 'none') {
            throw new WebmailProtocolException('Mail server requires TLS encryption for IMAP connections.');
        }
        [$socket, $isDirectSsl] = $this->socketOpener->openAsyncTcpSocket(
            $host, $port, $enc, $selfSigned, min(5, $timeoutSeconds), $endpointMemo
        );
        return [
            'socket' => $socket, 'mailbox' => $mailbox, 'isDirectSsl' => $isDirectSsl,
            'useStarttls' => !$isDirectSsl && in_array(strtolower($enc), ['starttls', 'tls'], true),
            'postStarttls' => false, 'phase' => 'tcp_connect', 'writeBuf' => '', 'readBuf' => '',
            'caps' => [], 'activeTag' => '', 'enableTag' => null, 'tagSeq' => 1,
            'statusLines' => [], 'condstoreTry' => false,
        ];
    }

    /** @param array<int, array<string, mixed>> $slots @param array<int, array<string, mixed>> $outcomes */
    private function tickEventLoop(array &$slots, array &$outcomes): void
    {
        [$read, $write] = $this->collectWatchedStreams($slots);
        $except = null;
        if (($read === [] && $write === []) || @stream_select($read, $write, $except, 0, 40000) === false) {
            return;
        }
        foreach (array_keys($slots) as $key) {
            if (isset($read[$key]) || isset($write[$key])) {
                $this->stepReadySlot($key, $slots, $outcomes, isset($read[$key]), isset($write[$key]));
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $slots
     * @return array{0: array<int, resource>, 1: array<int, resource>}
     */
    private function collectWatchedStreams(array $slots): array
    {
        [$read, $write] = [[], []];
        foreach ($slots as $key => $slot) {
            $p = (string) $slot['phase'];
            if ($p === 'tcp_connect' || $p === 'tls_handshake' || $slot['writeBuf'] !== '') {
                $write[$key] = $slot['socket'];
            }
            if ($p !== 'tcp_connect') {
                $read[$key] = $slot['socket'];
            }
        }
        return [$read, $write];
    }
    /** @param array<int, array<string, mixed>> $slots @param array<int, array<string, mixed>> $outcomes */
    private function stepReadySlot(int $key, array &$slots, array &$outcomes, bool $canRead, bool $canWrite): void
    {
        try {
            $done = $this->advanceSlot($slots[$key], $canRead, $canWrite);
            if ($done !== null) {
                $this->closeSlotSocket($slots[$key]);
                unset($slots[$key]);
                $outcomes[$key] = ['status' => $done, 'error' => null];
            }
        } catch (Exception $e) {
            $this->closeSlotSocket($slots[$key]);
            unset($slots[$key]);
            $outcomes[$key] = ['status' => null, 'error' => $e->getMessage()];
        }
    }

    /** @param array<string, mixed> $slot */
    private function advanceSlot(array &$slot, bool $canRead, bool $canWrite): ?MailFolderStatusDto
    {
        if ($slot['phase'] === 'tcp_connect' || $slot['phase'] === 'tls_handshake') {
            $this->advanceTransportPhase($slot, $canWrite);
            return null;
        }
        $this->flushSlotWriteBuffer($slot, $canWrite);
        $done = $canRead ? $this->readAndParseSlotInput($slot) : null;
        $this->flushSlotWriteBuffer($slot, true);
        return $done;
    }
    /** @param array<string, mixed> $slot */
    private function advanceTransportPhase(array &$slot, bool $canWrite): void
    {
        if ($slot['phase'] === 'tcp_connect' && $canWrite) {
            if (@stream_socket_get_name($slot['socket'], true) === false) {
                throw new WebmailProtocolException('Async TCP connection to IMAP server failed.');
            }
            $slot['phase'] = $slot['isDirectSsl'] ? 'tls_handshake' : 'read_greeting';
        }
        if ($slot['phase'] === 'tls_handshake') {
            $this->driveTlsHandshake($slot);
        }
    }

    /** @param array<string, mixed> $slot */
    private function flushSlotWriteBuffer(array &$slot, bool $canWrite): void
    {
        if (!$canWrite || $slot['writeBuf'] === '') {
            return;
        }
        $written = @fwrite($slot['socket'], (string) $slot['writeBuf']);
        if ($written === false) {
            throw new WebmailProtocolException('Failed writing to non-blocking IMAP socket.');
        }
        $slot['writeBuf'] = substr((string) $slot['writeBuf'], $written);
    }
    /** @param array<string, mixed> $slot */
    private function readAndParseSlotInput(array &$slot): ?MailFolderStatusDto
    {
        $chunk = @fread($slot['socket'], 16384);
        if ($chunk === '' || $chunk === false) {
            if (feof($slot['socket'])) {
                throw new WebmailProtocolException('IMAP server closed socket unexpectedly.');
            }
            return null;
        }
        $slot['readBuf'] .= $chunk;
        return $this->processBufferedLines($slot);
    }

    /** @param array<string, mixed> $slot */
    private function driveTlsHandshake(array &$slot): void
    {
        if ($this->socketOpener->pollEnableCrypto($slot['socket']) !== true) {
            return;
        }
        if ($slot['postStarttls']) {
            $this->queueAuthCommand($slot);
        } else {
            $slot['phase'] = 'read_greeting';
        }
    }

    /** @param array<string, mixed> $slot */
    private function processBufferedLines(array &$slot): ?MailFolderStatusDto
    {
        while (($nlPos = strpos((string) $slot['readBuf'], "\n")) !== false) {
            $line = rtrim(substr((string) $slot['readBuf'], 0, $nlPos), "\r\n");
            $slot['readBuf'] = substr((string) $slot['readBuf'], $nlPos + 1);
            $this->captureCaps($slot, $line);
            $done = $this->handleLineForPhase($slot, $line);
            if ($done !== null || $slot['phase'] === 'tls_handshake') {
                return $done;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $slot */
    private function handleLineForPhase(array &$slot, string $line): ?MailFolderStatusDto
    {
        if ($slot['phase'] === 'read_greeting') {
            $this->handleGreetingLine($slot, $line);
            return null;
        }
        $tag = (string) $slot['activeTag'];
        if ($this->consumeUntaggedOrPrefaceLine($slot, $line) || $tag === '' || !str_starts_with($line, $tag . ' ')) {
            return null;
        }
        $isOk = str_starts_with(strtoupper(substr($line, strlen($tag) + 1)), 'OK');
        return $this->handleTaggedCompletion($slot, $line, $isOk);
    }

    /** @param array<string, mixed> $slot */
    private function handleGreetingLine(array &$slot, string $line): void
    {
        if (!str_starts_with($line, '* OK')) {
            throw new WebmailProtocolException('Invalid IMAP greeting: ' . $line);
        }
        if ($slot['useStarttls']) {
            $this->queueTaggedCommand($slot, 'STARTTLS', 'read_starttls');
        } else {
            $this->queueAuthCommand($slot);
        }
    }

    /** @param array<string, mixed> $slot */
    private function consumeUntaggedOrPrefaceLine(array &$slot, string $line): bool
    {
        if ($slot['enableTag'] !== null && str_starts_with($line, $slot['enableTag'] . ' ')) {
            $slot['enableTag'] = null;
            return true;
        }
        if ($slot['phase'] === 'read_status' && str_starts_with($line, '* STATUS')) {
            $slot['statusLines'][] = $line;
            return true;
        }
        return false;
    }

    /** @param array<string, mixed> $slot */
    private function handleTaggedCompletion(array &$slot, string $line, bool $isOk): ?MailFolderStatusDto
    {
        $phase = (string) $slot['phase'];
        if ($phase === 'read_starttls') {
            if (!$isOk) {
                throw new WebmailProtocolException('STARTTLS rejected: ' . $line);
            }
            [$slot['postStarttls'], $slot['phase']] = [true, 'tls_handshake'];
            $this->driveTlsHandshake($slot);
            return null;
        }
        if ($phase === 'read_auth') {
            if (!$isOk) {
                throw new WebmailProtocolException('IMAP authentication failed: ' . $line);
            }
            $this->queueStatusCommand($slot, !empty($slot['caps']['CONDSTORE']));
            return null;
        }
        return $phase === 'read_status' ? $this->completeStatusPhase($slot, $line, $isOk) : null;
    }

    /** @param array<string, mixed> $slot */
    private function completeStatusPhase(array &$slot, string $line, bool $isOk): ?MailFolderStatusDto
    {
        if (!$isOk && $slot['condstoreTry']) {
            $this->queueStatusCommand($slot, false);
            return null;
        }
        if (!$isOk) {
            throw new WebmailProtocolException('IMAP STATUS failed: ' . $line);
        }
        $mbox = $slot['mailbox'];
        $first = $slot['statusLines'][0] ?? null;
        return is_string($first)
            ? $this->responseParser->parseStatusResponse($mbox->folderInbox, $first)
            : new MailFolderStatusDto($mbox->folderInbox);
    }

    /** @param array<string, mixed> $slot */
    private function queueAuthCommand(array &$slot): void
    {
        $mbox = $slot['mailbox'];
        if ($mbox->isOAuth2()) {
            $raw = "user={$mbox->username}\x01auth=Bearer {$mbox->password}\x01\x01";
            $this->queueTaggedCommand($slot, 'AUTHENTICATE XOAUTH2 ' . base64_encode($raw), 'read_auth');
            return;
        }
        if (!empty($slot['caps']['SASL-IR']) && !empty($slot['caps']['AUTH=PLAIN'])
            && !str_contains($mbox->username . $mbox->password, "\x00")
        ) {
            $tok = base64_encode("\x00{$mbox->username}\x00{$mbox->password}");
            $this->queueTaggedCommand($slot, 'AUTHENTICATE PLAIN ' . $tok, 'read_auth');
            return;
        }
        $u = addcslashes($mbox->username, '"\\');
        $p = addcslashes($mbox->password, '"\\');
        $this->queueTaggedCommand($slot, sprintf('LOGIN "%s" "%s"', $u, $p), 'read_auth');
    }

    /** @param array<string, mixed> $slot */
    private function queueStatusCommand(array &$slot, bool $withCondstore): void
    {
        $mbox = $slot['mailbox'];
        $hasUtf8 = !empty($slot['caps']['ENABLE']) && !empty($slot['caps']['UTF8=ACCEPT']);
        $preface = '';
        if ($hasUtf8 && !$slot['condstoreTry']) {
            $eTag = sprintf(self::TAG_FMT, $slot['tagSeq']++);
            $slot['enableTag'] = $eTag;
            $preface = "{$eTag} ENABLE UTF8=ACCEPT\r\n";
        }
        $wireFolder = addcslashes($this->charsetConverter->encodeImapPathForWire($mbox->folderInbox, $hasUtf8), '"\\');
        $items = $withCondstore ? self::STATUS_CONDSTORE : self::STATUS_BASE;
        $sTag = sprintf(self::TAG_FMT, $slot['tagSeq']++);
        [$slot['activeTag'], $slot['condstoreTry'], $slot['statusLines'], $slot['phase']] = [
            $sTag, $withCondstore, [], 'read_status',
        ];
        $slot['writeBuf'] .= $preface . sprintf("%s STATUS \"%s\" (%s)\r\n", $sTag, $wireFolder, $items);
    }

    /** @param array<string, mixed> $slot */
    private function queueTaggedCommand(array &$slot, string $cmd, string $nextPhase): void
    {
        if (str_contains($cmd, "\r") || str_contains($cmd, "\n")) {
            throw new WebmailProtocolException('IMAP command contains forbidden newline characters.');
        }
        $tag = sprintf(self::TAG_FMT, $slot['tagSeq']++);
        $slot['activeTag'] = $tag;
        $slot['phase'] = $nextPhase;
        $slot['writeBuf'] .= "{$tag} {$cmd}\r\n";
    }

    /** @param array<string, mixed> $slot */
    private function captureCaps(array &$slot, string $line): void
    {
        if (preg_match('/\[CAPABILITY\s+([^\]]+)\]/i', $line, $m) !== 1
            && preg_match('/^\*\s+CAPABILITY\s+(.+)$/i', trim($line), $m) !== 1
        ) {
            return;
        }
        foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $cap) {
            if ($cap !== '') {
                $slot['caps'][strtoupper($cap)] = true;
            }
        }
    }

    /** @param array<string, mixed> $slot */
    private function closeSlotSocket(array &$slot): void
    {
        if (is_resource($slot['socket'] ?? null)) {
            @fwrite($slot['socket'], sprintf(self::TAG_FMT . " LOGOUT\r\n", (int) ($slot['tagSeq'] ?? 99)));
            @fclose($slot['socket']);
        }
        $slot['socket'] = null;
    }
}
