<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\DTO\NewsletterSystemSyncDto;
use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSystemSyncRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Application service backing System-Plane Newsletter synchronization endpoints:
 * - `GET /api/v1/system/sync/newsletter`
 * - `PUT /api/v1/system/sync/newsletter`
 *
 * Strictly executes inbound writes inside `SyncExecutionContext` to prevent loop re-broadcasts.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class NewsletterSystemSyncEndpointService
{
    private SqlNewsletterSystemSyncRepository $repository;

    public function __construct(
        PDO $pdo,
        ?SqlNewsletterSystemSyncRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlNewsletterSystemSyncRepository($pdo);
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function handlePullQuery(AppTier $tier, array $queryParams): array
    {
        $partyEmail = strtolower(trim((string) ($queryParams['resolve_party_email'] ?? '')));
        if ($partyEmail !== '' && $tier === AppTier::crm()) {
            return [
                'tier'        => $tier->value,
                'party_match' => $this->repository->resolveCrmPartyByEmail($partyEmail),
            ];
        }

        $id = isset($queryParams['id']) && is_numeric($queryParams['id']) ? (int) $queryParams['id'] : null;
        $email = isset($queryParams['email']) ? strtolower(trim((string) $queryParams['email'])) : null;
        if (($id !== null && $id > 0) || ($email !== null && $email !== '')) {
            return [
                'tier'   => $tier->value,
                'record' => $this->repository->findTierSubscription($tier, $id, $email),
            ];
        }

        $limit = max(1, min(250, (int) ($queryParams['limit'] ?? 100)));

        return [
            'tier'  => $tier->value,
            'items' => $this->repository->listRecentTierSubscriptions($tier, $limit),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function handleInboundMutation(AppTier $tier, NewsletterSystemSyncDto $dto): array
    {
        $moduleName = $tier->isStorefront() ? 'shop_newsletter' : 'newsletter';
        $scopeId = $dto->recordId ?? 0;

        SyncExecutionContext::enter($moduleName, $scopeId);
        try {
            if ($dto->operation === 'sync_config') {
                return $this->applyInboundConfig($tier, $dto);
            }
            if ($dto->operation === 'delete' && $dto->recordId !== null) {
                $id = $this->repository->upsertTierSubscription($tier, ['special_access' => 3], $dto->recordId);

                return ['tier' => $tier->value, 'operation' => 'delete', 'record_id' => $id];
            }

            $id = $this->repository->upsertTierSubscription($tier, $dto->record, $dto->recordId);

            return ['tier' => $tier->value, 'operation' => 'upsert', 'record_id' => $id];
        } finally {
            SyncExecutionContext::leave($moduleName, $scopeId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function applyInboundConfig(AppTier $tier, NewsletterSystemSyncDto $dto): array
    {
        $config = $this->repository->config();
        $picklistCount = 0;
        if ($tier->isStorefront() && $dto->picklistValues !== []) {
            $picklistCount = $config->applyShopPicklistSync($dto->picklistHeader, $dto->picklistValues);
        }
        if ($dto->sharedSigningSecret !== '') {
            $config->persistEncryptedSetting(
                $tier,
                SqlNewsletterSystemSyncRepository::SETTING_SIGNING_SECRET,
                $dto->sharedSigningSecret,
                'Shared HMAC signing secret for cross-tier CRM <-> Shop newsletter unsubscribe links'
            );
        }
        if ($dto->storefrontBaseUrl !== '') {
            $config->persistPlainSetting(
                $tier,
                SqlNewsletterSystemSyncRepository::SETTING_STOREFRONT_URL,
                rtrim($dto->storefrontBaseUrl, '/'),
                'Canonical storefront HTTPS base URL for CRM newsletter unsubscribe links'
            );
        }

        return [
            'tier'              => $tier->value,
            'operation'         => 'sync_config',
            'dictionary_values' => $picklistCount,
            'secret_synced'     => $dto->sharedSigningSecret !== '',
            'base_url_synced'   => $dto->storefrontBaseUrl !== '',
        ];
    }
}
