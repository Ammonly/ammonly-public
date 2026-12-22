<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Document Counterparty Roles Transformer (`UIType 7012` — `counterparty_roles`).
 *
 * Manages the primary Buyer FK (`company_id`) while coordinating optional Recipient (`recipient_company_id`)
 * and Payer (`payer_company_id`) slots alongside immutable copied document party snapshots
 * (`buyer_snapshot_json`, `recipient_snapshot_json`, `payer_snapshot_json`).
 */
final class CounterpartyRolesTransformer implements UiTypeTransformerInterface
{
    private const array SUPPORTED_TYPES = ['counterparty_roles', '7012'];

    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED_TYPES, true);
    }

    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }
        if (!is_array($rawValue)) {
            return (string) $rawValue;
        }
        $snap = self::decodeSnapshot($rawValue['buyer_snapshot_json'] ?? null);
        $snapName = trim((string) ($snap['name'] ?? ''));
        $label = trim((string) ($rawValue[$field->fieldKey . '_display']
            ?? $rawValue[$field->fieldKey . '_label'] ?? ''));
        $id = (int) ($rawValue[$field->fieldKey] ?? 0);

        return match (true) {
            $snapName !== '' => $snapName,
            $label !== '' => $label,
            $id > 0 => (string) $id,
            default => '',
        };
    }

    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?int
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }
        $id = is_numeric($inputValue) ? (int) $inputValue : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * Decodes a party snapshot JSON payload into a normalized associative array.
     *
     * @return array<string, mixed>
     */
    public static function decodeSnapshot(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Checks whether two party snapshots represent the exact same fiscal/address identity.
     *
     * @param array<string, mixed> $primary
     * @param array<string, mixed> $secondary
     */
    public static function areSnapshotsEquivalent(array $primary, array $secondary): bool
    {
        if ($secondary === []) {
            return true;
        }
        $keys = ['name', 'nip', 'eu_vat_id', 'foreign_tax_id', 'address_line_1', 'address_line_2', 'country_code'];
        foreach ($keys as $key) {
            $a = strtolower(trim((string) ($primary[$key] ?? '')));
            $b = strtolower(trim((string) ($secondary[$key] ?? '')));
            if ($a !== $b) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolves deduplicated role code(s) for `$companyId` on a multi-party document row.
     *
     * @param array<string, mixed> $row
     * @return list<string> Ordered canonical role codes (`buyer`, `recipient`, `payer`).
     */
    public static function resolveCompanyRoles(array $row, int $companyId): array
    {
        if ($companyId <= 0) {
            return [];
        }
        $buyerId = (int) ($row['company_id'] ?? 0);
        $recipientId = (int) ($row['recipient_company_id'] ?? 0);
        $payerId = (int) ($row['payer_company_id'] ?? 0);

        $roles = [];
        if ($buyerId === $companyId) {
            $roles[] = 'buyer';
            if ($recipientId > 0 && $recipientId !== $companyId && ($payerId === 0 || $payerId === $companyId)) {
                $roles[] = 'payer';
            }
        }
        if ($recipientId === $companyId && $buyerId !== $companyId) {
            $roles[] = 'recipient';
        }
        if ($payerId === $companyId && $buyerId !== $companyId) {
            $roles[] = 'payer';
        }

        return array_values(array_unique($roles));
    }
}
