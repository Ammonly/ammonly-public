<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalizes raw DB or fallback array rows for `s_mod_shipping_methods_records` and `s_mod_payment_methods_records`.
 */
final class CmsShippingAndPaymentRowNormalizer
{
    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizeShippingRow(array $row): array
    {
        $countries = self::decodeCountryList($row['allowed_countries'] ?? $row['allowed_countries_json'] ?? null);
        $cabinets = self::decodeCabinetPrices($row['cabinet_prices'] ?? $row['cabinet_prices_json'] ?? null);
        $maxWeight = isset($row['max_weight_kg']) && $row['max_weight_kg'] !== ''
            ? round((float) $row['max_weight_kg'], 3)
            : null;
        $tpl = isset($row['tracking_url_template']) && is_string($row['tracking_url_template'])
            ? trim($row['tracking_url_template'])
            : '';
        $gross = array_key_exists('price_gross', $row)
            && (!array_key_exists('base_price_gross', $row)
                || (float) $row['price_gross'] > 0.0
                || (float) $row['base_price_gross'] <= 0.0)
            ? (float) $row['price_gross']
            : (float) ($row['base_price_gross'] ?? 0.0);
        $gross = round(max(0.0, $gross), 2);
        $rawFree = $row['free_from_gross'] ?? null;
        $freeFrom = $rawFree !== null && $rawFree !== '' && is_numeric($rawFree)
            ? round(max(0.0, (float) $rawFree), 2)
            : null;
        $delivType = strtolower(trim((string) ($row['delivery_type'] ?? 'courier')));
        $days = max(0, (int) ($row['estimated_days'] ?? $row['lead_time_days'] ?? 2));

        return [
            'code'                   => strtolower(trim((string) ($row['code'] ?? ''))),
            'carrier_code'           => trim((string) ($row['carrier_code'] ?? $delivType)),
            'carrier_name'           => trim((string) ($row['carrier_name'] ?? '')),
            'name'                   => trim((string) ($row['name'] ?? '')),
            'description'            => trim((string) ($row['description'] ?? '')),
            'delivery_type'          => $delivType,
            'allowed_countries'      => $countries,
            'price_net'              => round(max(0.0, (float) ($row['price_net'] ?? 0.0)), 2),
            'base_price_gross'       => $gross,
            'price_gross'            => $gross,
            'tax_rate'               => round(max(0.0, (float) ($row['tax_rate'] ?? 0.0)), 2),
            'free_from_gross'        => $freeFrom,
            'cabinet_prices'         => $cabinets,
            'max_weight_kg'          => $maxWeight,
            'free_shipping_eligible' => !array_key_exists('free_shipping_eligible', $row)
                || !empty($row['free_shipping_eligible']),
            'requires_locker'        => !empty($row['requires_locker']) || $delivType === 'locker',
            'lead_time_label'        => trim((string) ($row['lead_time_label'] ?? '')),
            'lead_time_days'         => $days,
            'estimated_days'         => $days,
            'tracking_url_template'  => $tpl !== '' ? $tpl : null,
            'sort_order'             => (int) ($row['sort_order'] ?? 10),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizePaymentRow(array $row): array
    {
        $maxRaw = $row['max_order_gross'] ?? null;
        $maxGross = ($maxRaw !== null && $maxRaw !== '' && is_numeric($maxRaw))
            ? round((float) $maxRaw, 2)
            : null;
        $fee = array_key_exists('fee_gross', $row) && (float) $row['fee_gross'] > 0.0
            ? (float) $row['fee_gross']
            : (float) ($row['surcharge_fee_gross'] ?? $row['fee_gross'] ?? 0.0);
        $feeGross = round(max(0.0, $fee), 2);
        $allowedType = strtolower(trim((string) ($row['allowed_order_types'] ?? 'all')));
        $reqB2b = !empty($row['requires_b2b']) || $allowedType === 'b2b';
        $iban = isset($row['bank_iban']) && is_string($row['bank_iban']) ? trim($row['bank_iban']) : '';
        $instr = isset($row['instructions']) && is_string($row['instructions']) ? trim($row['instructions']) : '';
        $driver = trim((string) ($row['gateway_driver'] ?? $row['provider'] ?? 'manual'));

        return [
            'code'                => strtolower(trim((string) ($row['code'] ?? ''))),
            'gateway_driver'      => $driver,
            'provider'            => trim((string) ($row['provider'] ?? $driver)),
            'name'                => trim((string) ($row['name'] ?? '')),
            'description'         => trim((string) ($row['description'] ?? '')),
            'allowed_order_types' => $reqB2b && $allowedType === 'all' ? 'b2b' : $allowedType,
            'surcharge_fee_gross' => $feeGross,
            'fee_gross'           => $feeGross,
            'min_order_gross'     => round(max(0.0, (float) ($row['min_order_gross'] ?? 0.0)), 2),
            'max_order_gross'     => $maxGross,
            'requires_b2b'        => $reqB2b,
            'is_instant'          => !empty($row['is_instant']),
            'bank_iban'           => $iban !== '' ? $iban : null,
            'instructions'        => $instr !== '' ? $instr : null,
            'sort_order'          => (int) ($row['sort_order'] ?? 10),
        ];
    }

    /** @return list<string> */
    public static function decodeCountryList(mixed $raw): array
    {
        $items = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : $raw;
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $code) {
            $cc = is_scalar($code) ? strtoupper(trim((string) $code)) : '';
            if (preg_match('/^[A-Z]{2}$/', $cc) === 1 && !in_array($cc, $out, true)) {
                $out[] = $cc;
            }
        }

        return $out;
    }

    /** @return array<string, float> */
    public static function decodeCabinetPrices(mixed $raw): array
    {
        $items = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : $raw;
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $k => $v) {
            $cab = strtoupper(trim((string) $k));
            if ($cab !== '' && is_numeric($v)) {
                $out[$cab] = round(max(0.0, (float) $v), 2);
            }
        }

        return $out;
    }
}
