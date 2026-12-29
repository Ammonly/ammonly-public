<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;

/**
 * Normalizes catalog tax codes (`VAT_23`, `VAT_8`, `VAT_ZW`...) and FA(3) rate tokens into
 * canonical case-sensitive `TStawkaPodatku` values and FA(3) summary bucket keys (fail-close).
 *
 * NOTE: Part of the preliminary FA(3) e-Invoicing draft skeleton; live KSeF communication remains blocked.
 */
final readonly class Fa3TaxCodeNormalizer
{
    private const string RATE_0_KR = '0 KR';
    private const string RATE_0_WDT = '0 WDT';
    private const string RATE_0_EX = '0 EX';
    private const string RATE_NP_I = 'np I';
    private const string RATE_NP_II = 'np II';
    private const string BUCKET_0_KR = '0_kr';
    private const string BUCKET_0_WDT = '0_wdt';
    private const string BUCKET_0_EX = '0_ex';
    private const string BUCKET_NP_I = 'np_i';
    private const string BUCKET_NP_II = 'np_ii';
    private const string BUCKET_TAXI = 'taxi';

    /**
     * Normalized lookup key -> [canonical TStawkaPodatku code, FA(3) summary bucket group].
     *
     * @var array<int|string, array{0: string, 1: string}>
     */
    private const array CODE_MAP = [
        '23'             => ['23', '23'],
        '23%'            => ['23', '23'],
        'VAT_23'         => ['23', '23'],
        '22'             => ['22', '23'],
        '22%'            => ['22', '23'],
        'VAT_22'         => ['22', '23'],
        '8'              => ['8', '8'],
        '8%'             => ['8', '8'],
        'VAT_8'          => ['8', '8'],
        '7'              => ['7', '8'],
        '7%'             => ['7', '8'],
        'VAT_7'          => ['7', '8'],
        '5'              => ['5', '5'],
        '5%'             => ['5', '5'],
        'VAT_5'          => ['5', '5'],
        '4'              => ['4', self::BUCKET_TAXI],
        '4%'             => ['4', self::BUCKET_TAXI],
        'VAT_4'          => ['4', self::BUCKET_TAXI],
        '3'              => ['3', self::BUCKET_TAXI],
        '3%'             => ['3', self::BUCKET_TAXI],
        'VAT_3'          => ['3', self::BUCKET_TAXI],
        '0'              => [self::RATE_0_KR, self::BUCKET_0_KR],
        '0%'             => [self::RATE_0_KR, self::BUCKET_0_KR],
        self::RATE_0_KR  => [self::RATE_0_KR, self::BUCKET_0_KR],
        '0_KR'           => [self::RATE_0_KR, self::BUCKET_0_KR],
        'VAT_0'          => [self::RATE_0_KR, self::BUCKET_0_KR],
        'VAT_0_KR'       => [self::RATE_0_KR, self::BUCKET_0_KR],
        self::RATE_0_WDT => [self::RATE_0_WDT, self::BUCKET_0_WDT],
        '0_WDT'          => [self::RATE_0_WDT, self::BUCKET_0_WDT],
        'VAT_0_WDT'      => [self::RATE_0_WDT, self::BUCKET_0_WDT],
        'WDT'            => [self::RATE_0_WDT, self::BUCKET_0_WDT],
        self::RATE_0_EX  => [self::RATE_0_EX, self::BUCKET_0_EX],
        '0_EX'           => [self::RATE_0_EX, self::BUCKET_0_EX],
        'VAT_0_EX'       => [self::RATE_0_EX, self::BUCKET_0_EX],
        'EX'             => [self::RATE_0_EX, self::BUCKET_0_EX],
        'ZW'             => ['zw', 'zw'],
        'VAT_ZW'         => ['zw', 'zw'],
        'NP'             => [self::RATE_NP_I, self::BUCKET_NP_I],
        'NP I'           => [self::RATE_NP_I, self::BUCKET_NP_I],
        'NP_I'           => [self::RATE_NP_I, self::BUCKET_NP_I],
        'VAT_NP'         => [self::RATE_NP_I, self::BUCKET_NP_I],
        'VAT_NP_I'       => [self::RATE_NP_I, self::BUCKET_NP_I],
        'NP II'          => [self::RATE_NP_II, self::BUCKET_NP_II],
        'NP_II'          => [self::RATE_NP_II, self::BUCKET_NP_II],
        'VAT_NP_II'      => [self::RATE_NP_II, self::BUCKET_NP_II],
        'OO'             => ['oo', 'oo'],
        'VAT_OO'         => ['oo', 'oo'],
    ];

    public static function toFa3RateCode(string $rawTaxCode): string
    {
        return self::resolvePair($rawTaxCode)[0];
    }

    public static function toBucketGroup(string $rawTaxCode): string
    {
        return self::resolvePair($rawTaxCode)[1];
    }

    public static function normalizeIfKnown(string $rawTaxCode): string
    {
        $key = self::canonicalLookupKey($rawTaxCode);

        return isset(self::CODE_MAP[$key]) ? self::CODE_MAP[$key][0] : trim($rawTaxCode);
    }

    /** @return array{0: string, 1: string} */
    private static function resolvePair(string $rawTaxCode): array
    {
        $key = self::canonicalLookupKey($rawTaxCode);
        if (!isset(self::CODE_MAP[$key])) {
            throw InvoiceDomainException::validationFailed([
                sprintf('unsupported_fa3_tax_code:%s', trim($rawTaxCode)),
            ]);
        }

        return self::CODE_MAP[$key];
    }

    private static function canonicalLookupKey(string $rawTaxCode): string
    {
        $normalized = (string) preg_replace('/\s+/', ' ', strtoupper(trim($rawTaxCode)));
        if (preg_match('/^(\d+)\.0+$/', $normalized, $matches) === 1) {
            return $matches[1];
        }

        return $normalized;
    }
}
