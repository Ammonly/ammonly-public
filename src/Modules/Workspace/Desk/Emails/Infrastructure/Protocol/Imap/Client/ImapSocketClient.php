<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailProtocolException;
use InvalidArgumentException;

/**
 * High-Performance Pure PHP Stream Socket IMAP Client (RFC 3501 / TLS 1.3 / Pipelining).
 */
class ImapSocketClient
{
    private const string ERR_SOCKET_INACTIVE = 'IMAP socket connection is not active.';
    private const string TAG_FMT = 'A%04d';
    private const string WIRE_CMD_FMT = "%s %s\r\n";
    private const int MAX_LITERAL_BYTES = 45088768;

    /** @var resource|null */
    private $socket = null;
    /** @var array<string, bool> */
    private array $capabilities = [];
    private ?string $pendingPrefaceCommand = null;
    private int $tagSequence = 1;
    private int $connectTimeoutSeconds = 5;
    private int $streamTimeoutSeconds = 20;
    private readonly ImapTlsSocketOpener $socketOpener;

    public function __construct(
        private readonly bool $allowPrivateHosts = false,
        ?ImapTlsSocketOpener $socketOpener = null,
    ) {
        $this->socketOpener = $socketOpener ?? new ImapTlsSocketOpener($this->allowPrivateHosts);
    }

    public function hasCapability(string $capability): bool
    {
        return isset($this->capabilities[strtoupper(trim($capability))]);
    }

    /** @return list<string> */
    public function getCapabilities(): array
    {
        return array_keys($this->capabilities);
    }

    /** Queues a non-fatal protocol setup command (e.g. `ENABLE UTF8=ACCEPT`) to pipeline with the next command. */
    public function queuePrefaceCommand(string $command): void
    {
        if (str_contains($command, "\r") || str_contains($command, "\n")) {
            throw new InvalidArgumentException('IMAP command contains forbidden newline characters.');
        }
        $this->pendingPrefaceCommand = trim($command) !== '' ? $command : null;
    }

    public function setTimeout(int $seconds): void
    {
        $this->connectTimeoutSeconds = max(1, min($seconds, 10));
        $this->streamTimeoutSeconds = max(10, $seconds * 4);
        if (is_resource($this->socket)) {
            stream_set_timeout($this->socket, $this->streamTimeoutSeconds);
        }
    }
    public function connect(
        string $host, int $port = 993, string $encryption = 'ssl', bool $allowSelfSigned = false
    ): void {
        $this->disconnect();
        $this->capabilities = [];
        $this->pendingPrefaceCommand = null;
        [$socket, $isDirectSsl] = $this->socketOpener->openSocket(
            $host, $port, $encryption, $allowSelfSigned, $this->connectTimeoutSeconds, $this->streamTimeoutSeconds
        );
        $this->socket = $socket;
        $greeting = $this->readLine();
        if (!str_starts_with($greeting, '* OK')) {
            throw new WebmailProtocolException('Invalid IMAP greeting response: ' . $greeting);
        }
        $this->captureCapabilitiesFromLine($greeting);
        if (!$isDirectSsl && in_array(strtolower($encryption), ['starttls', 'tls'], true)) {
            $this->negotiateStarttls();
        }
    }

    private function negotiateStarttls(): void
    {
        $this->executeCommand('STARTTLS');
        if (is_resource($this->socket)) {
            $this->socketOpener->enableStarttlsCrypto($this->socket);
        }
    }

    /** @return array<string> */
    public function executeCommand(string $command): array
    {
        $this->assertSocketActiveAndCommandValid($command);
        [$prefacePrefix, $prefaceTag] = $this->consumePrefaceWireFrame();
        $tag = sprintf(self::TAG_FMT, $this->tagSequence++);
        $this->writeAll($prefacePrefix . sprintf(self::WIRE_CMD_FMT, $tag, $command));
        if ($prefaceTag !== null) {
            $this->drainPrefaceResponses($prefaceTag);
        }

        return $this->collectCommandResponses($tag);
    }

    /** @param list<string> $segments @return array<string> */
    public function executeSynchronizedCommand(array $segments): array
    {
        if ($segments === [] || count($segments) === 1) {
            return $segments === [] ? [] : $this->executeCommand($segments[0]);
        }
        if (!is_resource($this->socket)) {
            throw new WebmailProtocolException(self::ERR_SOCKET_INACTIVE);
        }
        [$prefacePrefix, $prefaceTag] = $this->consumePrefaceWireFrame();
        $tag = sprintf(self::TAG_FMT, $this->tagSequence++);
        $lastIdx = count($segments) - 1;
        foreach ($segments as $idx => $segment) {
            $this->writeAll(($idx === 0 ? ($prefacePrefix . $tag . ' ') : '') . $segment . "\r\n");
            if ($idx === 0 && $prefaceTag !== null) {
                $this->drainPrefaceResponses($prefaceTag);
            }
            if ($idx < $lastIdx && !str_starts_with($cont = $this->readLine(), '+')) {
                throw new WebmailProtocolException('IMAP literal continuation rejected: ' . $cont);
            }
        }
        return $this->collectCommandResponses($tag);
    }

