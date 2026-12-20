<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Single canonical capability and MFA step-up policy for DataExchange export and import authorization.
 *
 * Accepts grid, verbose, and short action codes (`grid_import`, `import_data`, `import`,
 * `export`, `export_data`) consistently across API controllers, HTMX controllers, queue workers,
 * analytical reports, and application services.
 *
 * @package App\Core\DataExchange\Application\Security
 */
final readonly class DataExchangeCapabilityPolicy
{
    /** @var list<string> */
    public const array EXPORT_ACTIONS = ['export', 'export_data'];

    /** @var list<string> */
    public const array IMPORT_ACTIONS = ['grid_import', 'import_data', 'import'];

    public static function canExport(
        ?PermissionGuard $guard,
        ?PermissionContext $context,
        string $moduleName,
        bool $requireView = true,
    ): bool {
        return self::hasAnyAction($guard, $context, $moduleName, self::EXPORT_ACTIONS, $requireView);
    }

    public static function canImport(
        ?PermissionGuard $guard,
        ?PermissionContext $context,
        string $moduleName,
        bool $requireView = true,
    ): bool {
        return self::hasAnyAction($guard, $context, $moduleName, self::IMPORT_ACTIONS, $requireView);
    }

    public static function assertExportMfaStepUp(
        ?PermissionGuard $guard,
        PermissionContext $context,
        string $moduleName,
    ): void {
        if ($guard === null) {
            return;
        }
        self::assertMatchingActionsMfaStepUp($guard, $context, $moduleName, self::EXPORT_ACTIONS);
    }

    public static function assertImportMfaStepUp(
        ?PermissionGuard $guard,
        PermissionContext $context,
        string $moduleName,
        string $targetModule,
        bool $updatesDuplicates = false,
    ): void {
        if ($guard === null) {
            return;
        }
        self::assertMatchingActionsMfaStepUp($guard, $context, $moduleName, self::IMPORT_ACTIONS);
        $guard->assertOperationMfaStepUp($context, $moduleName, 'create', $targetModule);
        if ($updatesDuplicates) {
            $guard->assertOperationMfaStepUp($context, $moduleName, 'edit', $targetModule);
        }
    }

    /** @param list<string> $actions */
    private static function assertMatchingActionsMfaStepUp(
        PermissionGuard $guard,
        PermissionContext $context,
        string $moduleName,
        array $actions,
    ): void {
        $matched = false;
        foreach ($actions as $action) {
            if ($guard->canAction($context, $action, $moduleName)) {
                $guard->assertActionMfaStepUp($context, $action, $moduleName);
                $matched = true;
            }
        }
        if (!$matched) {
            foreach ($actions as $action) {
                $guard->assertActionMfaStepUp($context, $action, $moduleName);
            }
        }
    }

    /** @param list<string> $actions */
    private static function hasAnyAction(
        ?PermissionGuard $guard,
        ?PermissionContext $context,
        string $moduleName,
        array $actions,
        bool $requireView,
    ): bool {
        $allowed = $guard !== null && $context !== null && $context->isAuthenticated()
            && (!$requireView || $guard->canView($context, $moduleName, $moduleName));
        if (!$allowed) {
            return false;
        }
        foreach ($actions as $action) {
            if ($guard->canAction($context, $action, $moduleName)) {
                return true;
            }
        }

        return false;
    }
}
