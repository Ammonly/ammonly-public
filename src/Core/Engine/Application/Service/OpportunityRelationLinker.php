<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Repository\SqlOpportunityRelationRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Links Contacts, Products, Services, and Cart items to newly converted Opportunities.
 */
final readonly class OpportunityRelationLinker
{
    private string $tablePrefix;
    private SqlOpportunityRelationRepository $repository;

    public function __construct(
        ?string $tablePrefix = null,
        ?SqlOpportunityRelationRepository $repository = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix('workspace');
        $this->repository = $repository ?? new SqlOpportunityRelationRepository();
    }

    public function linkContact(?PDO $pdo, int $opportunityId, int $contactId, ?string $prefix = null): void
    {
        if ($pdo === null || $opportunityId <= 0 || $contactId <= 0) {
            return;
        }

        $this->repository->linkContact($pdo, $opportunityId, $contactId, $prefix ?? $this->tablePrefix);
    }

    /** @param array<int, array<string, mixed>> $items */
    public function linkLineItems(
        ?PDO $pdo,
        int $opportunityId,
        array $items,
        ?string $prefix = null
    ): void {
        if ($pdo === null || $opportunityId <= 0) {
            return;
        }

        foreach ($items as $item) {
            $entityId = $this->extractEntityId($item);
            $rawType = strtolower((string) ($item['item_type'] ?? 'product'));
            $kind = in_array($rawType, ['service', 'services'], true) ? 'service' : 'product';
            $qty = max(1.0, (float) ($item['quantity'] ?? 1.0));
            $unitPrice = (float) ($item['unit_price'] ?? 0.0);

            if ($entityId > 0) {
                $this->linkCatalogEntity($pdo, $opportunityId, $kind, $entityId, $qty, $unitPrice, $prefix);
            }
        }
    }

    public function linkCatalogEntity(
        ?PDO $pdo,
        int $opportunityId,
        string $kind,
        int $entityId,
        float $quantity,
        ?float $priceOverride = null,
        ?string $prefix = null
    ): void {
        if ($pdo === null || $opportunityId <= 0 || $entityId <= 0) {
            return;
        }

        $this->repository->linkCatalogEntity(
            $pdo,
            $opportunityId,
            $kind,
            $entityId,
            $quantity,
            $priceOverride,
            $prefix ?? $this->tablePrefix
        );
    }

    /** @param array<string, mixed> $item */
    private function extractEntityId(array $item): int
    {
        if (!empty($item['item_id'])) {
            return (int) $item['item_id'];
        }

        return !empty($item['product_id']) ? (int) $item['product_id'] : 0;
    }
}
