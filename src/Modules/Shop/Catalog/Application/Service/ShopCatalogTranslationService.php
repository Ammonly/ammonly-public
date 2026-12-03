<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Catalog\Application\DTO\ShopCatalogTranslationUpsertDto;
use App\Modules\Shop\Catalog\Domain\Model\{CatalogEntityTranslation, Product, ShopService};
use App\Modules\Shop\Catalog\Domain\Repository\ShopCatalogTranslationRepositoryInterface;

/**
 * Application service orchestrating `1:M` localized overlays, slug resolution, and CRUD
 * for `Product` and `ShopService` entities in Tier 4 Shop.
 */
final readonly class ShopCatalogTranslationService
{
    public function __construct(
        private ShopCatalogTranslationRepositoryInterface $repository
    ) {
    }

    /**
     * @param list<Product> $products
     * @return list<Product>
     */
    public function overlayProducts(array $products, string $locale): array
    {
        $norm = strtolower(trim($locale));
        if ($products === [] || $norm === '' || $norm === '*') {
            return $products;
        }
        $ids = array_map(static fn(Product $p): int => $p->id, $products);
        $map = $this->repository->findBatchForEntities('product', $ids, $norm);
        if ($map === []) {
            return $products;
        }

        return array_map(
            static fn(Product $p): Product => isset($map[$p->id]) ? $p->withTranslationOverlay($map[$p->id]) : $p,
            $products
        );
    }

    /**
     * @param list<ShopService> $services
     * @return list<ShopService>
     */
    public function overlayServices(array $services, string $locale): array
    {
        $norm = strtolower(trim($locale));
        if ($services === [] || $norm === '' || $norm === '*') {
            return $services;
        }
        $ids = array_map(static fn(ShopService $s): int => $s->id, $services);
        $map = $this->repository->findBatchForEntities('service', $ids, $norm);
        if ($map === []) {
            return $services;
        }

        return array_map(
            static fn(ShopService $s): ShopService =>
                isset($map[$s->id]) ? $s->withTranslationOverlay($map[$s->id]) : $s,
            $services
        );
    }

    /**
     * @return array{
     *     product: Product, base_slug: string, matched_locale: ?string,
     *     translations: array<string, CatalogEntityTranslation>
     * }|null
     */
    public function resolveProductByIdentifier(
        ShopCatalogService $catalog, string|int $identifier, string $activeLocale = '*'
    ): ?array {
        $matchedLocale = null;
        $base = is_numeric($identifier)
            ? $catalog->getProduct((int) $identifier)
            : $catalog->getProductBySlug((string) $identifier);
        if ($base === null && !is_numeric($identifier)) {
            $transHit = $this->repository->findByLocalizedSlug('product', (string) $identifier, $activeLocale);
            if ($transHit !== null) {
                $base = $catalog->getProduct($transHit->entityId);
                $matchedLocale = $transHit->languageCode;
            }
        }
        if ($base === null || !$base->isAvailableForSale()) {
            return null;
        }
        $translations = $this->repository->findTranslationsForEntity('product', $base->id);
        $overlayLang = $matchedLocale ?? $this->pickTranslationKey($translations, $activeLocale);
        $overlaid = ($overlayLang !== null && isset($translations[$overlayLang]))
            ? $base->withTranslationOverlay($translations[$overlayLang])
            : $base;

        return [
            'product'        => $overlaid,
            'base_slug'      => $base->slug,
            'matched_locale' => $matchedLocale,
            'translations'   => $translations,
        ];
    }

    /**
     * @return array{
     *     service: ShopService, base_slug: string, matched_locale: ?string,
     *     translations: array<string, CatalogEntityTranslation>
     * }|null
     */
    public function resolveServiceByIdentifier(
        ShopCatalogService $catalog, string|int $identifier, string $activeLocale = '*'
    ): ?array {
        $matchedLocale = null;
        $base = is_numeric($identifier)
            ? $catalog->getService((int) $identifier)
            : $catalog->getServiceBySlug((string) $identifier);
        if ($base === null && !is_numeric($identifier)) {
            $transHit = $this->repository->findByLocalizedSlug('service', (string) $identifier, $activeLocale);
            if ($transHit !== null) {
                $base = $catalog->getService($transHit->entityId);
                $matchedLocale = $transHit->languageCode;
            }
        }
        if ($base === null || !$base->isAvailableForSale()) {
            return null;
        }
        $translations = $this->repository->findTranslationsForEntity('service', $base->id);
        $overlayLang = $matchedLocale ?? $this->pickTranslationKey($translations, $activeLocale);
        $overlaid = ($overlayLang !== null && isset($translations[$overlayLang]))
            ? $base->withTranslationOverlay($translations[$overlayLang])
            : $base;

        return [
            'service'        => $overlaid,
            'base_slug'      => $base->slug,
            'matched_locale' => $matchedLocale,
            'translations'   => $translations,
        ];
    }

    /**
     * @param 'product'|'service' $entityType
     * @return array<string, CatalogEntityTranslation>|null Null when parent entity does not exist.
     */
    public function listTranslations(string $entityType, int $entityId): ?array
    {
        if (!$this->repository->parentEntityExists($entityType, $entityId)) {
            return null;
        }
        return $this->repository->findTranslationsForEntity($entityType, $entityId);
    }

    /** @param 'product'|'service' $entityType */
    public function upsertTranslation(
        string $entityType, int $entityId, string $languageCode, ShopCatalogTranslationUpsertDto $dto
    ): CatalogEntityTranslation {
        return $this->repository->upsertTranslation($dto->toDomainModel($entityType, $entityId, $languageCode));
    }

    /** @param 'product'|'service' $entityType */
    public function deleteTranslation(string $entityType, int $entityId, string $languageCode): bool
    {
        return $this->repository->deleteTranslation($entityType, $entityId, $languageCode);
    }

    /**
     * @param 'product'|'service' $entityType
     * @param list<int>           $entityIds
     * @return array<int, array<string, CatalogEntityTranslation>>
     */
    public function listAllTranslationsBatch(string $entityType, array $entityIds): array
    {
        return $this->repository->findAllTranslationsBatch($entityType, $entityIds);
    }

    /** @param array<string, CatalogEntityTranslation> $translations */
    public function pickTranslationKey(array $translations, string $locale): ?string
    {
        $norm = strtolower(trim($locale));
        if ($norm === '' || $norm === '*') {
            return null;
        }
        if (isset($translations[$norm])) {
            return $norm;
        }
        $short = substr($norm, 0, 2);
        return isset($translations[$short]) ? $short : null;
    }
}
