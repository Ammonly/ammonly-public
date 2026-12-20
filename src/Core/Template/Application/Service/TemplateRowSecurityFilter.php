<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Enforces credential-column stripping, `special_access === 1` lifecycle filtering,
 * record ownership/company authorization (`canRecord`), and field-level (`canField`)
 * read access across template variable resolution and counterparty enrichment.
 *
 * Strictly fail-closed when an authenticated `PermissionContext` is supplied without
 * a repository-backed `PermissionGuard` (zero bare `new PermissionGuard()` fallbacks).
 * A `null` context is accepted strictly for non-interactive system/workflow scopes
 * (`WorkflowEmailActionHandler`) unless `$allowSystemContext` is explicitly set to `false`.
 */
final readonly class TemplateRowSecurityFilter
{
    /** @var array<string, bool> */
    private const array SENSITIVE_COLUMNS = [
        'password'           => true,
        'password_hash'      => true,
        'mfa_secret'         => true,
        'totp_secret'        => true,
        'recovery_codes'     => true,
        'api_key'            => true,
        'api_secret'         => true,
        'smtp_password'      => true,
        'imap_password'      => true,
        'oauth_token'        => true,
        'access_token'       => true,
        'refresh_token'      => true,
        'private_key'        => true,
        'webhook_secret'     => true,
        'signing_secret'     => true,
        'csrf_token'         => true,
        'remember_token'     => true,
        'reset_token'        => true,
        'verification_token' => true,
    ];

    private const string SENSITIVE_COLUMN_REGEX
        = '/(?:^|_)(?:password|secret|private_key|api_key|recovery_codes|token_hash)(?:$|_)|_encrypted$/i';

    public static function isSensitiveColumn(string $column): bool
    {
        $normalized = strtolower(trim($column));

        return $normalized !== ''
            && (isset(self::SENSITIVE_COLUMNS[$normalized])
                || preg_match(self::SENSITIVE_COLUMN_REGEX, $normalized) === 1);
    }

    public static function shouldScopeByOwner(
        string $table,
        string $moduleName,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): bool {
        if ($context === null) {
            return false;
        }
        if ($guard === null) {
            return true;
        }
        $modMeta = new ModuleMetadata(
            1, 'crud', $moduleName, $moduleName, '/' . $moduleName, '', '', '1.0', true, '', $table, 'r', 'id'
        );

        return $guard->shouldApplyOwnerScope($modMeta, $context);
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    public static function filterNonSensitiveColumnNames(array $columns): array
    {
        return array_values(array_filter(
            $columns,
            static fn(string $col): bool => !self::isSensitiveColumn($col)
        ));
    }

    /**
     * Checks `special_access === 1`, Helpdesk company scope, and `canRecord('read')`.
     * Passing `$allowSystemContext = false` fails closed when `$context === null`.
     *
     * @param array<string, mixed> $row
     */
    public static function isRowAccessible(
        array $row,
        string $moduleName,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        ?int $expectedCompanyId = null,
        bool $allowSystemContext = true
    ): bool {
        if (isset($row['special_access']) && (int) $row['special_access'] !== 1) {
            return false;
        }
        if ($context === null) {
            return $allowSystemContext;
        }

        $canAccess = false;
        if (
            $context->isAuthenticated()
            && $guard !== null
            && !self::hasActorCompanyViolation($row, $moduleName, $context)
            && !self::hasScopedCompanyMismatch($row, $moduleName, $context, $guard, $expectedCompanyId)
        ) {
            $subject = $row + ['module' => $moduleName, 'module_name' => $moduleName];
            $canAccess = $guard->canRecord($context, $subject, 'read');
        }

        return $canAccess;
    }

    /**
     * Strips sensitive columns and enforces `canField(..., 'read')` for actor contexts.
     * Passing `$allowSystemContext = false` fails closed when `$context === null`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function filterRowFields(
        array $row,
        string $moduleName,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        bool $allowSystemContext = true
    ): array {
        if ($context === null && !$allowSystemContext) {
            return [];
        }
        if ($context !== null && (!$context->isAuthenticated() || $guard === null)) {
            return [];
        }

        $filtered = [];
        foreach ($row as $field => $value) {
            $key = (string) $field;
            if (self::isSensitiveColumn($key)) {
                continue;
            }
            $readable = $context === null
                || $key === 'id'
                || $guard->canField($context, $moduleName, $key, 'read');
            if ($readable) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    /** @param array<string, mixed> $row */
    private static function hasActorCompanyViolation(
        array $row,
        string $moduleName,
        PermissionContext $context,
    ): bool {
        $actorCompanyId = $context->actorCompanyId;
        if ($actorCompanyId === null || $actorCompanyId <= 0) {
            return false;
        }
        if ($moduleName === 'companies') {
            $rowId = isset($row['id']) ? (int) $row['id'] : 0;
            return $rowId > 0 && $rowId !== $actorCompanyId;
        }

        return array_key_exists('company_id', $row) && ((int) ($row['company_id'] ?? 0)) !== $actorCompanyId;
    }

    /** @param array<string, mixed> $row */
    private static function hasScopedCompanyMismatch(
        array $row,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
        ?int $expectedCompanyId
    ): bool {
        if ($expectedCompanyId === null || $expectedCompanyId <= 0) {
            return false;
        }
        $rowCompanyId = isset($row['company_id']) ? (int) $row['company_id'] : 0;
        if ($rowCompanyId <= 0 || $rowCompanyId === $expectedCompanyId) {
            return false;
        }

        return self::shouldScopeByOwner('mod_' . $moduleName . '_records', $moduleName, $context, $guard);
    }
}