    /** @param list<string> $commands @return array<int, list<string>> */
    public function executePipelinedCommands(array $commands): array
    {
        if ($commands === []) {
            return [];
        }
        [$batch, $prefaceTag] = $this->consumePrefaceWireFrame();
        [$tagToIndex, $results] = [[], []];
        foreach ($commands as $idx => $cmd) {
            $this->assertSocketActiveAndCommandValid($cmd);
            $tag = sprintf(self::TAG_FMT, $this->tagSequence++);
            $tagToIndex[$tag] = $idx;
            $results[$idx] = [];
            $batch .= sprintf(self::WIRE_CMD_FMT, $tag, $cmd);
        }
        $this->writeAll($batch);
        if ($prefaceTag !== null) {
            $this->drainPrefaceResponses($prefaceTag);
        }
        return $this->collectPipelinedResponses($tagToIndex, $results);
    }

    /** @return array{0: string, 1: ?string} */
    private function consumePrefaceWireFrame(): array
    {
        if ($this->pendingPrefaceCommand === null) {
            return ['', null];
        }
        [$cmd, $this->pendingPrefaceCommand, $tag] = [
            $this->pendingPrefaceCommand, null, sprintf(self::TAG_FMT, $this->tagSequence++),
        ];
        return [sprintf(self::WIRE_CMD_FMT, $tag, $cmd), $tag];
    }
    private function drainPrefaceResponses(string $prefaceTag): void
    {
        while (is_resource($this->socket) && !feof($this->socket)) {
            $line = $this->readLine();
            $this->captureCapabilitiesFromLine($line);
            $this->readLiteralData($line);
            if (str_starts_with($line, $prefaceTag . ' ')) {
                return;
            }
        }
    }
    /** @return array<string> */
    public function authenticateOAuth2(string $username, string $accessToken): array
    {
        if ($username === '' || $accessToken === ''
            || preg_match('/[\r\n\x00\x01]/', $username . $accessToken) === 1
        ) {
            throw new InvalidArgumentException('Invalid XOAUTH2 username or access token.');
        }

        return $this->executeCommand(
            'AUTHENTICATE XOAUTH2 ' . base64_encode("user={$username}\x01auth=Bearer {$accessToken}\x01\x01")
        );
    }

    /** @return array<string> */
    public function sendClientId(string $clientName = 'Ammonly Webmail', string $version = '1.0'): array
    {
        $safeName = addcslashes(str_replace(["\r", "\n", "\0"], '', $clientName), '"\\');
        $safeVer = addcslashes(str_replace(["\r", "\n", "\0"], '', $version), '"\\');

        return $this->executeCommand(sprintf('ID ("name" "%s" "version" "%s")', $safeName, $safeVer));
    }

    private function assertSocketActiveAndCommandValid(string $command): void
    {
        if (!is_resource($this->socket)) {
            throw new WebmailProtocolException(self::ERR_SOCKET_INACTIVE);
        }
        if (str_contains($command, "\r") || str_contains($command, "\n")) {
            throw new InvalidArgumentException('IMAP command contains forbidden newline characters.');
        }
    }

    /** @return array<string> */
    private function collectCommandResponses(string $tag): array
    {
        $responseLines = [];
        while (!feof($this->socket)) {
            $respLine = $this->readLine();
            $this->captureCapabilitiesFromLine($respLine);
            $responseLines[] = $respLine;
            if (($literalData = $this->readLiteralData($respLine)) !== null) {
                $responseLines[] = $literalData;
            }
            if (str_starts_with($respLine, $tag . ' ')) {
                if (!str_starts_with(strtoupper(substr($respLine, strlen($tag) + 1)), 'OK')) {
                    throw new WebmailProtocolException('IMAP command failed: ' . $respLine);
                }
                return $responseLines;
            }
        }

        throw new WebmailProtocolException('IMAP server unexpectedly terminated connection.');
    }

    private function captureCapabilitiesFromLine(string $line): void
    {
        $rawCaps = null;
        if (preg_match('/\[CAPABILITY\s+([^\]]+)\]/i', $line, $m) === 1) {
            $rawCaps = $m[1];
        } elseif (preg_match('/^\*\s+CAPABILITY\s+(.+)$/i', trim($line), $m2) === 1) {
            $rawCaps = $m2[1];
        }
        if ($rawCaps === null) {
            return;
        }
        foreach (preg_split('/\s+/', trim($rawCaps)) ?: [] as $cap) {
            if ($cap !== '') {
                $this->capabilities[strtoupper($cap)] = true;
            }
        }
    }

