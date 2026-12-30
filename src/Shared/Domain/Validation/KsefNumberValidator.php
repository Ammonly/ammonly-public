<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Validates and generates 35-character KSeF 2.0 invoice numbers (`NIP-RRRRMMDD-FFFFFFFFFFFF-FF`)
 * using the official Ministry of Finance CRC-8 checksum (`polynomial = 0x07`, `init = 0x00`).
 */
final readonly class KsefNumberValidator
{
    public const int EXPECTED_LENGTH = 35;
    private const int DATA_PREFIX_LENGTH = 32;
    private const string FORMAT_PATTERN = '/^(\d{10})-(\d{8})-([\dA-F]{12})-([\dA-F]{2})$/';

    /**
     * Computes the uppercase 2-hex-character CRC-8 (`0x07`, init `0x00`) checksum over UTF-8 bytes.
     */
    public static function calculateCrc8Hex(string $input): string
    {
        $crc = 0x00;
        $length = strlen($input);
        for ($idx = 0; $idx < $length; $idx++) {
            $crc ^= ord($input[$idx]);
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = (($crc & 0x80) !== 0)
                    ? ((($crc << 1) ^ 0x07) & 0xFF)
                    : (($crc << 1) & 0xFF);
            }
        }

        return sprintf('%02X', $crc);
    }

    /**
     * Validates a 35-character KSeF reference number structure, calendar date, and CRC-8 checksum.
     */
    public static function isValid(string $ksefNumber): bool
    {
        $normalized = strtoupper(trim($ksefNumber));
        if (
            strlen($normalized) !== self::EXPECTED_LENGTH
            || preg_match(self::FORMAT_PATTERN, $normalized, $matches) !== 1
        ) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat('!Ymd', $matches[2]);
        if ($date === false || $date->format('Ymd') !== $matches[2]) {
            return false;
        }

        $dataPrefix = substr($normalized, 0, self::DATA_PREFIX_LENGTH);

        return hash_equals(self::calculateCrc8Hex($dataPrefix), $matches[4]);
    }

    /**
     * Builds a canonical 35-character KSeF number with a valid CRC-8 suffix.
     */
    public static function generate(string $sellerNip, string $ymd, string $technicalHex12): string
    {
        $digits = (string) preg_replace('/\D/', '', $sellerNip);
        $cleanNip = str_pad(substr($digits, 0, 10), 10, '0');
        $cleanDate = (string) preg_replace('/\D/', '', $ymd);
        if (strlen($cleanDate) !== 8) {
            throw new InvalidArgumentException('KSeF date segment must be an 8-digit YYYYMMDD string.');
        }

        $cleanHex = strtoupper((string) preg_replace('/[^\dA-Fa-f]/', '', $technicalHex12));
        $paddedHex = str_pad(substr($cleanHex, 0, 12), 12, '0', STR_PAD_LEFT);
        $dataPrefix = sprintf('%s-%s-%s', $cleanNip, $cleanDate, $paddedHex);

        return $dataPrefix . '-' . self::calculateCrc8Hex($dataPrefix);
    }
}
