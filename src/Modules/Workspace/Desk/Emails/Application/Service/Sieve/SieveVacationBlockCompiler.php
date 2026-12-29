<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Sieve;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\EmailSpoofAndBidiGuard;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * RFC 5230 (`vacation` + `:mime`) & RFC 5260 (`date` + `relational`) Vacation Block Compiler.
 *
 * Normalizes out-of-office auto-responder configuration (date/time window, sanitized HTML body,
 * plain-text fallback) and compiles injection-safe Sieve `vacation` statements.
 *
 * @phpstan-type NormalizedVacation array{
 *     enabled: bool,
 *     days: int,
 *     subject: string,
 *     body: string,
 *     body_html: string,
 *     start_at: string,
 *     end_at: string,
 *     timezone: string,
 *     address: string
 * }
 */
final readonly class SieveVacationBlockCompiler
{
    private const string MIME_BOUNDARY = 'ammonly-sieve-vacation-alt';
    private const string DATETIME_PATTERN = '/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2})?)?$/';

    /**
     * Checks whether both `start_at` and `end_at` are valid timestamps in reverse chronological order.
     *
     * @param array<string, mixed> $vacation
     */
    public static function hasInvalidDateRange(array $vacation, ?string $timezone = null): bool
    {
        $tz = self::resolveTimezone($timezone ?? (string) ($vacation['timezone'] ?? ''));
        $startRaw = self::cleanDateInput((string) ($vacation['start_at'] ?? ''));
        $endRaw = self::cleanDateInput((string) ($vacation['end_at'] ?? ''));
        if ($startRaw === '' || $endRaw === '') {
            return false;
        }
        $startUtc = self::parseToUtc($startRaw, $tz, false);
        $endUtc = self::parseToUtc($endRaw, $tz, true);

        return $startUtc !== null && $endUtc !== null && $startUtc > $endUtc;
    }

    /**
     * Normalizes vacation state for metadata persistence and Sieve script compilation.
     *
     * @param array<string, mixed> $vacation
     * @return NormalizedVacation
     */
    public function normalize(array $vacation, string $mailboxEmail = ''): array
    {
        $rawHtml = trim(str_replace("\0", '', (string) ($vacation['body_html'] ?? '')));
        $cleanHtml = $rawHtml !== ''
            ? mb_substr(trim(HtmlSanitizerService::sanitizeOutgoingEmail($rawHtml)), 0, 32768)
            : '';
        if ($cleanHtml !== '' && trim($this->htmlToPlainText($cleanHtml)) === '') {
            $cleanHtml = '';
        }

        $rawPlain = mb_substr(trim(str_replace("\0", '', (string) ($vacation['body'] ?? ''))), 0, 8192);
        $plainBody = $rawPlain;
        if ($plainBody === '' && $cleanHtml !== '') {
            $plainBody = mb_substr($this->htmlToPlainText($cleanHtml), 0, 8192);
        }

        $tzName = self::resolveTimezone((string) ($vacation['timezone'] ?? ''))->getName();
        $startAt = self::cleanDateInput((string) ($vacation['start_at'] ?? ''));
        $endAt = self::cleanDateInput((string) ($vacation['end_at'] ?? ''));
        $hasBody = $plainBody !== '' || $cleanHtml !== '';
        $enabled = !empty($vacation['enabled']) && $hasBody && !self::hasInvalidDateRange($vacation, $tzName);

        return [
            'enabled'   => $enabled,
            'days'      => max(1, min(90, (int) ($vacation['days'] ?? 7))),
            'subject'   => $this->stripControlChars((string) ($vacation['subject'] ?? '')) ?: 'Out of Office',
            'body'      => $plainBody,
            'body_html' => $cleanHtml,
            'start_at'  => $startAt,
            'end_at'    => $endAt,
            'timezone'  => $tzName,
            'address'   => $this->normalizeAddress($mailboxEmail),
        ];
    }

    /**
     * Resolves required Sieve capabilities for an active vacation configuration.
     *
     * @param NormalizedVacation $vac
     * @param list<string>|null  $supportedExtensions
     * @return list<string>
     */
    public function resolveRequiredExtensions(array $vac, ?array $supportedExtensions = null): array
    {
        if (!$vac['enabled']) {
            return [];
        }
        $reqs = ['vacation'];
        if ($this->shouldEmitDateGuard($vac, $supportedExtensions)) {
            $reqs[] = 'date';
            $reqs[] = 'relational';
        }

        return $reqs;
    }

    /**
     * Compiles the normalized vacation configuration into RFC 5230 / RFC 5260 Sieve lines.
     *
     * @param NormalizedVacation $vac
     * @param list<string>|null  $supportedExtensions
     * @return list<string>
     */
    public function compile(array $vac, ?array $supportedExtensions = null): array
    {
        $stmtLines = $this->buildVacationActionLines($vac);
        if (!$this->shouldEmitDateGuard($vac, $supportedExtensions)) {
            return array_merge(['# Out-of-Office Auto-Reply'], $stmtLines);
        }

        $tz = self::resolveTimezone($vac['timezone']);
        $conds = [];
        $startUtc = $vac['start_at'] !== '' ? self::parseToUtc($vac['start_at'], $tz, false) : null;
        $endUtc = $vac['end_at'] !== '' ? self::parseToUtc($vac['end_at'], $tz, true) : null;
        if ($startUtc !== null) {
            $conds[] = $this->buildUtcBoundaryCondition($startUtc, true);
        }
        if ($endUtc !== null) {
            $conds[] = $this->buildUtcBoundaryCondition($endUtc, false);
        }
        if ($conds === []) {
            return array_merge(['# Out-of-Office Auto-Reply'], $stmtLines);
        }

        $ifExpr = count($conds) === 2 ? 'allof(' . $conds[0] . ', ' . $conds[1] . ')' : $conds[0];
        $indented = array_map(
            static fn(string $line): string => $line === '.' || str_starts_with($line, '--') ? $line : '    ' . $line,
            $stmtLines
        );
        // Note: inside Sieve `text:` multi-line literals, leading spaces become part of MIME body,
        // so only indent the opening `vacation ...` command line when `:mime text:` is used.
        if ($vac['body_html'] !== '') {
            $indented = $stmtLines;
            $indented[0] = '    ' . $indented[0];
        }

        return array_merge(
            ['# Out-of-Office Auto-Reply (Scheduled Window)', 'if ' . $ifExpr . ' {'],
            $indented,
            ['}']
        );
    }

    /**
     * @param NormalizedVacation $vac
     * @param list<string>|null  $supportedExtensions
     */
    public function shouldEmitDateGuard(array $vac, ?array $supportedExtensions = null): bool
    {
        if ($vac['start_at'] === '' && $vac['end_at'] === '') {
            return false;
        }
        if ($supportedExtensions === null || $supportedExtensions === []) {
            return true;
        }

        return in_array('date', $supportedExtensions, true)
            && in_array('relational', $supportedExtensions, true);
    }

    /**
     * @param NormalizedVacation $vac
     * @return list<string>
     */
    private function buildVacationActionLines(array $vac): array
    {
        $addrOpt = $vac['address'] !== ''
            ? sprintf(' :addresses ["%s"]', $this->escapeSieveString($vac['address']))
            : '';
        $subjEsc = $this->escapeSieveString($vac['subject']);

        if ($vac['body_html'] === '') {
            $bodyEsc = addcslashes(str_replace(["\r\n", "\r"], "\n", $vac['body']), '"\\');
            return [sprintf('vacation :days %d%s :subject "%s" "%s";', $vac['days'], $addrOpt, $subjEsc, $bodyEsc)];
        }

        $plainQp = $this->encodeMimePart($vac['body']);
        $htmlDoc = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
            . $vac['body_html'] . '</body></html>';
        $htmlQp = $this->encodeMimePart($htmlDoc);
        $b = self::MIME_BOUNDARY;

        return [
            sprintf('vacation :days %d%s :subject "%s" :mime text:', $vac['days'], $addrOpt, $subjEsc),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $b . '"',
            '',
            '--' . $b,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            $plainQp,
            '',
            '--' . $b,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            $htmlQp,
            '',
            '--' . $b . '--',
            '.',
            ';',
        ];
    }

    private function buildUtcBoundaryCondition(DateTimeImmutable $utc, bool $isStart): string
    {
        $dateStr = $utc->format('Y-m-d');
        $timeStr = $utc->format('H:i:s');
        $strictOp = $isStart ? 'gt' : 'lt';
        $inclusiveOp = $isStart ? 'ge' : 'le';

        return sprintf(
            'anyof(currentdate :zone "+0000" :value "%s" "date" "%s", '
            . 'allof(currentdate :zone "+0000" :is "date" "%s", currentdate :zone "+0000" :value "%s" "time" "%s"))',
            $strictOp,
            $dateStr,
            $dateStr,
            $inclusiveOp,
            $timeStr
        );
    }

    private function encodeMimePart(string $content): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $qp = quoted_printable_encode(str_replace("\n", "\r\n", $normalized));
        $lines = preg_split('/\r?\n/', $qp) ?: [];
        $dotStuffed = array_map(
            static fn(string $line): string => str_starts_with($line, '.') ? '.' . $line : $line,
            $lines
        );

        return implode("\r\n", $dotStuffed);
    }

    private function htmlToPlainText(string $html): string
    {
        $withBreaks = preg_replace('/<\s*(?:br\s*\/?|\/p|\/div|\/li|\/tr|\/h[1-6])\s*>/i', "\n", $html) ?? $html;
        $decoded = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $collapsed = preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", $decoded)) ?? $decoded;

        return trim($collapsed);
    }

    private static function cleanDateInput(string $raw): string
    {
        $trimmed = trim($raw);
        return preg_match(self::DATETIME_PATTERN, $trimmed) === 1 ? $trimmed : '';
    }

    private static function parseToUtc(string $value, DateTimeZone $tz, bool $isEndBoundary): ?DateTimeImmutable
    {
        if (preg_match(self::DATETIME_PATTERN, $value) !== 1) {
            return null;
        }
        $normalized = $value;
        if (strlen($value) === 10) {
            $normalized = $value . ($isEndBoundary ? 'T23:59:59' : 'T00:00:00');
        } elseif (strlen($value) === 16) {
            $normalized = $value . ($isEndBoundary ? ':59' : ':00');
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $normalized, $tz);

        return $dt instanceof DateTimeImmutable ? $dt->setTimezone(new DateTimeZone('UTC')) : null;
    }

    private static function resolveTimezone(string $tzName): DateTimeZone
    {
        $trimmed = trim($tzName);
        if ($trimmed === '') {
            $trimmed = date_default_timezone_get() ?: 'UTC';
        }
        $validZones = DateTimeZone::listIdentifiers();

        return in_array($trimmed, $validZones, true) ? new DateTimeZone($trimmed) : new DateTimeZone('UTC');
    }

    private function normalizeAddress(string $mailboxEmail): string
    {
        $norm = (new EmailSpoofAndBidiGuard())->normalizeAddressForTransport($mailboxEmail);
        $candidate = $norm !== '' ? $norm : trim($mailboxEmail);

        return filter_var($candidate, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false ? $candidate : '';
    }

    private function stripControlChars(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }

    private function escapeSieveString(string $value): string
    {
        return addcslashes($this->stripControlChars($value), '"\\');
    }
}
