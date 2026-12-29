<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Enforces record-level BOLA (`canRecord`), `special_access === 1` visibility, structure membership,
 * and safe response projection across all CRM Invoices & Orders endpoints.
 */
final readonly class InvoiceRecordAuthorizationGuard
{
    private const array SAFE_TRANSITION_KEYS = [
        'id',
        'invoice_number',
        'invoice_kind',
        'invoice_status',
        'buyer_entity_type',
        'calculation_basis',
        'issue_date',
        'sale_date',
        'payment_due_date',
        'currency',
        'subtotal',
        'discount_total',
        'tax_total',
        'tax_total_pln',
        'grand_total',
        'is_split_payment_p18a',
        'ksef_sync_status',
        'ksef_xml_sha256',
        'xml_sha256_base64url',
        'accepted_at',
        'is_immutable',
    ];

    /**
     * @param array<string, mixed> $record
     */
    public static function isRecordAccessible(
        array $record,
        string $moduleName,
        ?PermissionContext $context,
        ?PermissionGuard $guard = null,
        string $operation = 'read',
    ): bool {
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            return false;
        }
        $specialAccess = array_key_exists('special_access', $record) ? (int) $record['special_access'] : 1;
        if ($specialAccess !== 1 && !$guard->canAction($context, 'view_hidden', $moduleName)) {
            return false;
        }

        return $guard->canRecord($context, $record + ['module_name' => $moduleName], $operation);
    }

    /**
     * @param array<string, mixed> $record
     */
    public static function assertRecordAccessible(
        array $record,
        string $moduleName,
        ?PermissionContext $context,
        ?PermissionGuard $guard = null,
        string $operation = 'read',
    ): void {
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }

        $specialAccess = array_key_exists('special_access', $record)
            ? (int) $record['special_access']
            : 1;
        if ($specialAccess !== 1 && !$guard->canAction($context, 'view_hidden', $moduleName)) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }

        if (!$guard->canRecord($context, $record + ['module_name' => $moduleName], $operation)) {
            throw PermissionDeniedException::ownerRequired($moduleName, (int) ($record['owner'] ?? 0));
        }
    }

    public static function assertStructureAuthorized(
        ?int $structureId,
        PermissionContext $context,
        ?PermissionGuard $guard = null,
    ): void {
        if ($structureId === null || $structureId <= 0) {
            return;
        }
        if (!$context->isAuthenticated() || $guard === null) {
            throw PermissionDeniedException::superuserRequired('structure');
        }
        if ($guard->canTool($context, 'structure_bypass')) {
            return;
        }
        if ($context->actorStructureIds === [] || !in_array($structureId, $context->actorStructureIds, true)) {
            throw PermissionDeniedException::superuserRequired('structure');
        }
    }

    /**
     * @param array<string, mixed> $updated
     * @return array<string, mixed>
     */
    public static function projectStatusTransitionResult(array $updated): array
    {
        $projected = [];
        foreach (self::SAFE_TRANSITION_KEYS as $key) {
            if (array_key_exists($key, $updated)) {
                $projected[$key] = $updated[$key];
            }
        }

        return $projected;
    }
}
