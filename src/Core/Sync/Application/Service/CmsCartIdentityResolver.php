<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\CmsCartSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlCmsSalesSyncSchemaInspector;

/**
 * Resolves Shop cart customer identity (`registered_customer`, `unverified_guest`, `email_captured`,
 * `anonymous_session`) and bidirectional Shop <-> CRM cart correlation IDs.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class CmsCartIdentityResolver
{
    public function __construct(
        private CmsCartSyncRepositoryInterface $repository,
        private SqlCmsSalesSyncSchemaInspector $schema,
        private WorkspaceIdentityResolverService $identityResolver,
        private CmsSalesSyncAuditRecorder $auditRecorder,
    ) {
    }

    /**
     * @param array<string, mixed> $shopCart
     * @return array{
     *     identification_type: string,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     workspace_company_id: ?int,
     *     workspace_contact_id: ?int
     * }
     */
    public function resolveCartIdentity(array $shopCart): array
    {
        $userId = isset($shopCart['user_id']) ? (int) $shopCart['user_id'] : 0;
        $preloadedUser = is_array($shopCart['_user_summary'] ?? null) ? $shopCart['_user_summary'] : null;
        $user = $preloadedUser ?? ($userId > 0 ? $this->schema->findShopUserSummary($userId) : null);
        $rawEmail = (string) ($shopCart['customer_email'] ?? '');
        $email = WorkspaceIdentityResolverService::normalizeEmail(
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

        $remoteParty = $this->repository->resolveRemoteCrmParty($shopCart, $first, $last, $email, $user);
        $resolved = $remoteParty ?? (new CmsSalesIdentityBridge($this->schema, $this->identityResolver))
            ->resolveCompanyAndContact(
                isset($shopCart['company_id']) ? (int) $shopCart['company_id'] : null,
                isset($shopCart['contact_id']) ? (int) $shopCart['contact_id'] : null,
                $first,
                $last,
                $email,
                isset($user['phone']) ? (string) $user['phone'] : null,
                $user
            );

        return [
            'identification_type'  => $identification,
            'email'                => $email,
            'first_name'           => $first,
            'last_name'            => $last,
            'workspace_company_id' => $resolved['workspace_company_id'],
            'workspace_contact_id' => $resolved['workspace_contact_id'],
        ];
    }

    /** @param array<string, mixed> $shopCart */
    public function resolveExistingCrmId(array $shopCart, int $shopCartId): ?int
    {
        unset($shopCart);
        $mapped = $this->auditRecorder->resolveMappedTargetId('cms', 'cms_carts', $shopCartId, 'workspace', 'carts');

        return $mapped ?? $this->repository->findCrmCartIdByShopId($shopCartId);
    }

    /** @param array<string, mixed>|null $crmCart */
    public function resolveTargetShopCartId(int $crmCartId, ?array $crmCart): ?int
    {
        unset($crmCart);
        $mapped = $this->auditRecorder->resolveMappedTargetId('workspace', 'carts', $crmCartId, 'cms', 'cms_carts');

        return $mapped ?? $this->repository->findShopCartIdByCrmId($crmCartId);
    }
}
