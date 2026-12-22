<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Stateless checksum validators and canonical normalizers for national, commercial, and GS1 identifiers:
 * PESEL (mod-10 + calendar date), REGON (9/14-digit mod-11), KRS (10-digit), Polish ID card (mod-10),
 * EAN-13 (GS1 mod-10), and Luhn (mod-10).
 *
 * @package App\Shared\Domain\Validation
 */
final readonly class PolishNationalIdValidator
{
    /** @var list<int> */
    private const array PESEL_WEIGHTS = [1, 3, 7, 9, 1, 3, 7, 9, 1, 3];

    /** @var list<int> */
    private const array REGON9_WEIGHTS = [8, 9, 2, 3, 4, 5, 6, 7];

    /** @var list<int> */
    private const array REGON14_WEIGHTS = [2, 4, 8, 5, 0, 9, 7, 3, 6, 1, 2, 4, 8];

    /** @var list<int> */
    private const array ID_CARD_WEIGHTS = [7, 3, 1, 0, 7, 3, 1, 7, 3];

    public static function isValidPesel(string $raw): bool
    {
        return self::normalizePesel($raw) !== null;
    }

    public static function normalizePesel(string $raw): ?string
    {
        $clean = self::stripSeparators($raw);
        if ($clean === null || preg_match('/^\d{11}$/', $clean) !== 1) {
            return null;
        }

        if (!self::hasValidPeselBirthDate($clean)) {
            return null;
        }

        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += ((int) $clean[$i]) * self::PESEL_WEIGHTS[$i];
        }
        $checkDigit = (10 - ($sum % 10)) % 10;

        return $checkDigit === (int) $clean[10] ? $clean : null;
    }

    public static function isValidRegon(string $raw): bool
    {
        return self::normalizeRegon($raw) !== null;
    }

    public static function normalizeRegon(string $raw): ?string
    {
        $clean = self::stripSeparators($raw);
        if ($clean === null || preg_match('/^(?:\d{9}|\d{14})$/', $clean) !== 1 || preg_match('/^0+$/', $clean) === 1) {
            return null;
        }

        $baseOk = self::verifyModulo11CheckDigit(substr($clean, 0, 9), self::REGON9_WEIGHTS);
        $extOk = strlen($clean) !== 14 || self::verifyModulo11CheckDigit($clean, self::REGON14_WEIGHTS);

        return ($baseOk && $extOk) ? $clean : null;
    }

    public static function isValidKrs(string $raw): bool
    {
        return self::normalizeKrs($raw) !== null;
    }

    public static function normalizeKrs(string $raw): ?string
    {
        $clean = self::stripSeparators($raw);
        if ($clean === null) {
            return null;
        }
        if (str_starts_with(strtoupper($clean), 'KRS')) {
            $clean = substr($clean, 3);
        }

        return (preg_match('/^\d{10}$/', $clean) === 1 && $clean !== '0000000000') ? $clean : null;
    }

    public static function isValidPolishIdCard(string $raw): bool
    {
        return self::normalizePolishIdCard($raw) !== null;
    }

    public static function normalizePolishIdCard(string $raw): ?string
    {
        $clean = self::stripSeparators($raw);
        if ($clean === null) {
            return null;
        }
        $upper = strtoupper($clean);
        if (preg_match('/^[A-Z]{3}\d{6}$/', $upper) !== 1) {
            return null;
        }

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $val = $i < 3 ? (ord($upper[$i]) - 55) : ((int) $upper[$i]);
            $sum += $val * self::ID_CARD_WEIGHTS[$i];
        }

        return ($sum % 10) === (int) $upper[3] ? $upper : null;
    }

    public static function isValidEan13(string $raw): bool
    {
        return self::normalizeEan13($raw) !== null;
    }

    public static function normalizeEan13(string $raw): ?string
    {
        $clean = self::stripSeparators($raw);
        if ($clean === null || preg_match('/^\d{13}$/', $clean) !== 1 || $clean === '0000000000000') {
            return null;
        }

        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += ((int) $clean[$i]) * (($i % 2 === 0) ? 1 : 3);
        }
        $checkDigit = (10 - ($sum % 10)) % 10;

        return $checkDigit === (int) $clean[12] ? $clean : null;
    }

    public static function isValidLuhn(string $raw): bool
    {
        return self::normalizeLuhn($raw) !== null;
    }

    public static function normalizeLuhn(string $raw): ?string
    {
        $clean = self::stripSeparators($raw);
        if ($clean === null || preg_match('/^\d{6,32}$/', $clean) !== 1 || preg_match('/^0+$/', $clean) === 1) {
            return null;
        }

        $sum = 0;
        $double = false;
        for ($i = strlen($clean) - 1; $i >= 0; $i--) {
            $digit = (int) $clean[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = !$double;
        }

        return ($sum % 10) === 0 ? $clean : null;
    }

    private static function stripSeparators(string $raw): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            return null;
        }

        return (string) preg_replace('/[\s\-]/', '', trim($raw));
    }

    private static function hasValidPeselBirthDate(string $digits): bool
    {
        $yy = (int) substr($digits, 0, 2);
        $mmRaw = (int) substr($digits, 2, 2);
        $dd = (int) substr($digits, 4, 2);

        [$century, $month] = match (true) {
            $mmRaw >= 81 && $mmRaw <= 92 => [1800, $mmRaw - 80],
            $mmRaw >= 1 && $mmRaw <= 12  => [1900, $mmRaw],
            $mmRaw >= 21 && $mmRaw <= 32 => [2000, $mmRaw - 20],
            $mmRaw >= 41 && $mmRaw <= 52 => [2100, $mmRaw - 40],
            $mmRaw >= 61 && $mmRaw <= 72 => [2200, $mmRaw - 60],
            default                      => [0, 0],
        };

        return $century > 0 && checkdate($month, $dd, $century + $yy);
    }

    /**
     * @param list<int> $weights
     */
    private static function verifyModulo11CheckDigit(string $digits, array $weights): bool
    {
        $count = count($weights);
        $sum = 0;
        for ($i = 0; $i < $count; $i++) {
            $sum += ((int) $digits[$i]) * $weights[$i];
        }
        $check = ($sum % 11) % 10;

        return $check === (int) $digits[$count];
    }
}
