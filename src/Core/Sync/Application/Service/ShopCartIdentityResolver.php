<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\SqlShopCartSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlShopSalesSyncSchemaInspector;

/**
 * Resolves Shop cart customer identity (`registered_customer`, `unverified_guest`, `email_captured`,
 * `anonymous_session`) and bidirectional Shop <-> CRM cart correlation IDs.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopCartIdentityResolver
{
    public function __construct(
        private SqlShopCartSyncRepository $repository,
        private SqlShopSalesSyncSchemaInspector $schema,
        private CrmIdentityResolverService $identityResolver,
        private ShopSalesSyncAuditRecorder $auditRecorder,
    ) {
    }

    /**
     * @param array<string, mixed> $shopCart
     * @return array{
     *     identification_type: string,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     crm_company_id: ?int,
     *     crm_contact_id: ?int
     * }
     */
    public function resolveCartIdentity(array $shopCart): array
    {
        $userId = isset($shopCart['user_id']) ? (int) $shopCart['user_id'] : 0;
        $user = $userId > 0 ? $this->schema->findShopUserSummary($userId) : null;
        $rawEmail = (string) ($shopCart['customer_email'] ?? '');
        $email = CrmIdentityResolverService::normalizeEmail(
            $rawEmail !== '' ? $rawEmail : (string) ($user['email'] ?? '')
        );
        $rawFirst = trim((string) ($shopCart['customer_first_name'] ?? ''));
        $rawLast = trim((string) ($shopCart['customer_last_name'] ?? ''));
        $first = $rawFirst !== '' ? $rawFirst : trim((string) ($user['first_name'] ?? ''));
        $last = $rawLast !== '' ? $rawLast : trim((string) ($user['last_name'] ?? ''));

        $identification = 'anonymous_session';
        if ($user !== null) {
            $status = strtolower((string) ($user['status'] ?? 'active'));
            $identification = $status === 'unverified_guest' ? 'unverified_guest' : 'registered_customer';
        } elseif ($email !== '') {
            $identification = 'email_captured';
        }

        $resolved = (new ShopSalesIdentityBridge($this->schema, $this->identityResolver))->resolveCompanyAndContact(
            isset($shopCart['company_id']) ? (int) $shopCart['company_id'] : null,
            isset($shopCart['contact_id']) ? (int) $shopCart['contact_id'] : null,
            $first,
            $last,
            $email,
            isset($user['phone']) ? (string) $user['phone'] : null,
            $user
        );

        return [
            'identification_type' => $identification,
            'email'               => $email,
            'first_name'          => $first,
            'last_name'           => $last,
            'crm_company_id'      => $resolved['crm_company_id'],
            'crm_contact_id'      => $resolved['crm_contact_id'],
        ];
    }

    /** @param array<string, mixed> $shopCart */
    public function resolveExistingCrmId(array $shopCart, int $shopCartId): ?int
    {
        if (isset($shopCart['crm_cart_id']) && (int) $shopCart['crm_cart_id'] > 0) {
            return (int) $shopCart['crm_cart_id'];
        }
        $mapped = $this->auditRecorder->resolveMappedTargetId('shop', 'shop_carts', $shopCartId, 'crm', 'carts');

        return $mapped ?? $this->repository->findCrmCartIdByShopId($shopCartId);
    }

    /** @param array<string, mixed>|null $crmCart */
    public function resolveTargetShopCartId(int $crmCartId, ?array $crmCart): ?int
    {
        if ($crmCart !== null && isset($crmCart['shop_cart_id']) && (int) $crmCart['shop_cart_id'] > 0) {
            return (int) $crmCart['shop_cart_id'];
        }
        $mapped = $this->auditRecorder->resolveMappedTargetId('crm', 'carts', $crmCartId, 'shop', 'shop_carts');

        return $mapped ?? $this->repository->findShopCartIdByCrmId($crmCartId);
    }
}
