<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailSenderException;
use InvalidArgumentException;

/**
 * Corporate S/MIME Cryptographic Service (`ext-openssl` PKCS#7 / CMS).
 *
 * Supports detached signature verification (`multipart/signed` / `smime.p7s`),
 * envelope decryption (`application/pkcs7-mime` / `smime.p7m`), and outbound
 * signing & AES-256-CBC encryption using isolated `0600` temporary files.
 */
final readonly class SmimeCryptoService
{
    /**
     * Verifies an incoming S/MIME signed RFC 5322 message.
     *
     * @return array{
     *     verified: bool,
     *     integrityValid: bool,
     *     emailMatchesFrom: bool,
     *     signerEmail: ?string,
     *     signerCn: ?string,
     *     signerCertPem: ?string,
     *     badge: string,
     *     label: string
     * }
     */
    public function verifySignedMessage(
        string $rawMime,
        ?string $caBundlePath = null,
        ?string $expectedFromEmail = null,
    ): array {
        if (trim($rawMime) === '' || !function_exists('openssl_pkcs7_verify')) {
            return $this->buildUnverifiedResult('S/MIME signature could not be verified');
        }

        $inFile = $this->createSecureTempFile($this->normalizeCrlf($rawMime));
        $certOut = $this->createSecureTempFile('');
        try {
            $trustedOk = $caBundlePath !== null && is_file($caBundlePath)
                ? (@openssl_pkcs7_verify($inFile, 0, $certOut, [$caBundlePath]) === true)
                : (@openssl_pkcs7_verify($inFile, 0, $certOut) === true);

            $integrityOk = $trustedOk || (@openssl_pkcs7_verify($inFile, PKCS7_NOVERIFY, $certOut) === true);
            if (!$integrityOk) {
                return $this->buildUnverifiedResult('S/MIME Invalid or Tampered Digital Signature');
            }

            $signerPem = trim((string) @file_get_contents($certOut));
            [$email, $cn, $authorizedEmails] = $this->extractCertificateIdentity($signerPem);
            $normFrom = $this->normalizeEmailForComparison($expectedFromEmail ?? '');
            $emailMatches = $normFrom === '' || in_array($normFrom, $authorizedEmails, true);
            $fullyVerified = $trustedOk && $emailMatches;
            $label = $this->resolveSignatureLabel($fullyVerified, $trustedOk, $emailMatches, $email);

            $badge = 'warning';
            if ($fullyVerified) {
                $badge = 'success';
            } elseif ($emailMatches) {
                $badge = 'info';
            }

            return [
                'verified'         => $fullyVerified,
                'integrityValid'   => true,
                'emailMatchesFrom' => $emailMatches,
                'signerEmail'      => $email,
                'signerCn'         => $cn,
                'signerCertPem'    => $signerPem !== '' ? $signerPem : null,
                'badge'            => $badge,
                'label'            => $label,
            ];
        } finally {
            $this->wipeTempFiles([$inFile, $certOut]);
        }
    }

    /**
     * Decrypts an incoming `application/pkcs7-mime` (`smime.p7m`) message into inner RFC 5322 MIME.
     */
    public function decryptMessage(
        string $rawMime,
        string $certPem,
        string $privateKeyPem,
        string $passphrase = ''
    ): ?string {
        if (trim($rawMime) === '' || trim($certPem) === '' || trim($privateKeyPem) === ''
            || !function_exists('openssl_pkcs7_decrypt')
        ) {
            return null;
        }

        $keyResource = @openssl_pkey_get_private($privateKeyPem, $passphrase);
        $certResource = @openssl_x509_read($certPem);
        if ($keyResource === false || $certResource === false) {
            return null;
        }

        $inFile = $this->createSecureTempFile($this->normalizeCrlf($rawMime));
        $outFile = $this->createSecureTempFile('');
        try {
            $ok = @openssl_pkcs7_decrypt($inFile, $outFile, $certResource, $keyResource);
            $decrypted = $ok ? @file_get_contents($outFile) : false;

            return is_string($decrypted) && trim($decrypted) !== '' ? $decrypted : null;
        } finally {
            $this->wipeTempFiles([$inFile, $outFile]);
        }
    }

    /**
     * Signs an outbound RFC 5322 MIME payload with detached PKCS#7 (`multipart/signed`).
     */
    public function signMimePayload(
        string $rawMime,
        string $certPem,
        string $privateKeyPem,
        string $passphrase = ''
    ): string {
        [$headersMap, $bodyMime] = $this->splitTopLevelEnvelopeHeaders($rawMime);
        $certResource = @openssl_x509_read($certPem);
        $keyResource = @openssl_pkey_get_private($privateKeyPem, $passphrase);
        if ($certResource === false || $keyResource === false) {
            throw new WebmailSenderException('Invalid S/MIME X.509 certificate or private key.');
        }

        $inFile = $this->createSecureTempFile($bodyMime);
        $outFile = $this->createSecureTempFile('');
        try {
            $ok = @openssl_pkcs7_sign($inFile, $outFile, $certResource, $keyResource, $headersMap, PKCS7_DETACHED);
            $signed = $ok ? @file_get_contents($outFile) : false;
            if (!is_string($signed) || trim($signed) === '') {
                throw new WebmailSenderException('OpenSSL PKCS#7 detached signing failed.');
            }

            return $this->normalizeCrlf($signed);
        } finally {
            $this->wipeTempFiles([$inFile, $outFile]);
        }
    }

    /**
     * Encrypts an outbound RFC 5322 MIME payload for one or more X.509 recipient certificates (`AES-256-CBC`).
     *
     * @param list<string> $recipientCertPems
     */
    public function encryptMimePayload(string $rawMime, array $recipientCertPems): string
    {
        $certs = [];
        foreach ($recipientCertPems as $pem) {
            $res = @openssl_x509_read($pem);
            if ($res === false) {
                throw new InvalidArgumentException('Invalid recipient S/MIME X.509 certificate.');
            }
            $certs[] = $res;
        }
        if ($certs === []) {
            throw new InvalidArgumentException('At least one recipient X.509 certificate is required.');
        }

        [$headersMap, $bodyMime] = $this->splitTopLevelEnvelopeHeaders($rawMime);
        $inFile = $this->createSecureTempFile($bodyMime);
        $outFile = $this->createSecureTempFile('');
        try {
            $cipher = defined('OPENSSL_CIPHER_AES_256_CBC') ? OPENSSL_CIPHER_AES_256_CBC : 5;
            $ok = @openssl_pkcs7_encrypt($inFile, $outFile, $certs, $headersMap, 0, $cipher);
            $encrypted = $ok ? @file_get_contents($outFile) : false;
            if (!is_string($encrypted) || trim($encrypted) === '') {
                throw new WebmailSenderException('OpenSSL PKCS#7 encryption failed.');
            }

            return $this->normalizeCrlf($encrypted);
        } finally {
            $this->wipeTempFiles([$inFile, $outFile]);
        }
    }

    /**
     * Separates outer envelope headers (`From`, `To`, `Cc`, `Subject`, `Date`, `Message-ID`, etc.)
     * from inner content (`Content-*`) as required by `openssl_pkcs7_sign` / `openssl_pkcs7_encrypt`.
     *
     * @return array{0: array<string, string>, 1: string}
     */
    private function splitTopLevelEnvelopeHeaders(string $rawMime): array
    {
        $normalized = $this->normalizeCrlf($rawMime);
        $parts = explode("\r\n\r\n", $normalized, 2);
        $rawHeaders = $parts[0] ?? '';
        $rawBody = $parts[1] ?? '';

        $unfolded = (string) preg_replace("/\r\n[ \t]+/", ' ', $rawHeaders);
        $envelope = [];
        $innerLines = [];
        foreach (explode("\r\n", $unfolded) as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }
            $name = trim(substr($line, 0, $colonPos));
            $val = trim(substr($line, $colonPos + 1));
            if (str_starts_with(strtolower($name), 'content-') || strcasecmp($name, 'mime-version') === 0) {
                $innerLines[] = $name . ': ' . $val;
            } else {
                $envelope[$name] = $val;
            }
        }

        $innerMime = ($innerLines !== [] ? implode("\r\n", $innerLines) . "\r\n\r\n" : '') . $rawBody;

        return [$envelope, $innerMime];
    }

    /** @return array{0: ?string, 1: ?string, 2: list<string>} */
    private function extractCertificateIdentity(string $certPem): array
    {
        if (trim($certPem) === '') {
            return [null, null, []];
        }
        $parsed = @openssl_x509_parse($certPem);
        if (!is_array($parsed)) {
            return [null, null, []];
        }
        $subject = is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
        $emails = self::extractAuthorizedEmailsFromParsedCert($parsed);
        $primaryEmail = $emails[0] ?? null;
        $cn = isset($subject['CN']) && is_string($subject['CN']) ? $subject['CN'] : null;

        return [$primaryEmail, $cn, $emails];
    }

    /**
     * @param array<string, mixed> $parsed
     * @return list<string>
     */
    public static function extractAuthorizedEmailsFromParsedCert(array $parsed): array
    {
        $emails = [];
        $subject = is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
        $rawSubjEmail = $subject['emailAddress'] ?? null;
        $candidates = [];
        if (is_array($rawSubjEmail)) {
            $candidates = $rawSubjEmail;
        } elseif (is_string($rawSubjEmail)) {
            $candidates = [$rawSubjEmail];
        }
        $ext = is_array($parsed['extensions'] ?? null) ? $parsed['extensions'] : [];
        $san = is_string($ext['subjectAltName'] ?? null) ? $ext['subjectAltName'] : '';
        if ($san !== '' && preg_match_all('/(?:^|,)\s*email:([^,\s]+)/i', $san, $m)) {
            $candidates = array_merge($candidates, $m[1]);
        }
        foreach ($candidates as $cand) {
            $norm = strtolower(trim((string) $cand));
            if ($norm !== '' && !in_array($norm, $emails, true)) {
                $emails[] = $norm;
            }
        }

        return $emails;
    }

    private function normalizeEmailForComparison(string $raw): string
    {
        $trimmed = trim($raw);
        if (preg_match('/<([^>]+)>/', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        return strtolower(trim($trimmed));
    }

    private function resolveSignatureLabel(
        bool $fullyVerified,
        bool $trustedOk,
        bool $emailMatches,
        ?string $email
    ): string {
        if ($fullyVerified) {
            $base = 'S/MIME Verified Digital Signature';
        } elseif (!$emailMatches) {
            $base = 'S/MIME Signer Address Mismatch';
        } else {
            $base = 'S/MIME Valid Signature (Untrusted / Corporate CA)';
        }
        if ($email !== null) {
            $base .= ' (' . $email . ')';
        }
        if ($trustedOk && !$emailMatches) {
            $base .= ' — does not match From header';
        }

        return $base;
    }

    /**
     * @return array{
     *     verified: bool,
     *     integrityValid: bool,
     *     emailMatchesFrom: bool,
     *     signerEmail: ?string,
     *     signerCn: ?string,
     *     signerCertPem: ?string,
     *     badge: string,
     *     label: string
     * }
     */
    private function buildUnverifiedResult(string $label): array
    {
        return [
            'verified'         => false,
            'integrityValid'   => false,
            'emailMatchesFrom' => false,
            'signerEmail'      => null,
            'signerCn'         => null,
            'signerCertPem'    => null,
            'badge'            => 'danger',
            'label'            => $label,
        ];
    }

    private function createSecureTempFile(string $contents): string
    {
        $tierSlug = (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolveTier()->value;
        $baseDir = dirname(__DIR__, 8) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR
            . 'runtime' . DIRECTORY_SEPARATOR . 'smime' . DIRECTORY_SEPARATOR . $tierSlug;
        \App\Shared\Infrastructure\Filesystem\SafeDirectory::ensure($baseDir, 0700);

        $path = $baseDir . DIRECTORY_SEPARATOR . 'smime_' . bin2hex(random_bytes(16)) . '.tmp';
        $prevUmask = @umask(0077);
        try {
            $handle = @fopen($path, 'xb');
            if (!is_resource($handle)) {
                throw new WebmailSenderException('Unable to allocate isolated S/MIME temporary buffer.');
            }
            if (DIRECTORY_SEPARATOR === '/') {
                @chmod($path, 0600);
            }
            try {
                if ($contents !== '') {
                    fwrite($handle, $contents);
                }
            } finally {
                fclose($handle);
            }
        } finally {
            @umask($prevUmask);
        }

        return $path;
    }

    /** @param list<string> $paths */
    private function wipeTempFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                $size = (int) @filesize($path);
                if ($size > 0 && $size <= 10485760) {
                    @file_put_contents($path, str_repeat("\0", $size));
                }
                @unlink($path);
            }
        }
    }

    private function normalizeCrlf(string $text): string
    {
        return preg_replace("/(?<!\r)\n/", "\r\n", $text) ?? $text;
    }
}
