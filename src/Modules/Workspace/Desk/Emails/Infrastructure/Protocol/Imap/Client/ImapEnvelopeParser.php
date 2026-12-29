<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Parses RFC 3501 IMAP `ENVELOPE` S-Expressions and synchronized literal string sequences.
 *
 * Isolates balanced `ENVELOPE (...)` structures via `ImapSExpressionParser` so sibling
 * `BODYSTRUCTURE` parameter tuples (such as attachment filenames) never leak into recipient lists.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client
 */
final readonly class ImapEnvelopeParser
{
    private ImapSExpressionParser $sExprParser;

    public function __construct(?ImapSExpressionParser $sExprParser = null)
    {
        $this->sExprParser = $sExprParser ?? new ImapSExpressionParser();
    }

    /**
     * Extracts fields from an IMAP FETCH block containing an `ENVELOPE (...)` S-expression.
     *
     * @param string $block FETCH block.
     * @return array{
     *     subject: ?string,
     *     from_name: ?string,
     *     from_email: ?string,
     *     to: array<string>,
     *     message_id: ?string,
     *     in_reply_to: ?string
     * }
     */
    public function extractEnvelope(string $block): array
    {
        $normalized = $this->normalizeLiterals($block);
        $envExpr = $this->sExprParser->extractNamedExpression($normalized, 'ENVELOPE');
        $fields = $envExpr !== null ? $this->sExprParser->parseExpression($envExpr) : [];

        $subject = isset($fields[1]) && is_string($fields[1]) ? $fields[1] : null;
        [$fromName, $fromEmail] = $this->extractPrimaryAddress($fields[2] ?? null);
        $to = $this->extractAddressEmails($fields[5] ?? null);
        $inReplyTo = $this->normalizeMessageId($fields[8] ?? null);
        $messageId = $this->normalizeMessageId($fields[9] ?? null);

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
     * Normalizes IMAP literal strings `{n}\r\n<content>` to standard quoted strings.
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
     * @return array{0: ?string, 1: ?string}
     */
    private function extractPrimaryAddress(mixed $addressList): array
    {
        if (!is_array($addressList)) {
            return [null, null];
        }
        foreach ($addressList as $tuple) {
            $parsed = is_array($tuple) ? $this->parseAddressTuple($tuple) : null;
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return [null, null];
    }

    /**
     * @param array<int|string, mixed> $tuple
     * @return array{0: ?string, 1: ?string}|null
     */
    private function parseAddressTuple(array $tuple): ?array
    {
        $rawName = is_string($tuple[0] ?? null) ? trim($tuple[0]) : '';
        $name = $rawName !== '' ? $rawName : null;
        $user = is_string($tuple[2] ?? null) ? trim($tuple[2]) : '';
        $host = is_string($tuple[3] ?? null) ? trim($tuple[3]) : '';
        $email = ($user !== '' && $host !== '') ? sprintf('%s@%s', $user, $host) : null;

        return ($name !== null || $email !== null) ? [$name, $email] : null;
    }

    /**
     * @return list<string>
     */
    private function extractAddressEmails(mixed $addressList): array
    {
        if (!is_array($addressList)) {
            return [];
        }
        $emails = [];
        foreach ($addressList as $tuple) {
            if (!is_array($tuple)) {
                continue;
            }
            $user = isset($tuple[2]) && is_string($tuple[2]) ? trim($tuple[2]) : '';
            $host = isset($tuple[3]) && is_string($tuple[3]) ? trim($tuple[3]) : '';
            if ($user !== '' && $host !== '' && !str_contains($user, ' ') && !str_contains($host, ' ')) {
                $emails[] = sprintf('%s@%s', $user, $host);
            }
        }

        return array_values(array_unique($emails));
    }

    private function normalizeMessageId(mixed $raw): ?string
    {
        $trimmed = is_string($raw) ? trim($raw) : '';
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $trimmed, $m) === 1) {
            return '<' . $m[1] . '>';
        }

        return $trimmed;
    }
}
