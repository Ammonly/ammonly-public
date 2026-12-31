<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use Exception;

/**
 * Copies non-empty business fields sharing the same `field_key` between source and target modules
 * while excluding protected identity, numbering, lifecycle status, locking, and settlement columns.
 */
final readonly class ConversionFieldAutoCopyHelper
{
    private const array PROTECTED_EXACT_KEYS = [
        'id'                     => true,
        'uuid'                   => true,
        'created_at'             => true,
        'updated_at'             => true,
        'created_by'             => true,
        'updated_by'             => true,
        'owner'                  => true,
        'co_owners'              => true,
        'special_access'         => true,
        'is_shared'              => true,
        'shared_with'            => true,
        'is_locked'              => true,
        'locked_by'              => true,
        'locked_at'              => true,
        'is_system'              => true,
        'is_readonly'            => true,
        'is_immutable'           => true,
        'status'                 => true,
        'stage'                  => true,
        'quote_stage'            => true,
        'paid_amount'            => true,
        'remaining_amount'       => true,
        'paid_date'              => true,
        'settled_cost_net'       => true,
        'remaining_cost_net'     => true,
        'allocated_cost_net'     => true,
        'unallocated_cost_net'   => true,
        'converted_invoice_id'   => true,
        'converted_order_id'     => true,
        'corrected_invoice_id'   => true,
        'root_invoice_id'        => true,
        'paired_mw_id'           => true,
        'paired_mp_id'           => true,
        'internal_number'        => true,
    ];

    /**
     * Resolves writable non-virtual target field keys from metadata repository.
     *
     * @return array<string, bool>
     */
    public static function resolveTargetFieldKeys(
        ?MetadataRepositoryInterface $metadataRepo,
        int $targetModuleId,
    ): array {
        if ($metadataRepo === null || $targetModuleId <= 0) {
            return [];
        }
        try {
            $allowed = [];
            foreach ($metadataRepo->findFields($targetModuleId) as $field) {
                if (
                    !$field instanceof FieldMetadata
                    || $field->isSystem
                    || $field->isReadonly
                    || $field->isRelationMmBadges()
                    || in_array($field->uitypeName, ['prefix_number', 'auto_number', '1005'], true)
                ) {
                    continue;
                }
                $key = trim($field->fieldKey);
                if ($key !== '' && !self::isProtectedKey($key)) {
                    $allowed[$key] = true;
                }
            }

            return $allowed;
        } catch (Exception $e) {
            error_log('[ConversionFieldAutoCopyHelper] Metadata lookup fallback: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Copies matching non-empty scalar/numeric business fields from `$sourceRecord` into `$baseTarget`.
     *
     * @param array<string, mixed> $sourceRecord
     * @param array<string, bool>  $allowedTargetKeys
     * @return array<string, mixed>
     */
    public static function copyMatchingFields(array $sourceRecord, array $allowedTargetKeys): array
    {
        if ($allowedTargetKeys === []) {
            return [];
        }
        $copied = [];
        foreach ($sourceRecord as $key => $value) {
            if (!isset($allowedTargetKeys[$key]) || self::isProtectedKey($key)) {
                continue;
            }
            if (self::isCopyableValue($value)) {
                $copied[$key] = is_string($value) ? trim($value) : $value;
            }
        }

        return $copied;
    }

    public static function isProtectedKey(string $key): bool
    {
        $clean = strtolower(trim($key));
        if ($clean === '' || isset(self::PROTECTED_EXACT_KEYS[$clean])) {
            return true;
        }

        return str_ends_with($clean, '_number')
            || str_ends_with($clean, '_no')
            || str_ends_with($clean, '_status')
            || str_starts_with($clean, 'ksef_')
            || str_starts_with($clean, 'fa3_');
    }

    private static function isCopyableValue(mixed $value): bool
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return false;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return is_int($value) || is_float($value) || is_bool($value);
    }
}
