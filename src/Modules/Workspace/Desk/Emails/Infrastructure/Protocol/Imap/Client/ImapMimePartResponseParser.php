<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\Rfc2231ParameterDecoder;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMimePartDto;

/**
 * Parses selective IMAP `BODY.PEEK[<partId>.MIME]` + `BODY.PEEK[<partId>]` responses and raw RFC 822 bodies.
 */
final readonly class ImapMimePartResponseParser
{
    /** @param array<string> $lines */
    public function cleanRawMessageLines(array $lines): string
    {
        if ($lines !== [] && preg_match('/^[A-Z0-9]+\s+OK/i', (string) array_last($lines))) {
            array_pop($lines);
        }
        if ($lines !== [] && trim((string) array_last($lines)) === ')') {
            array_pop($lines);
        }
        if ($lines !== [] && preg_match('/^\*\s+\d+\s+FETCH\b.*\{\d+\}$/i', $lines[0])) {
            array_shift($lines);
        }

        return implode("\n", $lines);
    }

    /** @param array<string> $lines */
    public function parseMimePartFetchLines(
        array $lines,
        string $partId,
        ?MimeDecoderService $decoder = null,
    ): MailMimePartDto {
        $dec = $decoder ?? new MimeDecoderService();
        $mimeHeader = '';
        $bodyLiteral = null;
        $quotedPart = preg_quote($partId, '/');

        $count = count($lines);
        $idx = 0;
        while ($idx < $count) {
            $line = $lines[$idx];
            if (preg_match('/BODY\[' . $quotedPart . '\.MIME\]\s*\{\d+\}\s*$/i', $line) && isset($lines[$idx + 1])) {
                $mimeHeader = $lines[$idx + 1];
                $idx += 2;
                continue;
            }
            if (preg_match('/BODY\[' . $quotedPart . '\]\s*\{\d+\}\s*$/i', $line) && isset($lines[$idx + 1])) {
                $bodyLiteral = $lines[$idx + 1];
                $idx += 2;
                continue;
            }
            $idx++;
        }

        $rawBody = $bodyLiteral ?? $this->cleanRawMessageLines($lines);
        [$mimeType, $encoding, $filename] = $this->extractPartMimeMetadata($mimeHeader, $dec);
        $decoded = $encoding !== '' ? $dec->decodeTransferEncoding($rawBody, $encoding) : $rawBody;

        return new MailMimePartDto($partId, $mimeType, $decoded, strlen($decoded), $filename);
    }

    /** @return array{0: string, 1: string, 2: string|null} */
    private function extractPartMimeMetadata(string $rawMimeHeader, MimeDecoderService $decoder): array
    {
        if (trim($rawMimeHeader) === '') {
            return ['application/octet-stream', '', null];
        }
        $unfolded = (string) preg_replace("/\r?\n[ \t]+/", ' ', $rawMimeHeader);
        $mimeType = 'application/octet-stream';
        if (preg_match('/^Content-Type\s*:\s*([^;\r\n]+)/im', $unfolded, $ctMatch)) {
            $candidate = strtolower(trim($ctMatch[1]));
            if (preg_match('/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/', $candidate) === 1) {
                $mimeType = $candidate;
            }
        }
        $encoding = preg_match('/^Content-Transfer-Encoding\s*:\s*([^\s;]+)/im', $unfolded, $cteMatch)
            ? strtolower(trim($cteMatch[1]))
            : '';
        $ctFull = preg_match('/^Content-Type\s*:\s*(.+)$/im', $unfolded, $ctLine) ? trim($ctLine[1]) : '';
        $cdFull = preg_match('/^Content-Disposition\s*:\s*(.+)$/im', $unfolded, $cdLine) ? trim($cdLine[1]) : '';
        $filename = (new Rfc2231ParameterDecoder($decoder))->extractFilename($cdFull, $ctFull);

        return [$mimeType, $encoding, $filename];
    }
}
