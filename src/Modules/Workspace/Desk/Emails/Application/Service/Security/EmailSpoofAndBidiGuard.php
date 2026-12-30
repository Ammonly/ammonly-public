<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\NoRFCWarningsValidation;
use Spoofchecker;

/**
 * Guards incoming email headers, display names, and attachment filenames against
 * Unicode BiDi Trojan overrides (U+202A..U+202E, U+2066..U+2069), IDN homograph
 * lookalike domains (Punycode / mixed-script), Display-Name email spoofing, and
 * cross-domain Reply-To redirections.
 */
final readonly class EmailSpoofAndBidiGuard
{
    /**
     * Unicode Bidirectional formatting/override characters and invisible direction marks
     * exploited to disguise executable extensions (e.g. `invoice_[RLO]fdp.exe`).
     */
    private const string BIDI_OVERRIDE_REGEX = '/[\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u';

    /** Control characters other than standard horizontal whitespace/newlines. */
    private const string UNSAFE_CTRL_REGEX = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/';

    /** Maximum RFC 5321 mailbox octets after Punycode domain normalization. */
    private const int MAX_EMAIL_OCTETS = 254;

    /**
     * Strips dangerous Unicode BiDi overrides and ASCII control characters from filenames or headers
     * while returning whether a BiDi manipulation attempt was neutralized.
     *
     * @return array{clean: string, hadBidiOverride: bool}
     */
    public function sanitizeAndDetectBidi(string $value): array
    {
        if ($value === '') {
            return ['clean' => '', 'hadBidiOverride' => false];
        }

        $hadBidi = preg_match(self::BIDI_OVERRIDE_REGEX, $value) === 1;
        $withoutBidi = (string) preg_replace(self::BIDI_OVERRIDE_REGEX, '', $value);
        $clean = trim((string) preg_replace(self::UNSAFE_CTRL_REGEX, '', $withoutBidi));

        return [
            'clean'           => $clean,
            'hadBidiOverride' => $hadBidi,
        ];
    }

    /**
     * Convenience helper returning sanitized text free of Unicode BiDi overrides.
     */
    public function stripBidiAndControlChars(string $value): string
    {
        return $this->sanitizeAndDetectBidi($value)['clean'];
    }

    /**
     * Inspects sender From/Reply-To headers for IDN homographs, Punycode, BiDi overrides,
     * display-name impersonation, and cross-domain Reply-To mismatches.
     *
     * @param list<string> $replyToHeaders
     * @return array{
     *   isSuspicious: bool,
     *   reasons: list<string>,
     *   asciiDomain: string,
     *   unicodeDomain: string,
     *   isHomograph: bool,
     *   hadBidiOverride: bool,
     *   replyToMismatch: bool,
     *   displayNameSpoof: bool
     * }
     */
    public function inspectSenderHeaders(string $rawFrom, array $replyToHeaders = []): array
    {
        $reasons = [];
        $bidiCheck = $this->sanitizeAndDetectBidi($rawFrom);
        if ($bidiCheck['hadBidiOverride']) {
            $reasons[] = 'Unicode BiDi override character detected in sender header.';
        }

        [$displayName, $fromEmail] = $this->splitDisplayNameAndEmail($bidiCheck['clean']);
        $rawDomain = $this->extractDomain($fromEmail);
        [$asciiDomain, $unicodeDomain] = $this->normalizeIdnDomain($rawDomain);

        $isHomograph = $this->detectHomographDomain($asciiDomain, $unicodeDomain);
        if ($isHomograph) {
            $reasons[] = sprintf('Lookalike IDN homograph domain detected (%s).', $asciiDomain);
        }

        $displayNameSpoof = $this->hasDisplayNameEmailSpoof($displayName, $fromEmail);
        if ($displayNameSpoof) {
            $reasons[] = 'Sender display name embeds a different email address than the envelope From.';
        }

        $replyToMismatch = $this->hasReplyToDomainMismatch($asciiDomain, $replyToHeaders);
        if ($replyToMismatch) {
            $reasons[] = 'Reply-To address points to a different organizational domain than From.';
        }

        return [
            'isSuspicious'     => $reasons !== [],
            'reasons'          => $reasons,
            'asciiDomain'      => $asciiDomain,
            'unicodeDomain'    => $unicodeDomain,
            'isHomograph'      => $isHomograph,
            'hadBidiOverride'  => $bidiCheck['hadBidiOverride'],
            'replyToMismatch'  => $replyToMismatch,
            'displayNameSpoof' => $displayNameSpoof,
        ];
    }

    /**
     * Normalizes an internationalized domain into both Punycode ASCII and UTF-8 representations.
     *
     * @return array{0: string, 1: string} [asciiDomain, unicodeDomain]
     */
    public function normalizeIdnDomain(string $domain): array
    {
        $trimmed = strtolower(trim($domain, " \t\n\r\0\x0B."));
        if ($trimmed === '') {
            return ['', ''];
        }

        $variant = defined('INTL_IDNA_VARIANT_UTS46') ? (int) constant('INTL_IDNA_VARIANT_UTS46') : 1;
        $ascii = $trimmed;
        if (function_exists('idn_to_ascii')) {
            $aFlags = defined('INTL_IDNA_NONTRANSITIONAL_TO_ASCII')
                ? (int) constant('INTL_IDNA_NONTRANSITIONAL_TO_ASCII')
                : 16;
            $convertedAscii = idn_to_ascii($trimmed, $aFlags, $variant);
            if (is_string($convertedAscii) && $convertedAscii !== '') {
                $ascii = strtolower($convertedAscii);
            }
        }

        $unicode = $ascii;
        if (function_exists('idn_to_utf8') && str_contains($ascii, 'xn--')) {
            $uFlags = defined('INTL_IDNA_NONTRANSITIONAL_TO_UNICODE')
                ? (int) constant('INTL_IDNA_NONTRANSITIONAL_TO_UNICODE')
                : 16;
            $convertedUtf8 = idn_to_utf8($ascii, $uFlags, $variant);
            if (is_string($convertedUtf8) && $convertedUtf8 !== '') {
                $unicode = mb_strtolower($convertedUtf8, 'UTF-8');
            }
        }

        return [$ascii, $unicode];
    }

    /**
     * Normalizes an email address with an IDN domain into transport-safe ASCII domain form.
     */
    public function normalizeAddressForTransport(string $email): string
    {
        $clean = $this->stripBidiAndControlChars(trim($email));
        $atPos = strrpos($clean, '@');
        if ($atPos === false) {
            return $clean;
        }

        $local = substr($clean, 0, $atPos);
        $domain = substr($clean, $atPos + 1);
        [$asciiDomain] = $this->normalizeIdnDomain($domain);

        return $asciiDomain !== '' ? $local . '@' . $asciiDomain : $clean;
    }

    /**
     * Validates and normalizes an outbound/envelope email address under strict RFC 5321/5322 rules
     * (`NoRFCWarningsValidation`), rejecting CRLF/NUL injection, RFC comments, quoted local parts,
     * domain literals, TLD-less hosts, and oversized labels while supporting Unicode IDN domains.
     */
    public function validateTransportEmail(string $rawEmail): ?string
    {
        if (strpbrk($rawEmail, "\r\n\0") !== false) {
            return null;
        }

        $normalized = $this->normalizeAddressForTransport($rawEmail);
        if ($normalized === '' || strlen($normalized) > self::MAX_EMAIL_OCTETS) {
            return null;
        }

        return (new EmailValidator())->isValid($normalized, new NoRFCWarningsValidation())
            ? $normalized
            : null;
    }

    /**
     * Checks whether an email address passes strict transport-safe RFC validation.
     */
    public function isValidTransportEmail(string $rawEmail): bool
    {
        return $this->validateTransportEmail($rawEmail) !== null;
    }

    /**
     * Returns `null` when valid, or a diagnostic human-readable RFC failure reason for logging.
     */
    public function describeInvalidTransportEmail(string $rawEmail): ?string
    {
        if (strpbrk($rawEmail, "\r\n\0") !== false) {
            return 'Control or CRLF character detected.';
        }

        $normalized = $this->normalizeAddressForTransport($rawEmail);
        if ($normalized === '' || strlen($normalized) > self::MAX_EMAIL_OCTETS) {
            return 'Empty or oversized email address.';
        }

        $validator = new EmailValidator();

        return $validator->isValid($normalized, new NoRFCWarningsValidation())
            ? null
            : ($validator->getError()?->description() ?? 'RFC 5321/5322 validation failed.');
    }

    /**
     * @return array{0: string, 1: string} [displayName, emailAddress]
     */
    private function splitDisplayNameAndEmail(string $header): array
    {
        if (preg_match('/^(.*?)<([^>]+)>/u', $header, $m) === 1) {
            $name = trim($m[1], " \t\"'");
            return [$name, strtolower(trim($m[2]))];
        }

        return ['', strtolower(trim($header, " \t<>\"'"))];
    }

    private function extractDomain(string $email): string
    {
        $atPos = strrpos($email, '@');
        return $atPos !== false ? substr($email, $atPos + 1) : '';
    }

    private function detectHomographDomain(string $asciiDomain, string $unicodeDomain): bool
    {
        if ($asciiDomain === '' || $unicodeDomain === '') {
            return false;
        }

        foreach (explode('.', $unicodeDomain) as $label) {
            if ($label !== '' && $this->isHomographLabel($label)) {
                return true;
            }
        }

        return false;
    }

    private function isHomographLabel(string $label): bool
    {
        $hasLatin = preg_match('/\p{Latin}/u', $label) === 1;
        $hasConfusableScript = preg_match(
            '/[\p{Cyrillic}\p{Greek}\p{Armenian}\p{Hebrew}\p{Arabic}]/u',
            $label
        ) === 1;
        if ($hasLatin && $hasConfusableScript) {
            return true;
        }
        if (class_exists(Spoofchecker::class) && preg_match('/[^\x20-\x7E]/', $label) === 1) {
            $checker = new Spoofchecker();
            $checker->setChecks(
                Spoofchecker::MIXED_SCRIPT_CONFUSABLE
                | Spoofchecker::WHOLE_SCRIPT_CONFUSABLE
                | Spoofchecker::INVISIBLE
            );
            return $checker->isSuspicious($label);
        }

        return false;
    }

    private function hasDisplayNameEmailSpoof(string $displayName, string $actualEmail): bool
    {
        if ($displayName === '' || $actualEmail === '') {
            return false;
        }

        if (preg_match('/([a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,})/i', $displayName, $m) !== 1) {
            return false;
        }

        return strtolower($m[1]) !== strtolower($actualEmail);
    }

    /**
     * @param list<string> $replyToHeaders
     */
    private function hasReplyToDomainMismatch(string $fromAsciiDomain, array $replyToHeaders): bool
    {
        if ($fromAsciiDomain === '' || $replyToHeaders === []) {
            return false;
        }

        $fromOrg = $this->registrableBase($fromAsciiDomain);
        foreach ($replyToHeaders as $rawReplyTo) {
            [, $replyEmail] = $this->splitDisplayNameAndEmail($this->stripBidiAndControlChars($rawReplyTo));
            [$replyAscii] = $this->normalizeIdnDomain($this->extractDomain($replyEmail));
            if ($replyAscii !== '' && $this->registrableBase($replyAscii) !== $fromOrg) {
                return true;
            }
        }

        return false;
    }

    private function registrableBase(string $domain): string
    {
        $parts = explode('.', strtolower($domain));
        $count = count($parts);
        if ($count <= 2) {
            return strtolower($domain);
        }

        $secondLevelTlds = ['com', 'co', 'net', 'org', 'gov', 'edu', 'ac', 'mil', 'waw', 'biz', 'info'];
        if (in_array($parts[$count - 2], $secondLevelTlds, true) && strlen($parts[$count - 1]) === 2) {
            return implode('.', array_slice($parts, -3));
        }

        return implode('.', array_slice($parts, -2));
    }
}
