<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Generates and verifies unique Windows 11-inspired 25-character tier installation serial numbers (`5x5` blocks).
 *
 * Format: `AMN<T>X-XXXXX-XXXXX-XXXXX-XXXXC` (29 chars with hyphens), where `<T>` encodes the installed tier
 * (`P` = Panel, `H` = Helpdesk, `C` = CRM, `S` = Shop) over an unambiguous 32-character alphabet (excluding
 * `0`, `O`, `1`, `I`), followed by 19 CSPRNG+timestamp symbols (95 bits) and a 2-char HMAC-SHA256 check code.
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

    /**
     * Generates a cryptographically unique, tier-aware checksummed `5x5` installation serial number.
     *
     * @param string|null $tierProfile Optional tier profile (`panel`, `helpdesk`, `crm`, `shop`) or prefix.
     * @param int|null    $timestampMs Optional UNIX timestamp in milliseconds for deterministic clock mixing.
     */
    public function generate(?string $tierProfile = null, ?int $timestampMs = null): string
    {
        $tierChar = $this->resolveTierCodeChar($tierProfile);
        $clockMs = $timestampMs ?? (int) round(microtime(true) * 1000);
        $randomBytes = random_bytes(16);

        $clockBytes = pack('N', $clockMs & 0xFFFFFFFF);
        $entropyPool = ($clockBytes ^ substr($randomBytes, 0, 4)) . substr($randomBytes, 4);

        $body19 = substr($this->encodeTwentyBase32Chars($entropyPool), 0, 19);
        $payload23 = self::PREFIX . $tierChar . $body19;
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
     * Extracts the tier profile (`panel`, `helpdesk`, `crm`, `shop`) encoded in a valid serial number, if recognized.
     */
    public function resolveTierFromSerial(string $serial): ?string
    {
        if (!$this->isValid($serial)) {
            return null;
        }

        return match (strtoupper(trim($serial))[3] ?? '') {
            'P'     => 'panel',
            'H'     => 'helpdesk',
            'C'     => 'crm',
            'S'     => 'shop',
            default => null,
        };
    }

    private function resolveTierCodeChar(?string $tierOrPrefix): string
    {
        $norm = strtolower(rtrim(trim((string) $tierOrPrefix), '_'));

        return match ($norm) {
            'h', 'helpdesk' => 'H',
            'c', 'crm'      => 'C',
            's', 'shop'     => 'S',
            default         => 'P',
        };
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
