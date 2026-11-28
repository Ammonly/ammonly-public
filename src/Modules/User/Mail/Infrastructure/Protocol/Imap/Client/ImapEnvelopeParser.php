<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Parses IMAP ENVELOPE structures, S-Expressions, and literal string sequences.
 *
 * @package App\Modules\Mail\Infrastructure\Protocol\Imap\Client
 */
final readonly class ImapEnvelopeParser
{
    /**
     * Extracts fields from ENVELOPE S-Expression string.
     *
     * @param string $block FETCH block.
     * @return array{
     *     subject: ?string,
     *     from_name: ?string,
     *     from_email: ?string,
     *     to: array<string>,
     *     message_id: ?string
     * }
     */
    public function extractEnvelope(string $block): array
    {
        $subject   = null;
        $fromName  = null;
        $fromEmail = null;

        $normalized = $this->normalizeLiterals($block);

        $envelopePattern = '/ENVELOPE\s*\(\s*("(?:[^"\\\\]|\\\\.)*"|NIL)\s+'
            . '("(?:[^"\\\\]|\\\\.)*"|NIL)\s+(\(\([^\)]*\)\)|NIL)/i';

        if (preg_match($envelopePattern, $normalized, $m)) {
            if ($m[2] !== 'NIL') {
                $subject = stripslashes(trim($m[2], '"'));
            }
            [$fromName, $fromEmail] = $this->parseEnvelopeFromAddress(trim($m[3]));
        }

        $to = $this->extractEnvelopeRecipients($normalized, $fromEmail);
        $messageId = null;
        $inReplyTo = null;
        if (preg_match_all('/<([^<>\s]+@[^<>\s]+)>/', $normalized, $idMatches)) {
            $foundIds = array_values(array_unique($idMatches[1]));
            if (count($foundIds) >= 2) {
                $inReplyTo = sprintf('<%s>', $foundIds[count($foundIds) - 2]);
                $messageId = sprintf('<%s>', $foundIds[count($foundIds) - 1]);
            } elseif (count($foundIds) === 1) {
                $messageId = sprintf('<%s>', $foundIds[0]);
            }
        }

        return [
            'subject'     => $subject,
            'from_name'   => $fromName,
            'from_email'  => $fromEmail,
            'to'          => $to,
            'message_id'  => $messageId,
            'in_reply_to' => $inReplyTo,
        ];
    }

    /**
     * Normalizes IMAP literal strings {n}\r\n<content> to standard quoted strings.
     *
     * @param string $str Raw IMAP response string.
     * @return string String with literal sequences converted to double-quoted strings.
     */
    public function normalizeLiterals(string $str): string
    {
        $offset = 0;
        $result = '';
        while (preg_match('/\{(\d+)\}\r?\n/', $str, $matches, PREG_OFFSET_CAPTURE, $offset)) {
            $fullMatch   = $matches[0][0];
            $matchPos    = $matches[0][1];
            $length      = (int) $matches[1][0];

            $result     .= substr($str, $offset, $matchPos - $offset);
            $dataStart   = $matchPos + strlen($fullMatch);
            $literalData = substr($str, $dataStart, $length);

            $result     .= '"' . addcslashes($literalData, '"\\') . '"';
            $offset      = $dataStart + $length;
        }
        $result .= substr($str, $offset);

        return $result;
    }

    /**
     * Parses From address block within envelope.
     *
     * @param string $fromBlock From block string.
     * @return array{0: ?string, 1: ?string} Name and email.
     */
    private function parseEnvelopeFromAddress(string $fromBlock): array
    {
        $addrPattern = '/("(?:[^"\\\\]|\\\\.)*"|NIL)\s+("(?:[^"\\\\]|\\\\.)*"|NIL)\s+'
            . '("(?:[^"\\\\]|\\\\.)*"|NIL)\s+("(?:[^"\\\\]|\\\\.)*"|NIL)/';

        if (preg_match($addrPattern, $fromBlock, $addrM)) {
            $fromName = $addrM[1] !== 'NIL' ? stripslashes(trim($addrM[1], '"')) : null;
            $user = $addrM[3] !== 'NIL' ? stripslashes(trim($addrM[3], '"')) : '';
            $host = $addrM[4] !== 'NIL' ? stripslashes(trim($addrM[4], '"')) : '';
            $fromEmail = ($user !== '' && $host !== '') ? sprintf('%s@%s', $user, $host) : null;
            return [$fromName, $fromEmail];
        }

        return [null, null];
    }

    /**
     * Extracts recipient addresses from normalized envelope string.
     *
     * @param string $normalized Normalized envelope text.
     * @param string|null $fromEmail Sender email to exclude.
     * @return array<string> List of recipient emails.
     */
    private function extractEnvelopeRecipients(string $normalized, ?string $fromEmail): array
    {
        $to = [];
        if (preg_match_all('/"([^"]+)"\s+"([^"]+)"\s*\)\s*\)/i', $normalized, $toMatches, PREG_SET_ORDER)) {
            foreach ($toMatches as $match) {
                $user = trim($match[1]);
                $host = trim($match[2]);
                if (str_contains($host, '.') && !str_contains($user, ' ')) {
                    $candidate = sprintf('%s@%s', $user, $host);
                    if ($fromEmail === null || !str_contains(strtolower($candidate), strtolower($fromEmail))) {
                        $to[] = $candidate;
                    }
                }
            }
        }
        return array_values(array_unique($to));
    }
}
