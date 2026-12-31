<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\ConversionRequestDto;
use App\Core\Engine\Application\Dto\ConversionResultDto;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlConversionMappingRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Executes domain-level Inquiries, Carts, Opportunities, Quotes, and generic `#1019` conversion steps.
 */
final readonly class SalesConversionExecutor
{
    private string $tablePrefix;
    private CartConversionCatalogPricer $catalogPricer;
    private SoldItemsProvisioner $soldItemsProvisioner;
    private OpportunityRelationLinker $opportunityLinker;
    private SalesConversionPayloadBuilder $payloadBuilder;

    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        private LineItemsApplicationService $lineItemsService,
        private MetadataRepositoryInterface $metadataRepo,
        ?CartConversionCatalogPricer $catalogPricer = null,
        ?SoldItemsProvisioner $soldItemsProvisioner = null,
        ?OpportunityRelationLinker $opportunityLinker = null,
        ?SalesConversionPayloadBuilder $payloadBuilder = null,
        private ?CartConversionNotifierInterface $cartConversionNotifier = null,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix('workspace');
        $this->catalogPricer = $catalogPricer ?? new CartConversionCatalogPricer(tablePrefix: $this->tablePrefix);
        $this->soldItemsProvisioner = $soldItemsProvisioner ?? new SoldItemsProvisioner($this->tablePrefix);
        $this->opportunityLinker = $opportunityLinker ?? new OpportunityRelationLinker($this->tablePrefix);
        $this->payloadBuilder = $payloadBuilder
            ?? new SalesConversionPayloadBuilder(null, $this->pdo, $this->tablePrefix, $this->metadataRepo);
    }

    /** @param array<string, mixed> $inquiry  @param array<string, mixed> $spec */
    public function convertInquiryToOpportunity(
        ConversionRequestDto $request, PermissionContext $context, array $inquiry, array $spec
    ): ConversionResultDto {
        $sourceId = $request->sourceRecordId;
        $data = $this->payloadBuilder->buildInquiryToOpportunityData(
            $inquiry, $sourceId, (int) ($spec['sourceModuleId'] ?? 0), (int) ($spec['targetModuleId'] ?? 0), $spec
        );
        $targetId = $this->crudService->create('opportunities', $data, $context);
        $this->opportunityLinker->linkContact(
            $this->pdo, $targetId, (int) ($inquiry['contact_id'] ?? 0), $this->tablePrefix
        );
        $this->opportunityLinker->linkCatalogEntity(
            $this->pdo, $targetId, 'product', (int) ($inquiry['product_id'] ?? 0), 1.0, null, $this->tablePrefix
        );
        $this->opportunityLinker->linkCatalogEntity(
            $this->pdo, $targetId, 'service', (int) ($inquiry['service_id'] ?? 0), 1.0, null, $this->tablePrefix
        );

        $updateData = ['opportunity_id' => $targetId];
        if ($request->markSourceConverted) {
            $updateData = array_merge(
                $updateData,
                $this->resolveSourcePostUpdate($spec, ['inquiry_status' => 'converted'])
            );
        }
        $this->crudService->update('inquiries', $sourceId, $updateData, $context);

        return new ConversionResultDto(
            sourceModule: 'inquiries',
            sourceRecordId: $sourceId,
            targetModule: 'opportunities',
            targetRecordId: $targetId,
            redirectUrl: (string) ($spec['redirectBase'] ?? '/opportunities') . "/{$targetId}",
        );
    }

    /** @param array<string, mixed> $cart  @param array<string, mixed> $spec */
    public function convertCartToOpportunity(
        ConversionRequestDto $request, PermissionContext $context, array $cart, array $spec
    ): ConversionResultDto {
        $sourceId = $request->sourceRecordId;
        $cartModuleId = $this->resolveModuleId('carts', (int) ($spec['sourceModuleId'] ?? 0));
        $rawItems = $this->lineItemsService->getRecordItems($cartModuleId, $sourceId, $context);
        $prepared = $this->prepareCartPricing($rawItems, $cart, $request->recalculateCatalogPrices);
        $data = $this->payloadBuilder->buildCartToOpportunityData(
            $cart, $sourceId, $rawItems, $prepared['summary'],
            (int) ($spec['sourceModuleId'] ?? 0), (int) ($spec['targetModuleId'] ?? 0), $spec
        );

        $targetId = $this->crudService->create('opportunities', $data, $context);
        $this->opportunityLinker->linkContact(
            $this->pdo, $targetId, (int) ($cart['contact_id'] ?? 0), $this->tablePrefix
        );
        $copyFlag = $spec['copyLineItems'] ?? ($spec['copyInventoryItems'] ?? true);
        if (!empty($copyFlag)) {
            $this->opportunityLinker->linkLineItems($this->pdo, $targetId, $prepared['items'], $this->tablePrefix);
        }
        $this->crudService->update('carts', $sourceId, ['opportunity_id' => $targetId], $context);

        return new ConversionResultDto(
            sourceModule: 'carts', sourceRecordId: $sourceId, targetModule: 'opportunities', targetRecordId: $targetId,
            redirectUrl: (string) ($spec['redirectBase'] ?? '/opportunities') . "/{$targetId}",
            copiedItemsCount: count($prepared['items']),
            pricesRecalculated: $rawItems !== [] && $request->recalculateCatalogPrices,
        );
    }

    /** @param array<string, mixed> $cart  @param array<string, mixed> $spec */
    public function convertCartToDocument(
        ConversionRequestDto $request, PermissionContext $context, array $cart, array $spec
    ): ConversionResultDto {
        $sourceId = $request->sourceRecordId;
        $targetModule = $request->targetModule;
        $cartModuleId = $this->resolveModuleId('carts', (int) ($spec['sourceModuleId'] ?? 0));
        $targetModuleId = $this->resolveModuleId($targetModule, (int) ($spec['targetModuleId'] ?? 0));
        $rawItems = $this->lineItemsService->getRecordItems($cartModuleId, $sourceId, $context);
        $prepared = $this->prepareCartPricing($rawItems, $cart, $request->recalculateCatalogPrices);
        $copyFlag = $spec['copyLineItems'] ?? ($spec['copyInventoryItems'] ?? true);
        $items = !empty($copyFlag) ? $prepared['items'] : [];

        $data = $this->payloadBuilder->buildCartToDocumentData(
            $cart, $sourceId, $targetModule, $rawItems, $items, $prepared['summary'],
            [
                'source' => (int) ($spec['sourceModuleId'] ?? 0),
                'target' => (int) ($spec['targetModuleId'] ?? 0),
                'spec'   => $spec,
            ]
        );

        $targetId = $this->crudService->create($targetModule, $data, $context);
        $ownerId = !empty($cart['owner']) ? (int) $cart['owner'] : $context->actorUserId;
        if ($items !== []) {
            $this->lineItemsService->saveRecordItems($targetModuleId, $targetId, $items, $ownerId, $context);
        }
        if ($targetModule === 'orders'
            && $items !== []
            && $this->pdo !== null
            && SqlModuleCatalogReader::isRealDriver($this->pdo)
        ) {
            $this->soldItemsProvisioner->provisionFromOrderItems(
                $this->pdo, $targetId, $data, $items, $ownerId, $this->tablePrefix
            );
        }

        $fallbackStatus = $targetModule === 'quotes' ? 'converted_quote' : 'converted_order';
        $postUpdate = $this->resolveSourcePostUpdate($spec, ['cart_status' => $fallbackStatus]);
        $convertedStatus = (string) ($postUpdate['cart_status'] ?? $fallbackStatus);
        $linkCol = (string) ($spec['duplicateGuardField'] ?? ($targetModule === 'quotes' ? 'quote_id' : 'order_id'));
        $cartUpdate = [$linkCol => $targetId];
        if ($request->markSourceConverted) {
            $cartUpdate = array_merge($cartUpdate, $postUpdate);
        }
        $this->crudService->update('carts', $sourceId, $cartUpdate, $context);
        $this->cartConversionNotifier?->notifyCartConverted(
            $sourceId, $convertedStatus,
            $targetModule === 'quotes' ? $targetId : null,
            $targetModule === 'orders' ? $targetId : null
        );

        return new ConversionResultDto(
            sourceModule: 'carts', sourceRecordId: $sourceId, targetModule: $targetModule, targetRecordId: $targetId,
            redirectUrl: (string) ($spec['redirectBase'] ?? ('/' . $targetModule)) . "/{$targetId}",
            copiedItemsCount: count($items),
            pricesRecalculated: $rawItems !== [] && $request->recalculateCatalogPrices,
        );
    }

    /** @param array<string, mixed> $quote  @param array<string, mixed> $spec */
    public function convertQuoteToOrder(
        ConversionRequestDto $request, PermissionContext $context, array $quote, array $spec
    ): ConversionResultDto {
        $sourceId = $request->sourceRecordId;
        [$quoteModuleId, $quoteHasLineItems] = $this->resolveModuleIdAndLineItems(
            'quotes', (int) ($spec['sourceModuleId'] ?? 0)
        );
        [$orderModuleId, $orderHasLineItems] = $this->resolveModuleIdAndLineItems(
            'orders', (int) ($spec['targetModuleId'] ?? 0)
        );
        $copyFlag = $spec['copyLineItems'] ?? ($spec['copyInventoryItems'] ?? true);
        $shouldCopy = ($quoteHasLineItems && $orderHasLineItems) && !empty($copyFlag);
        $items = $shouldCopy ? $this->lineItemsService->getRecordItems($quoteModuleId, $sourceId, $context) : [];
        $data = $this->payloadBuilder->buildQuoteToOrderData(
            $quote, $sourceId, $quoteModuleId, $orderModuleId, $spec
        );

        $orderId = $this->crudService->create('orders', $data, $context);
        $preferredOwner = !empty($quote['owner']) ? (int) $quote['owner'] : $context->actorUserId;
        $ownerId = SqlNumberingPrefixRepository::resolveFallbackOwnerId(
            $this->pdo, $this->tablePrefix, $preferredOwner
        );

        if ($items !== []) {
            $this->lineItemsService->saveRecordItems($orderModuleId, $orderId, $items, $ownerId, $context);
            if ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo)) {
                $companyId = $data['company_id']
                    ?? ($data['account_id'] ?? ($quote['company_id'] ?? ($quote['account_id'] ?? null)));
                $orderMeta = array_merge($data, [
                    'company_id' => !empty($companyId) ? (int) $companyId : null,
                    'owner'      => $ownerId,
                ]);
                $this->soldItemsProvisioner->provisionFromOrderItems(
                    $this->pdo, $orderId, $orderMeta, $items, $ownerId, $this->tablePrefix
                );
            }
        }

        if ($request->markSourceConverted) {
            $postUpdate = $this->resolveSourcePostUpdate($spec, ['quote_stage' => 'accepted']);
            $this->crudService->update('quotes', $sourceId, $postUpdate, $context);
        }

        return new ConversionResultDto(
            sourceModule: 'quotes', sourceRecordId: $sourceId, targetModule: 'orders', targetRecordId: $orderId,
            redirectUrl: (string) ($spec['redirectBase'] ?? '/orders') . "/{$orderId}",
            copiedItemsCount: count($items),
        );
    }

    /** @param array<string, mixed> $opportunity  @param array<string, mixed> $spec */
    public function convertOpportunityToQuote(
        ConversionRequestDto $request, PermissionContext $context, array $opportunity, array $spec
    ): ConversionResultDto {
        $sourceId = $request->sourceRecordId;
        $oppModuleId = $this->resolveModuleId('opportunities', (int) ($spec['sourceModuleId'] ?? 0));
        $quoteModuleId = $this->resolveModuleId('quotes', (int) ($spec['targetModuleId'] ?? 0));
        $data = $this->payloadBuilder->buildOpportunityToQuoteData(
            $opportunity, $sourceId, $oppModuleId, $quoteModuleId, $spec
        );

        $quoteId = $this->crudService->create('quotes', $data, $context);
        if ($request->markSourceConverted) {
            $postUpdate = $this->resolveSourcePostUpdate($spec, ['opportunity_status' => 'quote']);
            if ($postUpdate !== []) {
                $this->crudService->update('opportunities', $sourceId, $postUpdate, $context);
            }
        }

        return new ConversionResultDto(
            sourceModule: 'opportunities', sourceRecordId: $sourceId, targetModule: 'quotes', targetRecordId: $quoteId,
            redirectUrl: (string) ($spec['redirectBase'] ?? '/quotes') . "/{$quoteId}",
        );
    }

    /** @param array<string, mixed> $sourceRecord  @param array<string, mixed> $spec */
    public function convertGenericRecord(
        ConversionRequestDto $request, PermissionContext $context, array $sourceRecord, array $spec
    ): ConversionResultDto {
        $sourceId = $request->sourceRecordId;
        $srcMod = $request->sourceModule;
        $dstMod = $request->targetModule;
        [$srcModId, $srcHasLines] = $this->resolveModuleIdAndLineItems($srcMod, (int) ($spec['sourceModuleId'] ?? 0));
        [$dstModId, $dstHasLines] = $this->resolveModuleIdAndLineItems($dstMod, (int) ($spec['targetModuleId'] ?? 0));
        $data = $this->payloadBuilder->buildGenericTransitionData(
            $sourceRecord, $sourceId, $spec, $srcModId, $dstModId
        );
        $targetId = $this->crudService->create($dstMod, $data, $context);

        $items = [];
        $copyFlag = $spec['copyLineItems'] ?? ($spec['copyInventoryItems'] ?? false);
        if (!empty($copyFlag) && $srcHasLines && $dstHasLines && $srcModId > 0 && $dstModId > 0) {
            $items = $this->lineItemsService->getRecordItems($srcModId, $sourceId);
            if ($items !== []) {
                $ownerId = !empty($sourceRecord['owner']) ? (int) $sourceRecord['owner'] : $context->actorUserId;
                $this->lineItemsService->saveRecordItems($dstModId, $targetId, $items, $ownerId);
            }
        }

        $sourceUpdate = [];
        if (!empty($spec['duplicateGuardField']) && is_string($spec['duplicateGuardField'])) {
            $sourceUpdate[$spec['duplicateGuardField']] = $targetId;
        }
        $polyLinkField = $spec['mappingRules']['polymorphic_source_link_field'] ?? null;
        if (is_string($polyLinkField) && $polyLinkField !== '') {
            $sourceUpdate[$polyLinkField] = "{$dstMod}:{$targetId}";
        }
        if ($request->markSourceConverted && is_array($spec['sourcePostUpdate'] ?? null)) {
            $sourceUpdate = array_merge($sourceUpdate, $spec['sourcePostUpdate']);
        }
        if ($sourceUpdate !== []) {
            $this->crudService->update($srcMod, $sourceId, $sourceUpdate, $context);
        }

        return new ConversionResultDto(
            sourceModule: $srcMod,
            sourceRecordId: $sourceId,
            targetModule: $dstMod,
            targetRecordId: $targetId,
            redirectUrl: (string) ($spec['redirectBase'] ?? ('/' . str_replace('_', '-', $dstMod))) . '/' . $targetId,
            copiedItemsCount: count($items),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @param array<string, mixed>             $cart
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    private function prepareCartPricing(array $rawItems, array $cart, bool $recalculateCatalogPrices): array
    {
        $baseCurrency = SqlConversionMappingRepository::resolveBaseCurrency($this->pdo, $this->tablePrefix);

        return $this->catalogPricer->prepareCartItems(
            $this->pdo,
            $rawItems,
            (string) ($cart['currency'] ?? $baseCurrency),
            (float) ($cart['exchange_rate'] ?? 1.0),
            $recalculateCatalogPrices
        );
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    private function resolveSourcePostUpdate(array $spec, array $fallback): array
    {
        $configured = $spec['sourcePostUpdate'] ?? null;

        return is_array($configured) && $configured !== [] ? $configured : $fallback;
    }

    private function resolveModuleId(string $moduleName, int $fallbackId): int
    {
        return $this->resolveModuleIdAndLineItems($moduleName, $fallbackId)[0];
    }

    /** @return array{0: int, 1: bool} */
    private function resolveModuleIdAndLineItems(string $moduleName, int $fallbackId): array
    {
        try {
            $mod = $this->metadataRepo->findModule($moduleName);

            return [$mod->id, $mod->hasLineItems];
        } catch (Exception $e) {
            error_log("[SalesConversionExecutor] metadata lookup fallback for {$moduleName}: " . $e->getMessage());

            return [$fallbackId, true];
        }
    }
}
