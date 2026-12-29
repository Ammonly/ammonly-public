<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Applies a Grace Window self-service patch to the billing identity (`vat_id`, `company_name`) of an order.
 *
 * The tax treatment of an order (reverse charge, export, VIES consultation) is decided at checkout for one specific
 * buyer. Once such a decision exists the buyer identity is frozen: swapping the VAT ID afterwards would issue an
 * invoice for another taxpayer under the original `0%` rate and VIES consultation number.
 */
final readonly class CmsGraceBillingIdentityGuard
{
    /**
     * @param array<string, mixed>  $billing Current billing address payload.
     * @param array<string, string> $patch   Raw customer patch.
     * @param array<string, mixed>  $order   Locked order row (`total_net`, `total_tax`, `vies_consultation_number`).
     * @return array<string, mixed>
     */
    public static function applyPatch(array $billing, array $patch, array $order): array
    {
        $next = $billing;
        if (isset($patch['vat_id']) && trim($patch['vat_id']) !== '') {
            $cleanVat = strtoupper((string) preg_replace('/[^a-zA-Z0-9]/', '', $patch['vat_id']));
            self::assertValidPolishNipIfApplicable($cleanVat);
            $next['vat_id'] = $cleanVat;
        }
        if (isset($patch['company_name']) && trim($patch['company_name']) !== '') {
            $next['company_name'] = CmsInputSanitizer::sanitizeText($patch['company_name'], 255);
        }
        $changed = self::normalize($next['vat_id'] ?? '') !== self::normalize($billing['vat_id'] ?? '')
            || trim((string) ($next['company_name'] ?? '')) !== trim((string) ($billing['company_name'] ?? ''));
        if ($changed && self::isTaxTreatmentDecided($order)) {
            throw new InvalidArgumentException(
                'Company tax details cannot be changed on a reverse-charge or tax-exempt order.'
            );
        }

        return $next;
    }

    /** @param array<string, mixed> $order */
    public static function isTaxTreatmentDecided(array $order): bool
    {
        return trim((string) ($order['vies_consultation_number'] ?? '')) !== ''
            || CmsGraceAddonPriceResolver::isZeroTaxOrder($order);
    }

    private static function normalize(mixed $vatId): string
    {
        return strtoupper((string) preg_replace('/[^a-zA-Z0-9]/', '', (string) $vatId));
    }

    private static function assertValidPolishNipIfApplicable(string $cleanVat): void
    {
        $digits = str_starts_with($cleanVat, 'PL') ? substr($cleanVat, 2) : $cleanVat;
        if (preg_match('/^\d{10}$/', $digits) !== 1) {
            return;
        }
        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $digits[$i]) * $weights[$i];
        }
        if (($sum % 11) === 10 || ($sum % 11) !== (int) $digits[9]) {
            throw new InvalidArgumentException('Invalid Polish NIP checksum.');
        }
    }
}
