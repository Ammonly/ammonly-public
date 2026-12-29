<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlSoldItemsProvisioningRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Provisions CRM Sold Items (`{prefix}mod_sold_items_records`) from converted Quote or Cart line items,
 * resolving sequential codes from `#34 system_prefixes` and delegating SQL persistence to Infrastructure.
 */
final readonly class SoldItemsProvisioner
{
    private const int QUANTITY_PRECISION = 4;

    private string $tablePrefix;
    private SqlSoldItemsProvisioningRepository $repository;

    public function __construct(
        ?string $tablePrefix = null,
        ?SqlSoldItemsProvisioningRepository $repository = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::workspace()->prefix();
        $this->repository = $repository ?? new SqlSoldItemsProvisioningRepository();
    }

    /**
     * Provisions active Sold Items for product, service, and digital rows of a newly created Order.
     *
     * @param array<string, mixed>             $orderData
     * @param array<int, array<string, mixed>> $items
     */
    public function provisionFromOrderItems(
        PDO $pdo,
        int $orderId,
        array $orderData,
        array $items,
        int $ownerId,
        ?string $prefixOverride = null
    ): void {
        if ($orderId <= 0 || $items === []) {
            return;
        }

        $prefix = $prefixOverride ?? $this->tablePrefix;
        $tableName = SqlIdentifierValidator::assertIdentifier($prefix . 'mod_sold_items_records', 'sold items table');
        $companyId = $this->resolveFirstPositiveInt($orderData, 'company_id', 'account_id');
        $resolvedOwner = SqlNumberingPrefixRepository::resolveFallbackOwnerId($pdo, $prefix, $ownerId);
        $effectiveOwnerId = max(1, $resolvedOwner);

        foreach ($items as $item) {
            $binding = $this->resolveCatalogBinding((string) ($item['item_type'] ?? 'product'));
            if ($binding === null) {
                continue;
            }
            $soldItemNo = SqlNumberingPrefixRepository::allocateNextNumberForModule(
                'sold_items',
                $pdo,
                $prefix,
                $tableName
            );

            $payload = $this->buildSoldItemPayload(
                $item,
                $soldItemNo,
                $orderId,
                $companyId,
                $effectiveOwnerId,
                $binding
            );
            $this->repository->insertSoldItem($pdo, $prefix, $payload);
        }
    }

    /**
     * Builds the normalized persistence payload for a single sold item, preserving decimal quantities.
     *
     * @param array<string, mixed>         $item
     * @param array{0: string, 1: string}  $binding
     * @return array<string, mixed>
     */
    public function buildSoldItemPayload(
        array $item,
        string $soldItemNo,
        int $orderId,
        ?int $companyId,
        int $ownerId,
        array $binding
    ): array {
        [$itemType, $refModule] = $binding;
        $catalogId = $this->resolveFirstPositiveInt($item, 'item_id', 'product_id');

        return [
            'sold_item_no'     => $soldItemNo,
            'sold_item_name'   => (string) ($item['item_name'] ?? 'Sold Item'),
            'item_type'        => $itemType,
            'catalog_item_ref' => ($catalogId !== null && $catalogId > 0) ? "{$refModule}:{$catalogId}" : null,
            'status'           => 'active',
            'company_id'       => $companyId,
            'product_id'       => $itemType === 'product' ? $catalogId : null,
            'service_id'       => $itemType === 'service' ? $catalogId : null,
            'digital_id'       => $itemType === 'digital' ? $catalogId : null,
            'order_id'         => $orderId,
            'quantity'         => self::normalizeQuantity($item['quantity'] ?? 1.0),
            'owner_id'         => $ownerId,
        ];
    }

    /**
     * Normalizes positive integer or decimal quantities (preserving fractional values like 2.5 or 0.25).
     */
    public static function normalizeQuantity(mixed $rawQuantity): float
    {
        $value = self::parseQuantityFloat($rawQuantity);
        if ($value === null || !is_finite($value) || $value <= 0.0) {
            return 1.0;
        }

        return round($value, self::QUANTITY_PRECISION);
    }

    private static function parseQuantityFloat(mixed $rawQuantity): ?float
    {
        if (is_int($rawQuantity) || is_float($rawQuantity)) {
            return (float) $rawQuantity;
        }
        if (is_string($rawQuantity)) {
            $normalized = str_replace([' ', ','], ['', '.'], trim($rawQuantity));
            if ($normalized !== '' && is_numeric($normalized)) {
                return (float) $normalized;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null */
    private function resolveCatalogBinding(string $rawType): ?array
    {
        return match (strtolower(trim($rawType))) {
            'product', 'products' => ['product', 'products'],
            'service', 'services' => ['service', 'services'],
            'digital', 'digitals' => ['digital', 'digitals'],
            default               => null,
        };
    }

    /** @param array<string, mixed> $data */
    private function resolveFirstPositiveInt(array $data, string $primaryKey, string $fallbackKey): ?int
    {
        if (!empty($data[$primaryKey])) {
            return (int) $data[$primaryKey];
        }

        return !empty($data[$fallbackKey]) ? (int) $data[$fallbackKey] : null;
    }
}
