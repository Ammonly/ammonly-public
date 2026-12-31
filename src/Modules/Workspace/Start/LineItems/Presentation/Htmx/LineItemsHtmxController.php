<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use Twig\Environment as TwigEnvironment;
use App\Core\Engine\Application\Security\{PermissionContextFactory, PermissionGuard};
use App\Core\Engine\Application\Service\{
    LineItemsApplicationService, LineItemsCalculationService, UniversalCrudService, UniversalCrudServiceInterface
};
use App\Core\Engine\Domain\Exception\{ModuleNotFoundException, PermissionDeniedException, RecordNotFoundException};
use App\Core\Engine\Domain\Model\{ModuleMetadata, PermissionContext};
use App\Modules\Workspace\Start\LineItems\Application\Service\{
    LineItemCatalogProvider, LineItemCurrencyResolver, LineItemRecordSynchronizer, LineItemRowHydrator,
    LineItemViewModelBuilder
};
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Shared\Infrastructure\Http\HtmxTriggerResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;

/**
 * HTMX controller for interactive line items table in document views (Quotes, Orders, Invoices).
 */
final class LineItemsHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string TEMPLATE_ITEMS_TABLE = 'line_items/partials/items_table.twig';
    private const string MSG_ACCESS_DENIED = 'Access denied.';
    private const string MSG_MODULE_NOT_FOUND = 'Module not found.';

    private readonly LineItemsCalculationService $calculationService;
    private readonly LineItemRowHydrator $rowHydrator;
    private readonly LineItemCatalogProvider $catalogProvider;
    private readonly LineItemRecordSynchronizer $recordSynchronizer;
    private readonly LineItemCurrencyResolver $currencyResolver;
    private readonly LineItemViewModelBuilder $viewModelBuilder;
    private readonly ?PermissionGuard $permissionGuard;
    private readonly ?PermissionContextFactory $contextFactory;
    private readonly ?UniversalCrudServiceInterface $crudService;

    /** @param array<string, mixed> $options Optional collaborators and security guards. */
    public function __construct(
        private readonly LineItemsApplicationService $inventoryService,
        private readonly TwigEnvironment $twig,
        private readonly Psr17Factory $psr17Factory,
        ?LineItemCurrencyResolver $currencyResolver = null,
        array $options = [],
    ) {
        $this->permissionGuard = ($options['permissionGuard'] ?? null) instanceof PermissionGuard
            ? $options['permissionGuard'] : null;
        $this->contextFactory = ($options['contextFactory'] ?? null) instanceof PermissionContextFactory
            ? $options['contextFactory'] : null;
        $this->crudService = ($options['crudService'] ?? null) instanceof UniversalCrudServiceInterface
            ? $options['crudService'] : null;
        $this->calculationService = ($options['calculationService'] ?? null) instanceof LineItemsCalculationService
            ? $options['calculationService'] : new LineItemsCalculationService();
        $this->rowHydrator = ($options['rowHydrator'] ?? null) instanceof LineItemRowHydrator
            ? $options['rowHydrator'] : new LineItemRowHydrator();
        $this->currencyResolver = $currencyResolver ?? LineItemCurrencyResolver::fromOptions(null, $options);
        [$this->catalogProvider, $this->recordSynchronizer, $this->viewModelBuilder] =
            LineItemViewModelBuilder::createCollaborators(
                $this->inventoryService->getMetadataRepository(), $this->permissionGuard, $options
            );
    }

    /** Clears cached catalog items (useful for testing or catalog updates). */
    public static function clearCatalogCache(): void { LineItemCatalogProvider::clearCache(); }

    /** Renders inventory line items table for a record (GET /htmx/line-items/{module}/{recordId}/items). */
    public function items(ServerRequestInterface $request, string $moduleName, int $recordId): ResponseInterface
    {
        $denied = $this->authorizeAccess($request, $moduleName, $recordId, 'view', $ctx, $module);
        if ($denied !== null || $module === null) {
            return $denied ?? $this->alertResponse(self::MSG_MODULE_NOT_FOUND, 404);
        }

        if ($recordId <= 0) {
            $fields = $this->inventoryService->getLineItemFields((int) $module->id);
            $items = [$this->calculationService->createDefaultItemRow(10, 'product')];
        } else {
            $items = $this->recordSynchronizer->loadRecordItems(
                $moduleName, (int) $module->id, $recordId, $fields, $this->inventoryService, $ctx
            );
            $items = $items === []
                ? [$this->calculationService->createDefaultItemRow(10, 'product')]
                : $this->rowHydrator->ensureGroupNames($items);
        }

        $features = $this->viewModelBuilder->detectActiveFeatures();
        $effectiveGuard = $this->resolveEffectiveGuard();
        $items = $this->viewModelBuilder->hydrateMissingCatalogNames($items, $features, $ctx, $effectiveGuard);
        $modes = $this->viewModelBuilder->loadRecordModes((string) $module->tableName, $recordId, $module->name);
        $modes['enable_discounts'] = $features['discounts'] && $modes['discount_mode'] !== 'disabled';
        $modes['enable_taxes'] = $features['taxes'] && $modes['tax_mode'] !== 'disabled';
        $modes['enable_currencies'] = $features['currencies'] && $modes['currency_mode'] !== 'disabled';

        $isQuantitative = ModuleMetadata::matchesBootstrapCapability($module->name, 'quantitative_line_items');
        $currencies = $isQuantitative ? [] : $this->currencyResolver->getActiveCurrencies();
        $baseCurrency = $isQuantitative ? '' : $this->currencyResolver->resolveBaseCurrencyCode($currencies);
        $defCurr = $currencies[0] ?? ['code' => $baseCurrency, 'symbol' => $baseCurrency, 'exchange_rate' => 1.0];
        $currencyCode = (!$isQuantitative && $modes['enable_currencies'])
            ? (string) ($items[0]['currency'] ?? $defCurr['code']) : $baseCurrency;
        $exchangeRate = (!$isQuantitative && $modes['enable_currencies'])
            ? (float) ($items[0]['exchange_rate'] ?? $defCurr['exchange_rate']) : 1.0;

        $calculated = $this->calculationService->calculateItemsSummary(
            $items, $currencyCode, $exchangeRate, $modes['enable_discounts'],
            $modes['enable_taxes'], $modes['enable_currencies'],
            $this->currencyResolver->buildCurrencyRatesMap($currencies)
        );
        $envelope = $this->viewModelBuilder->buildContextEnvelope(
            $modes, $currencies, $currencyCode, $exchangeRate, $features, $baseCurrency
        );
        $viewParams = $this->viewModelBuilder->buildViewParams(
            $module, $recordId, $fields, $calculated, $envelope,
            ['actor_context' => $ctx, 'permission_guard' => $effectiveGuard]
        );

        return $this->htmlResponse($this->twig->render(self::TEMPLATE_ITEMS_TABLE, $viewParams));
    }

    /** Recalculates items live without saving (POST /htmx/line-items/{module}/{recordId}/calculate). */
    public function calculate(ServerRequestInterface $request, string $moduleName, int $recordId): ResponseInterface
    {
        $denied = $this->authorizeAccess($request, $moduleName, $recordId, 'view', $ctx, $module);
        if ($denied !== null || $module === null) {
            return $denied ?? $this->alertResponse(self::MSG_MODULE_NOT_FOUND, 404);
        }

        $fields = $this->inventoryService->getLineItemFields($module->id);
        $body = RequestValidationService::extractBody($request);
        $rawItems = $this->prepareItemsForCalculation($body, $ctx);

        $features = $this->viewModelBuilder->detectActiveFeatures();
        $modes = $this->viewModelBuilder->resolveRequestModes(
            $this->rowHydrator, $this->currencyResolver, $body, $features, $rawItems, $module->name
        );
        $isQuantitative = ModuleMetadata::matchesBootstrapCapability($module->name, 'quantitative_line_items');
        [$currencies, $currencyCode, $exchangeRate, $currencyRates] =
            $this->resolveCurrencyState($body, $modes, $isQuantitative);

        if ((bool) $modes['enable_currencies'] && $modes['currency_mode'] === 'global') {
            $rawItems = $this->viewModelBuilder->applyCurrencyPricing(
                $this->calculationService, $rawItems, $body, $currencyCode, $exchangeRate, $currencyRates
            );
        }

        $calculated = $this->calculationService->calculateItemsSummary(
            $rawItems, $currencyCode, $exchangeRate,
            (bool) $modes['enable_discounts'], (bool) $modes['enable_taxes'],
            (bool) $modes['enable_currencies'], $currencyRates
        );
        $envelope = $this->viewModelBuilder->buildContextEnvelope(
            $modes, $currencies, $currencyCode, $exchangeRate, $features
        );
        $hxTarget = trim($request->getHeaderLine('HX-Target'));
        $extraOpts = [
            'is_fullscreen' => !empty($body['is_fullscreen']),
            'actor_context' => $ctx,
            'permission_guard' => $this->resolveEffectiveGuard(),
        ];
        if (str_starts_with($hxTarget, 'line-items-form-region-')) {
            $extraOpts['partial_form_only'] = true;
        }
        $viewParams = $this->viewModelBuilder->buildViewParams(
            $module, $recordId, $fields, $calculated, $envelope, $extraOpts
        );

        return $this->htmlResponse($this->twig->render(self::TEMPLATE_ITEMS_TABLE, $viewParams));
    }

    /** Saves line items to database (POST /htmx/line-items/{module}/{recordId}/save-items). */
    public function save(ServerRequestInterface $request, string $moduleName, int $recordId): ResponseInterface
    {
        try {
            $denied = $this->authorizeAccess(
                $request, $moduleName, $recordId, $recordId > 0 ? 'edit' : 'create', $ctx, $module
            );
            if ($denied !== null || $module === null) {
                return $denied ?? $this->alertResponse(self::MSG_MODULE_NOT_FOUND, 404);
            }
            $body = RequestValidationService::extractBody($request);
            $submittedItems = (isset($body['items']) && is_array($body['items'])) ? $body['items'] : [];
            $effectiveGuard = $this->resolveEffectiveGuard();
            $features = $this->viewModelBuilder->detectActiveFeatures();
            $catalog = $this->catalogProvider->getCatalogItems(
                $features['products'] ?? false, $features['services'] ?? false,
                $features['digitals'] ?? false, $ctx, $effectiveGuard
            );
            $rawItems = $this->rowHydrator->hydrateItemsFromRequest($submittedItems, $catalog);
            $modes = $this->viewModelBuilder->resolveRequestModes(
                $this->rowHydrator, $this->currencyResolver, $body, $features, $rawItems, $module->name
            );
            [$body['discount_mode'], $body['tax_mode'], $body['currency_mode']] = [
                $modes['discount_mode'], $modes['tax_mode'], $modes['currency_mode'],
            ];
            $isQuantitative = ModuleMetadata::matchesBootstrapCapability($module->name, 'quantitative_line_items');
        [$currencies, $currencyCode, $exchangeRate, $currencyRates] =
            $this->resolveCurrencyState($body, $modes, $isQuantitative);
            [$body['resolved_currency'], $body['resolved_exchange_rate']] = [$currencyCode, $exchangeRate];

            if ((bool) $modes['enable_currencies'] && $modes['currency_mode'] === 'global') {
                foreach ($rawItems as &$item) {
                    $item['currency'] = $currencyCode;
                    $item['exchange_rate'] = $exchangeRate;
                }
                unset($item);
            }

            $calculated = $this->calculationService->calculateItemsSummary(
                $rawItems, $currencyCode, $exchangeRate,
                (bool) $modes['enable_discounts'], (bool) $modes['enable_taxes'],
                (bool) $modes['enable_currencies'], $currencyRates
            );

            if ($recordId > 0) {
                $this->recordSynchronizer->persistSavedItems(
                    $module, $moduleName, $recordId, $calculated['items'], $body, $this->inventoryService, $ctx
                );
            }

            $fields = $this->inventoryService->getLineItemFields($module->id);
            $envelope = $this->viewModelBuilder->buildContextEnvelope(
                $modes, $currencies, $currencyCode, $exchangeRate, $features
            );
            $viewParams = $this->viewModelBuilder->buildViewParams(
                $module, $recordId, $fields, $calculated, $envelope, [
                    'saved_success' => true, 'is_fullscreen' => !empty($body['is_fullscreen']),
                    'actor_context' => $ctx, 'permission_guard' => $effectiveGuard,
                ]
            );
            return HtmxTriggerResponder::withTriggers(
                $this->htmlResponse($this->twig->render(self::TEMPLATE_ITEMS_TABLE, $viewParams)),
                ['recordUpdated' => [
                    'id' => $recordId, 'module' => $moduleName,
                    'currency' => $currencyCode, 'exchange_rate' => $exchangeRate, 'summary' => $calculated['summary'],
                ]]
            );
        } catch (Exception $e) {
            error_log('[LineItemsHtmxController] Save failed: ' . $e->getMessage());
            return $this->alertResponse('Failed to save inventory items.', 400);
        }
    }

    private function authorizeAccess(
        ServerRequestInterface $request, string $moduleName, int $recordId, string $action,
        ?PermissionContext &$resolvedContext = null, ?ModuleMetadata &$resolvedModule = null
    ): ?ResponseInterface {
        $attr = $request->getAttribute(PermissionContext::class);
        $resolvedContext = $attr instanceof PermissionContext
            ? $attr : $this->contextFactory?->createFromRequest($request);
        if ($resolvedContext === null || !$resolvedContext->isAuthenticated()) {
            return $this->alertResponse('Authentication required.', 401);
        }
        $guard = $this->resolveEffectiveGuard();
        $allowed = $guard !== null
            && $this->isModuleOperationPermitted($guard, $resolvedContext, $moduleName, $recordId, $action);
        if (!$allowed || ($recordId > 0 && $this->crudService === null)) {
            return $this->alertResponse(self::MSG_ACCESS_DENIED, 403);
        }

        return $this->assertInventoryModuleSupported($moduleName, $resolvedModule)
            ?? ($recordId > 0
                ? $this->authorizeCrudRecordAccess($guard, $resolvedContext, $moduleName, $recordId, $action)
                : null);
    }

    private function assertInventoryModuleSupported(
        string $moduleName, ?ModuleMetadata &$resolvedModule = null
    ): ?ResponseInterface {
        try {
            $resolvedModule = $this->inventoryService->findModule($moduleName);
        } catch (ModuleNotFoundException) {
            return $this->alertResponse(self::MSG_MODULE_NOT_FOUND, 404);
        }

        $supportsInventory = $resolvedModule->hasLineItems
            || ModuleMetadata::matchesBootstrapCapability($resolvedModule->name, 'line_items')
            || $this->inventoryService->getLineItemFields((int) $resolvedModule->id) !== [];

        return $supportsInventory
            ? null : $this->alertResponse('Module does not support inventory items.', 404);
    }

    private function isModuleOperationPermitted(
        PermissionGuard $guard, PermissionContext $ctx, string $moduleName, int $recordId, string $action
    ): bool {
        if ($action !== 'view' && $action !== 'read') {
            return $guard->canAction($ctx, $action, $moduleName);
        }

        return $guard->canView($ctx, 'module', $moduleName)
            || ($recordId <= 0
                && ($guard->canAction($ctx, 'create', $moduleName) || $guard->canAction($ctx, 'view', $moduleName)));
    }

    private function resolveEffectiveGuard(): ?PermissionGuard
    {
        return $this->permissionGuard
            ?? ($this->crudService instanceof UniversalCrudService ? $this->crudService->getPermissionGuard() : null);
    }

    private function authorizeCrudRecordAccess(
        PermissionGuard $guard, PermissionContext $ctx, string $moduleName, int $recordId, string $action
    ): ?ResponseInterface {
        try {
            $record = $this->crudService?->read($moduleName, $recordId, $ctx) ?? [];
        } catch (PermissionDeniedException | RecordNotFoundException $e) {
            $isNotFound = $e instanceof RecordNotFoundException;
            return $this->alertResponse(
                $isNotFound ? 'Record not found.' : 'Access denied to record.', $isNotFound ? 404 : 403
            );
        }
        if (isset($record['special_access']) && (int) $record['special_access'] !== 1) {
            return $this->alertResponse('Record not found.', 404);
        }
        $op = $action === 'view' ? 'read' : 'edit';
        $canRec = $guard->canRecord($ctx, $record + ['module_name' => $moduleName], $op);
        $isLocked = $op !== 'read'
            && (new BusinessRecordStateLockGuard())->detectMutationBlockReason(
                $moduleName, $record, 'edit_items', [], [], $ctx, $guard
            ) !== null;
        $msg = $isLocked ? 'Record is locked and cannot be modified.' : self::MSG_ACCESS_DENIED;

        return (!$canRec || $isLocked) ? $this->alertResponse($msg, 403) : null;
    }

    private function alertResponse(string $message, int $status): ResponseInterface
    {
        return $this->htmlResponse("<div class='alert alert-danger mb-3'>{$message}</div>", $status);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $modes
     * @return array{0: array<int, array<string, mixed>>, 1: string, 2: float, 3: array<string, float>}
     */
    private function resolveCurrencyState(array $body, array $modes, bool $isQuantitative = false): array
    {
        if ($isQuantitative) {
            return [[], '', 1.0, []];
        }
        $enableCurrencies = (bool) $modes['enable_currencies'];
        $currencies = $this->currencyResolver->getActiveCurrencies();
        $baseCurrency = $this->currencyResolver->resolveBaseCurrencyCode($currencies);
        $currencyCode = $enableCurrencies ? strtoupper((string) ($body['currency'] ?? $baseCurrency)) : $baseCurrency;
        $exchangeRate = $enableCurrencies
            ? $this->calculationService->resolveExchangeRate($body, $currencyCode, $currencies) : 1.0;

        return [$currencies, $currencyCode, $exchangeRate, $this->currencyResolver->buildCurrencyRatesMap($currencies)];
    }

    /** @param array<string, mixed> $body @return array<int, array<string, mixed>> */
    private function prepareItemsForCalculation(array $body, ?PermissionContext $ctx = null): array
    {
        $rawItems = (isset($body['items']) && is_array($body['items'])) ? array_values($body['items']) : [];
        $needsCatalog = array_any(
            $rawItems,
            static fn(mixed $r): bool => is_array($r) && (int) ($r['item_id'] ?? 0) > 0
                && (trim((string) ($r['item_name'] ?? '')) === '' || !isset($r['unit_price']))
        );
        $catalog = [];
        if ($needsCatalog) {
            $features = $this->viewModelBuilder->detectActiveFeatures();
            $catalog = $this->catalogProvider->getCatalogItems(
                $features['products'] ?? false, $features['services'] ?? false,
                $features['digitals'] ?? false, $ctx, $this->resolveEffectiveGuard()
            );
        }
        $rawItems = $this->rowHydrator->hydrateItemsFromRequest($rawItems, $catalog);
        $rawItems = $this->calculationService->processRowMutations($body, $rawItems);

        return $rawItems === []
            ? [$this->calculationService->createDefaultItemRow(10, 'product')]
            : $this->rowHydrator->ensureGroupNames($rawItems);
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
