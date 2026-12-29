<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical VAT rate tier / tax category used for domestic classification and EU OSS destination mapping.
 */
enum TaxRateClass: string
{
    case STANDARD = 'standard';
    case REDUCED = 'reduced';
    case SUPER_REDUCED = 'super_reduced';
    case PARKING = 'parking';
    case ZERO = 'zero';
    case EXEMPT = 'exempt';

    public static function tryNormalize(?string $raw): ?self
    {
        if ($raw === null) {
            return null;
        }
        $key = strtolower(trim($raw));
        if ($key === '') {
            return null;
        }

        return match ($key) {
            'standard', 'std' => self::STANDARD,
            'reduced', 'reduced_1', 'reduced1', 'red' => self::REDUCED,
            'super_reduced', 'super-reduced', 'reduced_2', 'reduced2', 'super' => self::SUPER_REDUCED,
            'parking', 'park' => self::PARKING,
            'zero', 'zero_rated', 'zero-rated' => self::ZERO,
            'exempt', 'zw' => self::EXEMPT,
            default => null,
        };
    }

    public static function normalize(?string $raw): self
    {
        return self::tryNormalize($raw) ?? self::STANDARD;
    }

    public function isNonTaxableInOss(): bool
    {
        return $this === self::ZERO || $this === self::EXEMPT;
    }

    /**
     * Ordered EU OSS rate-tier fallback chain when a destination state lacks a narrower reduced bracket.
     *
     * @return list<self>
     */
    public function ossFallbackChain(): array
    {
        return match ($this) {
            self::SUPER_REDUCED => [self::SUPER_REDUCED, self::REDUCED, self::STANDARD],
            self::PARKING => [self::PARKING, self::REDUCED, self::STANDARD],
            self::REDUCED => [self::REDUCED, self::STANDARD],
            self::STANDARD => [self::STANDARD],
            self::ZERO => [self::ZERO, self::STANDARD],
            self::EXEMPT => [self::EXEMPT, self::STANDARD],
        };
    }

    public function ossCodeSuffix(): string
    {
        return match ($this) {
            self::STANDARD => '',
            self::REDUCED => '_RED',
            self::SUPER_REDUCED => '_SUPER',
            self::PARKING => '_PARK',
            self::ZERO => '_ZERO',
            self::EXEMPT => '_EXEMPT',
        };
    }
}
