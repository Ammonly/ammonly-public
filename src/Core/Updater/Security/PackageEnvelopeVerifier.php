<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\PackageEnvelopeVerifierInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\Algorithm\SignatureAlgorithmRegistry;

/**
 * Pre-extraction package envelope verifier for update and hotfix ZIP archives.
 *
 * Supports both detached `.zip.sig` files and embedded PKZIP End-of-Central-Directory (EOCD) footer
 * envelopes (`AMMONLY-ENVELOPE-v1:`), verifying raw `.zip` bytes BEFORE `ZipArchive` parses entries.
 *
 * @package App\Core\Updater\Security
 */
final class PackageEnvelopeVerifier implements PackageEnvelopeVerifierInterface
{
    public const string EMBEDDED_COMMENT_PREFIX = 'AMMONLY-ENVELOPE-v1:';
    private const string EOCD_MAGIC = "\x50\x4b\x05\x06";
    private const int MAX_EOCD_SCAN_BYTES = 65_557;

    public function __construct(
        private readonly ?SignatureAlgorithmRegistry $registry = null,
        private readonly ?string $simulatedNow = null,
    ) {
    }

    public function verifyEnvelope(
        string $zipFilePath,
        string $signatureFilePath,
        KeyRingInterface $keyRing,
        ?string $requiredKeyId = null,
    ): bool {
        $sigContent = $this->readReadableSignature($zipFilePath, $signatureFilePath);
        $parsedEnvelope = $sigContent !== null ? $this->parseEnvelopeContent($sigContent) : null;
        if ($parsedEnvelope === null) {
            return false;
        }

        return $this->verifyEnvelopeData(
            $zipFilePath,
            $parsedEnvelope['signature'],
            $requiredKeyId ?? $parsedEnvelope['key_id'],
            $keyRing,
            $parsedEnvelope['algorithm'],
            $parsedEnvelope['sha256']
        );
    }

    /**
     * @param list<string> $allowedRoles
     */
    public function verifyEnvelopeData(
        string $zipFilePath,
        string $signatureBase64,
        string $keyId,
        KeyRingInterface $keyRing,
        ?string $algorithm = null,
        ?string $expectedSha256 = null,
        array $allowedRoles = [KeyRingEntryDto::ROLE_RELEASE],
    ): bool {
        $isReadableZip = !is_link($zipFilePath) && is_file($zipFilePath) && is_readable($zipFilePath);
        $actualSha256 = $isReadableZip ? hash_file('sha256', $zipFilePath) : false;

        return is_string($actualSha256) && $this->verifyDigestAgainstKeyRing(
            $actualSha256,
            $signatureBase64,
            $keyId,
            $keyRing,
            $algorithm,
            $expectedSha256,
            $allowedRoles
        );
    }

    /**
     * Verifies an `AMMONLY-ENVELOPE-v1:` EOCD footer envelope on raw `.zip` bytes before `ZipArchive::open()`.
     *
     * Returns `null` when no embedded envelope comment is present, `true` when valid, or `false` when invalid.
     *
     * @param list<string> $allowedRoles
     */
    public function verifyEmbeddedZipEnvelope(
        string $zipFilePath,
        KeyRingInterface $keyRing,
        array $allowedRoles = [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX],
    ): ?bool {
        return match ($this->inspectEmbeddedEnvelopeStatus($zipFilePath, $keyRing, $allowedRoles)) {
            'absent' => null,
            'verified' => true,
            default => false,
        };
    }

    /**
     * Classifies raw `.zip` EOCD envelope BEFORE `ZipArchive::open()` into:
     * `'absent'`, `'verified'`, `'unknown_key_digest_intact'`, or `'invalid'`.
     *
     * @param list<string> $allowedRoles
     */
    public function inspectEmbeddedEnvelopeStatus(
        string $zipFilePath,
        KeyRingInterface $keyRing,
        array $allowedRoles = [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX],
    ): string {
        if (is_link($zipFilePath) || !is_file($zipFilePath) || !is_readable($zipFilePath)) {
            return 'invalid';
        }
        $extracted = $this->extractEmbeddedEocdComment($zipFilePath);
        if ($extracted === null) {
            return 'absent';
        }
        $parsed = $this->parseEnvelopeContent($extracted['json']);
        $unsignedSha = $parsed !== null
            ? $this->computeUnsignedZipPrefixSha256($zipFilePath, $extracted['unsigned_prefix_len'])
            : null;
        $digestIntact = $parsed !== null
            && $unsignedSha !== null
            && hash_equals(strtolower($parsed['sha256']), strtolower($unsignedSha));

        return match (true) {
            !$digestIntact || $parsed === null || $unsignedSha === null => 'invalid',
            $keyRing->findKey($parsed['key_id']) === null => 'unknown_key_digest_intact',
            $this->verifyDigestAgainstKeyRing(
                $unsignedSha,
                $parsed['signature'],
                $parsed['key_id'],
                $keyRing,
                $parsed['algorithm'],
                $parsed['sha256'],
                $allowedRoles
            ) => 'verified',
            default => 'invalid',
        };
    }