    /**
     * @param array<string, int>       $tagToIndex
     * @param array<int, list<string>> $results
     * @return array<int, list<string>>
     */
    private function collectPipelinedResponses(array $tagToIndex, array $results): array
    {
        $pending = $tagToIndex;
        $untaggedBuffer = [];
        while ($pending !== [] && is_resource($this->socket) && !feof($this->socket)) {
            $line = $this->readLine();
            $this->captureCapabilitiesFromLine($line);
            $literal = $this->readLiteralData($line);
            $spacePos = strpos($line, ' ');
            $candidate = $spacePos !== false ? substr($line, 0, $spacePos) : '';
            if ($candidate !== '' && isset($pending[$candidate])) {
                $results[$pending[$candidate]] = [...$untaggedBuffer, $line];
                unset($pending[$candidate]);
                $untaggedBuffer = [];
                continue;
            }
            $untaggedBuffer[] = $line;
            if ($literal !== null) {
                $untaggedBuffer[] = $literal;
            }
        }

        return $results;
    }

    private function readLiteralData(string $respLine): ?string
    {
        if (!preg_match('/\{(\d+)\}\s*$/', $respLine, $matches)) {
            return null;
        }
        $literalLength = (int) $matches[1];
        if ($literalLength > self::MAX_LITERAL_BYTES) {
            throw new WebmailProtocolException(
                sprintf('IMAP literal size (%d bytes) exceeds maximum allowed limit.', $literalLength)
            );
        }
        $literalData = '';
        $remaining = $literalLength;
        while ($remaining > 0 && is_resource($this->socket) && !feof($this->socket)) {
            $chunk = fread($this->socket, min($remaining, 8192));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $literalData .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $literalData;
    }

    public function appendMessage(string $folder, string $flags, string $payload): string
    {
        if (!is_resource($this->socket)) {
            throw new WebmailProtocolException(self::ERR_SOCKET_INACTIVE);
        }
        if (str_contains($folder . $flags, "\r") || str_contains($folder . $flags, "\n")) {
            throw new InvalidArgumentException('IMAP APPEND arguments cannot contain newlines.');
        }
        $normalizedPayload = preg_replace("/(?<!\r)\n/", "\r\n", $payload) ?? $payload;
        if (strlen($normalizedPayload) > self::MAX_LITERAL_BYTES) {
            throw new WebmailProtocolException('IMAP APPEND payload exceeds maximum allowed literal limit.');
        }
        [$prefacePrefix, $prefaceTag] = $this->consumePrefaceWireFrame();
        $tag = sprintf(self::TAG_FMT, $this->tagSequence++);
        $cmd = sprintf('APPEND "%s" (%s) {%d}', addcslashes($folder, '"\\'), $flags, strlen($normalizedPayload));
        $this->writeAll($prefacePrefix . sprintf(self::WIRE_CMD_FMT, $tag, $cmd));
        if ($prefaceTag !== null) {
            $this->drainPrefaceResponses($prefaceTag);
        }
        if (!str_starts_with($continuation = $this->readLine(), '+')) {
            throw new WebmailProtocolException('IMAP server rejected literal payload: ' . $continuation);
        }
        $this->writeAll($normalizedPayload . "\r\n");
        while (!feof($this->socket)) {
            $resp = $this->readLine();
            if (str_starts_with($resp, $tag . ' ')) {
                if (str_starts_with(strtoupper(substr($resp, strlen($tag) + 1)), 'OK')) {
                    return $resp;
                }
                throw new WebmailProtocolException('IMAP APPEND failed: ' . $resp);
            }
        }

        throw new WebmailProtocolException('Connection lost during IMAP APPEND.');
    }

    public function disconnect(): void
    {
        $this->pendingPrefaceCommand = null;
        if (is_resource($this->socket)) {
            $logoutTag = sprintf(self::TAG_FMT, $this->tagSequence++);
            @fwrite($this->socket, sprintf(self::WIRE_CMD_FMT, $logoutTag, 'LOGOUT'));
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    private function writeAll(string $buffer): void
    {
        if (!is_resource($this->socket)) {
            throw new WebmailProtocolException(self::ERR_SOCKET_INACTIVE);
        }
        $total = strlen($buffer);
        $offset = 0;
        while ($offset < $total) {
            $written = @fwrite($this->socket, substr($buffer, $offset));
            if ($written === false || $written === 0) {
                throw new WebmailProtocolException('Failed to write data to IMAP stream socket.');
            }
            $offset += $written;
        }
    }

    private function readLine(): string
    {
        if (!is_resource($this->socket)) {
            throw new WebmailProtocolException('Cannot read line: socket is closed.');
        }
        $buffer = '';
        while (strlen($buffer) < 1048576) {
            $chunk = fgets($this->socket, 8192);
            if ($chunk === false) {
                if ($buffer !== '') {
                    break;
                }
                if (!empty(stream_get_meta_data($this->socket)['timed_out'])) {
                    throw new WebmailProtocolException(
                        sprintf('IMAP socket read timed out (%ds limit).', $this->streamTimeoutSeconds)
                    );
                }
                throw new WebmailProtocolException('Socket read error or EOF reached.');
            }
            $buffer .= $chunk;
            if (str_ends_with($chunk, "\n") || feof($this->socket)) {
                break;
            }
        }

        return rtrim($buffer, "\r\n");
    }
}
