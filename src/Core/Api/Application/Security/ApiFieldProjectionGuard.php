<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ActorCompiledManifest;

/**
 * Field-Level Read Projection & Mass-Assignment Write Guard (`ASVS V8.1.3`).
 *
 * Enforces:
 * 1. Global cryptographic/secret column denylist across all planes (`password_hash`, `secret_hash`, etc.).
 * 2. Strict allowlist read projection (`fields_read`) per ActorCompiledManifest.
 * 3. Strict allowlist write filtering (`fields_write`) and separate `edit_state` gate on `special_access`.
 *
 * @package App\Core\Api\Application\Security
 */
final readonly class ApiFieldProjectionGuard
{
    /** @var list<string> Columns permanently stripped from every API read response. */
    public const array PERMANENT_SECRET_DENYLIST = [
        'password_hash',
        'password',
        'secret_hash',
        'key_hash',
        'mfa_secret',
        'totp_secret',
        'recovery_codes',
        'recovery_codes_json',
        'webauthn_credential_secret',
        'private_key',
        'ed25519_private_key',
        'remember_token',
        'reset_token_hash',
        'session_token_hash',
        'api_token_hash',
    ];

    /** @var list<string> Columns permanently blocked from external mass-assignment writes. */
    public const array PERMANENT_WRITE_DENYLIST = [
        'id',
        'is_superuser',
        'is_system_account',
        'password_hash',
        'secret_hash',
        'key_hash',
        'mfa_secret',
        'totp_secret',
        'recovery_codes',
        'recovery_codes_json',
        'prev_hash',
        'record_hash',
        'created_at',
        'created_by',
    ];

    /** @var list<string> Control-flow side-effect keys passed alongside CRUD payloads. */
    private const array ENGINE_META_KEYS = [
        '_level',
        'level',
        'tier',
        'source_module',
        'source_id',
        'items',
        'structures',
        'organizations',
        'matrix_modules',
        'matrix_fields',
        '_csrf',
    ];

    /** @var list<string> Structural metadata keys preserved on authorized record reads. */
    public const array STRUCTURAL_READ_KEYS = [
        'id',
        'uuid',
        'special_access',
        'created_at',
        'updated_at',
    ];

    /** @var list<string> Canonical enrichment companion suffixes bound to a readable base field. */
    public const array COMPANION_SUFFIXES = [
        '_display',
        '_label',
        '_labels',
        '_badge',
        '_badges',
        '_id',
        '_module',
        '_avatar',
        '_unlinked',
    ];

    /**
     * Checks if a lowercased key is permanently denylisted (`<secret>` or `<secret><companion_suffix>`).
     */
    public static function isPermanentlySecretKey(string $lowerKey): bool
    {
        if (in_array($lowerKey, self::PERMANENT_SECRET_DENYLIST, true)) {
            return true;
        }
        foreach (self::COMPANION_SUFFIXES as $suffix) {
            if (str_ends_with($lowerKey, $suffix)) {
                $base = substr($lowerKey, 0, -strlen($suffix));
                if ($base !== '' && in_array($base, self::PERMANENT_SECRET_DENYLIST, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Checks if a lowercased key matches an allowed base field or `<base><companion_suffix>` in `$allowedLookup`.
     *
     * @param array<string, bool> $allowedLookup
     */
    public static function isAllowedReadOrCompanionKey(string $lowerKey, array $allowedLookup): bool
    {
        if (isset($allowedLookup[$lowerKey])) {
            return true;
        }
        foreach (self::COMPANION_SUFFIXES as $suffix) {
            if (str_ends_with($lowerKey, $suffix)) {
                $base = substr($lowerKey, 0, -strlen($suffix));
                if ($base !== '' && isset($allowedLookup[$base])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Filters projected rows for `?fields=a,b` while keeping companion keys of requested base fields.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function filterRequestedFields(array $rows, string $csvFields): array
    {
        $tokens = array_filter(
            array_map(static fn(string $f): string => strtolower(trim($f)), explode(',', $csvFields)),
            static fn(string $f): bool => $f !== '' && !self::isPermanentlySecretKey($f)
        );
        if ($tokens === []) {
            return array_fill(0, count($rows), []);
        }
        $lookup = array_fill_keys($tokens, true);

        return array_map(static function (array $row) use ($lookup): array {
            $filtered = [];
            foreach ($row as $k => $v) {
                $lower = strtolower((string) $k);
                if (!self::isPermanentlySecretKey($lower) && self::isAllowedReadOrCompanionKey($lower, $lookup)) {
                    $filtered[$k] = $v;
                }
            }

            return $filtered;
        }, $rows);
    }

    /**
     * Filters raw field list by removing permanently denylisted secret columns.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    public static function sanitizeReadableFieldList(array $fields): array
    {
        $clean = [];
        foreach ($fields as $field) {
            if ($field !== '' && !self::isPermanentlySecretKey(strtolower($field))) {
                $clean[] = $field;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * Filters raw writable field list by removing permanently protected columns.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    public static function sanitizeWritableFieldList(array $fields, bool $canEditState = false): array
    {
        $clean = [];
        foreach ($fields as $field) {
            $lower = strtolower($field);
            if ($field === '' || in_array($lower, self::PERMANENT_WRITE_DENYLIST, true)) {
                continue;
            }
            if ($lower === 'special_access' && !$canEditState) {
                continue;
            }
            $clean[] = $field;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Projects a single record associative array strictly to readable fields for the actor.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function projectRecord(
        string $moduleName,
        array $record,
        ?ActorCompiledManifest $manifest = null,
    ): array {
        $allowlist = $manifest?->getReadableFields($moduleName);
        $allowedLookup = $allowlist !== null
            ? array_fill_keys(
                array_map('strtolower', array_merge(self::STRUCTURAL_READ_KEYS, $allowlist)),
                true
            )
            : null;

        $projected = [];
        foreach ($record as $key => $value) {
            $lower = strtolower((string) $key);
            if (self::isPermanentlySecretKey($lower)) {
                continue;
            }
            if ($allowedLookup !== null && !self::isAllowedReadOrCompanionKey($lower, $allowedLookup)) {
                continue;
            }
            $projected[$key] = $value;
        }

        return $projected;
    }

    /**
     * Projects a list of records strictly to readable fields for the actor.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    public function projectRecordList(
        string $moduleName,
        array $records,
        ?ActorCompiledManifest $manifest = null,
    ): array {
        $result = [];
        foreach ($records as $row) {
            $result[] = $this->projectRecord($moduleName, $row, $manifest);
        }

        return $result;
    }

    /**
     * Inspects an incoming mutation payload and returns forbidden field keys (`[]` when clean).
     *
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    public function detectForbiddenWriteFields(
        string $moduleName,
        array $payload,
        ?ActorCompiledManifest $manifest = null,
        bool $canEditState = false,
    ): array {
        $allowlist = $manifest?->getWritableFields($moduleName);
        $allowedLookup = $allowlist !== null
            ? array_fill_keys(array_map('strtolower', $allowlist), true)
            : null;
        $forbidden = [];

        foreach (array_keys($payload) as $key) {
            $field = (string) $key;
            $lower = strtolower($field);
            if ($this->isFieldWriteBlocked($lower, $allowedLookup, $canEditState)) {
                $forbidden[] = $field;
            }
        }

        return array_values(array_unique($forbidden));
    }

    /**
     * Strips non-writable fields from a mutation payload as defense-in-depth.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function filterWritablePayload(
        string $moduleName,
        array $payload,
        ?ActorCompiledManifest $manifest = null,
        bool $canEditState = false,
    ): array {
        $blocked = array_fill_keys(
            $this->detectForbiddenWriteFields($moduleName, $payload, $manifest, $canEditState),
            true
        );

        $filtered = [];
        foreach ($payload as $key => $value) {
            if (!isset($blocked[(string) $key])) {
                $filtered[(string) $key] = $value;
            }
        }

        return $filtered;
    }

    /**
     * Guards and sanitizes incoming CentralEngine CRUD write payloads (`actionCreate` / `actionUpdate`).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function guardAndSanitizeEngineWrite(
        string $moduleName,
        array $input,
        ?ActorCompiledManifest $manifest = null,
        bool $canEditState = false,
        bool $strictTokenMode = false,
    ): array {
        $hasSpecialAccess = array_any(
            array_keys($input),
            static fn(int|string $key): bool => strtolower((string) $key) === 'special_access'
        );
        if ($hasSpecialAccess && !$canEditState) {
            throw new \App\Core\Engine\Domain\Exception\PermissionDeniedException(
                'Insufficient permission to modify special_access lifecycle state.'
            );
        }

        $sanitized = [];
        foreach ($input as $key => $value) {
            if (!in_array(strtolower((string) $key), self::PERMANENT_WRITE_DENYLIST, true)) {
                $sanitized[(string) $key] = $value;
            }
        }

        if ($strictTokenMode && $manifest !== null && $manifest->getWritableFields($moduleName) !== null) {
            $metaLookup = array_fill_keys(self::ENGINE_META_KEYS, true);
            $candidate = array_filter(
                $sanitized,
                static fn(int|string $k): bool => !isset($metaLookup[strtolower((string) $k)]),
                ARRAY_FILTER_USE_KEY
            );
            $forbidden = $this->detectForbiddenWriteFields($moduleName, $candidate, $manifest, $canEditState);
            if ($forbidden !== []) {
                throw new \App\Core\Engine\Domain\Exception\PermissionDeniedException(
                    'Field write access denied for: ' . implode(', ', $forbidden)
                );
            }
        }

        return $sanitized;
    }

    /** @param array<string, bool>|null $allowedLookup */
    private function isFieldWriteBlocked(
        string $lower,
        ?array $allowedLookup,
        bool $canEditState,
    ): bool {
        if (in_array($lower, self::PERMANENT_WRITE_DENYLIST, true)) {
            return true;
        }
        if ($lower === 'special_access' && !$canEditState) {
            return true;
        }

        return $allowedLookup !== null && $lower !== 'special_access' && !isset($allowedLookup[$lower]);
    }
}
