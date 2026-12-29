<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Generates and verifies unique Windows 11-inspired 25-character tier installation serial numbers (`5x5` blocks).
 *
 * Encodes built-in tiers (`1 => P`, `2 => W`, `3 => C`) in single-character format and arbitrary tiers
 * (`id >= 4`, up to `32,767`, including `10`, `100`, `10000`) via `'T'` + 3 Base32 tier-ID symbols,
 * followed by CSPRNG+timestamp entropy symbols and a 2-char HMAC-SHA256 check code.
 *
 * @package App\Core\Updater\Domain\Service
 */
final readonly class SystemSerialNumberGenerator
{
    public const string SETTING_KEY = 'system_serial_number';
    public const string PREFIX = 'AMN';
    public const string ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const string CHECKSUM_CONTEXT = 'AMMONLY-SYSTEM-SERIAL-V1';
    private const string CANONICAL_REGEX = '/\AAMN[2-9A-HJ-NP-Z]{2}(?:-[2-9A-HJ-NP-Z]{5}){4}\z/';
    private const int MAX_EXTENDED_TIER_ID = 32767;

    /**
     * Generates a cryptographically unique, tier-aware checksummed `5x5` installation serial number.
     */
    public function generate(?string $tierProfile = null, ?int $timestampMs = null): string
    {
        $tierId = $this->resolveTierId($tierProfile);
        $tierHeader = $this->encodeTierHeader($tierId);
        $clockMs = $timestampMs ?? (int) round(microtime(true) * 1000);
        $randomBytes = random_bytes(16);

        $clockBytes = pack('N', $clockMs & 0xFFFFFFFF);
        $entropyPool = ($clockBytes ^ substr($randomBytes, 0, 4)) . substr($randomBytes, 4);

        $entropyLen = 20 - strlen($tierHeader);
        $body = substr($this->encodeTwentyBase32Chars($entropyPool), 0, $entropyLen);
        $payload23 = self::PREFIX . $tierHeader . $body;
        $check2 = $this->computeTwoCharChecksum($payload23);
        $raw25 = $payload23 . $check2;

        return implode('-', str_split($raw25, 5));
    }

    /**
     * Verifies canonical `5x5` format, unambiguous alphabet membership, and constant-time checksum parity.
     */
    public function isValid(string $serial): bool
    {
        $normalized = strtoupper(trim($serial));
        if (preg_match(self::CANONICAL_REGEX, $normalized) !== 1) {
            return false;
        }

        $compact = str_replace('-', '', $normalized);
        $payload23 = substr($compact, 0, 23);
        $providedCheck = substr($compact, 23, 2);
        $expectedCheck = $this->computeTwoCharChecksum($payload23);

        return hash_equals($expectedCheck, $providedCheck);
    }

    /**
     * Extracts the tier slug (`panel`, `workspace`, `cms`, or custom tier `id = 4..32767`) encoded in a valid serial.
     */
    public function resolveTierFromSerial(string $serial): ?string
    {
        if (!$this->isValid($serial)) {
            return null;
        }
        $compact = str_replace('-', '', strtoupper(trim($serial)));
        $tag = $compact[3] ?? '';
        if ($tag === 'T') {
            $decodedId = $this->decodeThreeCharBase32Int(substr($compact, 4, 3));

            return $decodedId >= 1 ? (TierRegistry::findById($decodedId)->name ?? ('t' . $decodedId)) : null;
        }

        return match ($tag) {
            'P'     => TierRegistry::findById(1)->name ?? 'panel',
            'W'     => TierRegistry::findById(2)->name ?? 'workspace',
            'C'     => TierRegistry::findById(3)->name ?? 'cms',
            default => null,
        };
    }

    private function resolveTierId(?string $tierOrPrefix): int
    {
        $raw = strtolower(trim((string) $tierOrPrefix));
        $fallback = AppTier::controlPlane()->tierId();
        if ($raw === '') {
            return $fallback;
        }
        $byProfile = AppTier::tryFromProfile($raw) ?? AppTier::tryFromPrefix($raw);
        if ($byProfile !== null) {
            return $byProfile->tierId();
        }

        return preg_match('/^t?([1-9]\d*)_?$/', $raw, $m) === 1 ? (int) $m[1] : $fallback;
    }

    private function encodeTierHeader(int $tierId): string
    {
        return match ($tierId) {
            1       => 'P',
            2       => 'W',
            3       => 'C',
            default => 'T' . $this->encodeThreeCharBase32Int(min(self::MAX_EXTENDED_TIER_ID, max(1, $tierId))),
        };
    }

    private function encodeThreeCharBase32Int(int $value): string
    {
        $alphabet = self::ALPHABET;

        return $alphabet[($value >> 10) & 0x1F]
            . $alphabet[($value >> 5) & 0x1F]
            . $alphabet[$value & 0x1F];
    }

    private function decodeThreeCharBase32Int(string $chars): int
    {
        if (strlen($chars) !== 3) {
            return 0;
        }
        $p0 = strpos(self::ALPHABET, $chars[0]);
        $p1 = strpos(self::ALPHABET, $chars[1]);
        $p2 = strpos(self::ALPHABET, $chars[2]);
        if ($p0 === false || $p1 === false || $p2 === false) {
            return 0;
        }

        return ($p0 << 10) | ($p1 << 5) | $p2;
    }

    private function encodeTwentyBase32Chars(string $bytes16): string
    {
        $alphabet = self::ALPHABET;
        $bitBuffer = 0;
        $bitsAvailable = 0;
        $output = '';
        $byteIndex = 0;

        while (strlen($output) < 20) {
            if ($bitsAvailable < 5) {
                $bitBuffer = ($bitBuffer << 8) | ord($bytes16[$byteIndex]);
                $byteIndex++;
                $bitsAvailable += 8;
            }
            $bitsAvailable -= 5;
            $symbolIndex = ($bitBuffer >> $bitsAvailable) & 0x1F;
            $output .= $alphabet[$symbolIndex];
        }

        return $output;
    }

    private function computeTwoCharChecksum(string $payload23): string
    {
        $digest = hash_hmac('sha256', $payload23, self::CHECKSUM_CONTEXT, true);
        $tenBits = ((ord($digest[0]) << 2) | (ord($digest[1]) >> 6)) & 0x3FF;
        $alphabet = self::ALPHABET;

        return $alphabet[($tenBits >> 5) & 0x1F] . $alphabet[$tenBits & 0x1F];
    }
}