    /**
     * Fails closed before `ZipArchive::open()` whenever an embedded ZIP envelope is present and invalid.
     *
     * @param list<string> $allowedRoles
     */
    public function assertValidEmbeddedEnvelopeIfPresent(
        string $zipFilePath,
        ?KeyRingInterface $keyRing,
        array $allowedRoles = [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX],
    ): void {
        if ($keyRing === null) {
            return;
        }
        if ($this->verifyEmbeddedZipEnvelope($zipFilePath, $keyRing, $allowedRoles) === false) {
            throw new UpdaterException(
                'Pre-extraction ZIP cryptographic envelope verification failed (tampered or untrusted archive).'
            );
        }
    }

    /**
     * Computes the SHA-256 of `$zipFilePath` with zero EOCD comment so callers can sign and embed the footer.
     */
    public static function computeUnsignedArchiveSha256(string $zipFilePath): string
    {
        $prefixLen = self::locateEocdCommentLengthOffset($zipFilePath);
        if ($prefixLen === null) {
            throw new UpdaterException('Cannot locate PKZIP End-of-Central-Directory record in archive.');
        }

        $verifier = new self();
        $digest = $verifier->computeUnsignedZipPrefixSha256($zipFilePath, $prefixLen);
        if ($digest === null) {
            throw new UpdaterException('Failed to hash unsigned ZIP archive prefix.');
        }

        return $digest;
    }

    /**
     * Embeds a signed JSON envelope into the PKZIP EOCD comment field without re-compressing entries.
     *
     * @param array{key_id: string, algorithm: string, sha256: string, signature: string} $envelope
     */
    public static function embedEnvelopeIntoZip(string $zipFilePath, array $envelope): void
    {
        $prefixLen = self::locateEocdCommentLengthOffset($zipFilePath);
        if ($prefixLen === null) {
            throw new UpdaterException('Cannot embed envelope: invalid PKZIP EOCD structure.');
        }

        $comment = self::EMBEDDED_COMMENT_PREFIX . (string) json_encode($envelope, JSON_UNESCAPED_SLASHES);
        $commentLen = strlen($comment);
        if ($commentLen > 65_535) {
            throw new UpdaterException('Embedded ZIP envelope exceeds PKZIP 65535-byte comment limit.');
        }

        $fp = @fopen($zipFilePath, 'r+b');
        if (!is_resource($fp)) {
            throw new UpdaterException('Unable to open ZIP archive for embedding cryptographic footer.');
        }
        try {
            ftruncate($fp, $prefixLen);
            fseek($fp, $prefixLen);
            fwrite($fp, pack('v', $commentLen) . $comment);
            fflush($fp);
        } finally {
            fclose($fp);
        }
    }

    /** @param list<string> $allowedRoles */
    private function verifyDigestAgainstKeyRing(
        string $actualSha256,
        string $signatureBase64,
        string $keyId,
        KeyRingInterface $keyRing,
        ?string $algorithm,
        ?string $expectedSha256,
        array $allowedRoles,
    ): bool {
        $keyEntry = $keyRing->findKey($keyId);
        $resolvedAlgo = $keyEntry !== null ? strtolower(trim($algorithm ?? $keyEntry->algorithm)) : '';
        $isEligibleKey = $keyEntry !== null
            && !$keyEntry->isRevoked()
            && $keyEntry->isActive()
            && in_array($keyEntry->role, $allowedRoles, true)
            && $keyEntry->isTimeValid($this->simulatedNow)
            && $resolvedAlgo === strtolower(trim($keyEntry->algorithm));

        $handler = $isEligibleKey ? ($this->registry ?? new SignatureAlgorithmRegistry())->find($resolvedAlgo) : null;
        if (
            $keyEntry === null
            || $handler === null
            || ($expectedSha256 !== null && !hash_equals(strtolower($expectedSha256), strtolower($actualSha256)))
        ) {
            return false;
        }

        if ($handler->verify($actualSha256, $signatureBase64, $keyEntry->publicKey)) {
            return true;
        }
        $binaryDigest = hex2bin($actualSha256);

        return $binaryDigest !== false && $handler->verify($binaryDigest, $signatureBase64, $keyEntry->publicKey);
    }

