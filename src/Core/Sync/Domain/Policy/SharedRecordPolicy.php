<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Canonical cross-tier sharing policy (`is_shared`) governing visibility and replication across all 4 tiers.
 *
 * Rules:
 * 1. Records created natively on `shop` (`s_`) or `helpdesk` (`h_`) default to `is_shared = 1`.
 * 2. Records created natively on `crm` (`c_`) or `panel` (`p_`) default to `is_shared = 0`, unless created
 *    by an inbound synchronization context (`isOriginatingFromSync === true`), in which case they inherit `1`.
 * 3. Cross-tier synchronization only replicates records with `is_shared = 1`.
 * 4. Invoices additionally require `invoice_status = 'accepted'` before any cross-tier replication.
 */
final readonly class SharedRecordPolicy
{
    public const string FIELD_KEY = 'is_shared';
    private const string LEGACY_SYNC_KEY = 'is_sync_enabled';
    private const array INVOICE_MODULES = ['invoices', 'cms_invoices'];

    /**
     * Resolves the canonical default `is_shared` integer value (`0` or `1`) for a target tier or table name.
     */
    public static function resolveDefaultForTier(
        AppTier|string $tierOrTableOrPrefix,
        bool $isOriginatingFromSync = false
    ): int {
        if ($isOriginatingFromSync) {
            return 1;
        }

        $tier = self::resolveTierFromIdentifier($tierOrTableOrPrefix);

        return (
            $tier->hasCapability('cms')
            || $tier->descriptor()->exposesGuestPlane()
            || $tier->hasCapability('company_isolation')
        ) ? 1 : 0;
    }

    public static function resolveSubmittedOrDefault(
        mixed $submittedValue,
        AppTier|string $tierOrTableOrPrefix,
        bool $isOriginatingFromSync = false
    ): int {
        if ($submittedValue === null || $submittedValue === '') {
            return self::resolveDefaultForTier($tierOrTableOrPrefix, $isOriginatingFromSync);
        }

        return self::normalizeFlag($submittedValue);
    }

    /**
     * Normalizes boolean, integer, or string toggle values to `0` or `1`.
     */
    public static function normalizeFlag(mixed $rawValue): int
    {
        return match (true) {
            is_bool($rawValue) => $rawValue ? 1 : 0,
            is_int($rawValue) || is_float($rawValue) => ((int) $rawValue) === 1 ? 1 : 0,
            is_string($rawValue) => in_array(strtolower(trim($rawValue)), ['1', 'true', 'yes', 'on'], true) ? 1 : 0,
            default => 0,
        };
    }

    /**
     * Evaluates whether a record payload is marked as shared (`is_shared = 1`).
     *
     * @param array<string, mixed> $payload
     */
    public static function isRecordShared(array $payload): bool
    {
        if (array_key_exists(self::FIELD_KEY, $payload)) {
            return self::normalizeFlag($payload[self::FIELD_KEY]) === 1;
        }
        if (array_key_exists(self::LEGACY_SYNC_KEY, $payload)) {
            return self::normalizeFlag($payload[self::LEGACY_SYNC_KEY]) === 1;
        }

        return true;
    }

    /**
     * Evaluates module-level synchronization eligibility, combining `is_shared = 1` with invoice acceptance rules.
     *
     * @param array<string, mixed> $payload
     */
    public static function passesModuleSyncGate(string $moduleName, array $payload): bool
    {
        $cleanModule = strtolower(trim($moduleName));
        if (in_array($cleanModule, self::INVOICE_MODULES, true)) {
            return self::passesInvoiceSyncGate($payload);
        }

        return self::isRecordShared($payload);
    }

    /**
     * Detects whether an update diff or payload transitions `is_shared` or `is_sync_enabled` from `1` to `0`.
     *
     * @param array<string, mixed>      $diffOrPayload
     * @param array<string, mixed>|null $previousSnapshot
     */
    public static function isUnshareTransition(array $diffOrPayload, ?array $previousSnapshot = null): bool
    {
        foreach ([self::FIELD_KEY, self::LEGACY_SYNC_KEY] as $key) {
            if (isset($diffOrPayload[$key]) && is_array($diffOrPayload[$key])) {
                $change = $diffOrPayload[$key];
                $wasShared = self::normalizeFlag($change['old'] ?? 0) === 1;
                $nowUnshared = self::normalizeFlag($change['new'] ?? 1) === 0;
                if ($wasShared && $nowUnshared) {
                    return true;
                }
            }

            if ($previousSnapshot !== null && array_key_exists($key, $diffOrPayload)) {
                $wasShared = self::normalizeFlag($previousSnapshot[$key] ?? 0) === 1;
                $nowUnshared = self::normalizeFlag($diffOrPayload[$key]) === 0;
                if ($wasShared && $nowUnshared) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function passesInvoiceSyncGate(array $payload): bool
    {
        if (self::normalizeFlag($payload[self::FIELD_KEY] ?? 0) !== 1) {
            return false;
        }

        $status = strtolower(trim((string) ($payload['invoice_status'] ?? $payload['status'] ?? '')));

        return $status === 'accepted';
    }

    private static function resolveTierFromIdentifier(AppTier|string $identifier): AppTier
    {
        if ($identifier instanceof AppTier) {
            return $identifier;
        }

        $clean = strtolower(trim($identifier));
        $extracted = \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix($clean);
        if ($extracted !== null) {
            return AppTier::tryFromPrefix($extracted) ?? AppTier::from('workspace');
        }

        return AppTier::tryFromProfile($clean) ?? AppTier::from('workspace');
    }
}