    /** @return array{json: string, unsigned_prefix_len: int}|null */
    private function extractEmbeddedEocdComment(string $zipFilePath): ?array
    {
        $eocd = self::readEocdRecord($zipFilePath);
        if ($eocd === null || !str_starts_with($eocd['comment'], self::EMBEDDED_COMMENT_PREFIX)) {
            return null;
        }

        return [
            'json'                => trim(substr($eocd['comment'], strlen(self::EMBEDDED_COMMENT_PREFIX))),
            'unsigned_prefix_len' => $eocd['unsigned_prefix_len'],
        ];
    }

    private static function locateEocdCommentLengthOffset(string $zipFilePath): ?int
    {
        if (is_link($zipFilePath) || !is_file($zipFilePath) || !is_readable($zipFilePath)) {
            return null;
        }
        $eocd = self::readEocdRecord($zipFilePath);

        return $eocd !== null ? $eocd['unsigned_prefix_len'] : null;
    }

    /** @return array{unsigned_prefix_len: int, comment: string}|null */
    private static function readEocdRecord(string $zipFilePath): ?array
    {
        $fileSize = @filesize($zipFilePath);
        $fp = is_int($fileSize) && $fileSize >= 22 ? @fopen($zipFilePath, 'rb') : false;
        if (!is_int($fileSize) || !is_resource($fp)) {
            return null;
        }
        $readLen = min($fileSize, self::MAX_EOCD_SCAN_BYTES);
        try {
            fseek($fp, $fileSize - $readLen);
            $tail = (string) fread($fp, $readLen);
        } finally {
            fclose($fp);
        }

        $tailLen = strlen($tail);
        for ($pos = $tailLen - 22; $pos >= 0; $pos--) {
            if (substr($tail, $pos, 4) !== self::EOCD_MAGIC) {
                continue;
            }
            $unpacked = unpack('vlen', substr($tail, $pos + 20, 2));
            $commentLen = is_array($unpacked) ? (int) ($unpacked['len'] ?? -1) : -1;
            if ($pos + 22 + $commentLen === $tailLen) {
                return [
                    'unsigned_prefix_len' => ($fileSize - $tailLen) + $pos + 20,
                    'comment'             => $commentLen > 0 ? substr($tail, $pos + 22, $commentLen) : '',
                ];
            }
        }

        return null;
    }

    private function computeUnsignedZipPrefixSha256(string $zipFilePath, int $prefixLen): ?string
    {
        $fp = @fopen($zipFilePath, 'rb');
        if (!is_resource($fp)) {
            return null;
        }
        $ctx = hash_init('sha256');
        $remaining = $prefixLen;
        $aborted = false;
        try {
            while ($remaining > 0 && !feof($fp)) {
                $chunk = fread($fp, min(65_536, $remaining));
                if ($chunk === false || $chunk === '') {
                    $aborted = true;
                    break;
                }
                hash_update($ctx, $chunk);
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($fp);
        }
        if ($aborted || $remaining !== 0) {
            return null;
        }
        hash_update($ctx, "\x00\x00");

        return hash_final($ctx);
    }

    private function readReadableSignature(string $zipFilePath, string $signatureFilePath): ?string
    {
        if (
            is_link($zipFilePath)
            || !is_file($zipFilePath)
            || !is_readable($zipFilePath)
            || is_link($signatureFilePath)
            || !is_file($signatureFilePath)
            || !is_readable($signatureFilePath)
        ) {
            return null;
        }

        $sigContent = file_get_contents($signatureFilePath);
        $trimmed = $sigContent !== false ? trim($sigContent) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    /** @return array{key_id: string, algorithm: string, signature: string, sha256: string}|null */
    private function parseEnvelopeContent(string $content): ?array
    {
        if (!str_starts_with($content, '{')) {
            return null;
        }

        /** @var array<string, mixed>|null $data */
        $data = json_decode($content, true);
        $sha256 = is_array($data) && is_string($data['sha256'] ?? null) ? trim($data['sha256']) : '';
        if (
            !is_array($data)
            || !is_string($data['signature'] ?? null)
            || trim($data['signature']) === ''
            || !is_string($data['key_id'] ?? null)
            || trim($data['key_id']) === ''
            || preg_match('/^[a-fA-F\d]{64}$/', $sha256) !== 1
        ) {
            return null;
        }

        return [
            'key_id'    => trim($data['key_id']),
            'algorithm' => strtolower(trim((string) ($data['algorithm'] ?? 'ed25519'))),
            'signature' => trim($data['signature']),
            'sha256'    => $sha256,
        ];
    }
}
