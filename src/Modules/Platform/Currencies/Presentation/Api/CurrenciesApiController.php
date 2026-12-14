<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Currencies\Application\DTO\CurrencyCreateDto;
use App\Modules\Currencies\Application\DTO\CurrencyRateUpdateDto;
use App\Modules\Currencies\Application\DTO\CurrencyStatusUpdateDto;
use App\Modules\Currencies\Application\DTO\CurrencyUpdateDto;
use App\Modules\Currencies\Application\Service\CurrencySyncServiceInterface;
use App\Modules\Currencies\Application\Service\CurrencyTierScopeResolver;
use App\Modules\Currencies\Domain\Model\Currency;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * REST API controller for 4-tier Currency management and live exchange-rate synchronization (`/api/v1/currencies*`).
 */
final readonly class CurrenciesApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'currencies';
    private const string ERR_NOT_FOUND = 'Currency not found.';
    private const string ERR_VALIDATION = 'Validation failed.';
    private const string DEFAULT_BASE_CURRENCY = 'EUR';

    private CurrencyTierScopeResolver $scopeResolver;
    private RequestValidationService $validator;

    public function __construct(
        CurrencyRepositoryInterface $currencyRepository,
        CurrencySyncServiceInterface $syncService,
        private Psr17Factory $psr17Factory,
        private ?TranslatorInterface $translator = null,
        private ?PermissionGuard $permissionGuard = null,
        ?CurrencyTierScopeResolver $scopeResolver = null,
        ?RequestValidationService $validator = null,
    ) {
        $this->scopeResolver = $scopeResolver ?? new CurrencyTierScopeResolver($currencyRepository, $syncService);
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $scope = $this->resolveScope($request);
        $params = $request->getQueryParams();
        $onlyActive = !isset($params['all']) || $params['all'] !== '1';
        $entities = $onlyActive ? $scope['repository']->findActive() : $scope['repository']->findAll();

        return $this->ok($scope['tier'], [
            'integration' => $scope['integration'],
            'data'        => array_map(static fn(Currency $c): array => $c->toArray(), $entities),
        ]);
    }

    public function detail(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $scope = $this->resolveScope($request);
        $currency = $scope['repository']->findByCode($this->extractCode($request, $code));

        return $currency === null
            ? $this->fail(self::ERR_NOT_FOUND, 404)
            : $this->ok($scope['tier'], ['data' => $currency->toArray()]);
    }

    public function sync(?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($request === null || ($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied ?? $this->fail('Authentication required.', 401);
        }

        $scope = $this->resolveScope($request);
        try {
            return $this->ok($scope['tier'], [
                'message' => $this->translate('currencies.sync.success', 'Exchange rates synchronized successfully.'),
                'data'    => $scope['sync_service']->syncRates(),
            ]);
        } catch (Exception $e) {
            error_log('[CurrenciesApiController::sync] ' . $e->getMessage());
            $fallback = 'Failed to synchronize exchange rates with active provider.';

            return $this->fail($this->translate('currencies.sync.failed', $fallback), 502);
        }
    }

    public function updateRate(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        [$err, $dto] = $this->authorizeAndValidate($request, 'edit', CurrencyRateUpdateDto::class);
        if ($err !== null || !$dto instanceof CurrencyRateUpdateDto) {
            return $err ?? $this->fail(self::ERR_VALIDATION, 422);
        }

        $scope = $this->resolveScope($request, $dto->tier);
        $resolvedCode = $this->extractCode($request, $code);
        $currency = $scope['repository']->findByCode($resolvedCode);
        if (($guardErr = $this->assertMutableCurrency($currency)) !== null) {
            return $guardErr;
        }

        $newRate = round($dto->exchangeRate, 8);
        $today = date('Y-m-d');
        $scope['repository']->updateRate($resolvedCode, $newRate, 'CUSTOM', $today);
        $scope['repository']->recordRateHistory($resolvedCode, $newRate, 'CUSTOM', $today, 'MANUAL');

        return $this->ok($scope['tier'], [
            'message' => $this->translate(
                'currencies.rate_updated',
                "Exchange rate for {$resolvedCode} has been updated to {$newRate}.",
                ['code' => $resolvedCode, 'rate' => (string) $newRate]
            ),
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        [$err, $dto] = $this->authorizeAndValidate($request, 'create', CurrencyCreateDto::class);
        if ($err !== null || !$dto instanceof CurrencyCreateDto) {
            return $err ?? $this->fail(self::ERR_VALIDATION, 422);
        }

        $scope = $this->resolveScope($request, $dto->tier);
        $code = strtoupper(trim($dto->code));
        if ($scope['repository']->findByCode($code) !== null) {
            return $this->fail("Currency {$code} already exists.", 409);
        }

        $symbol = trim($dto->symbol) !== '' ? trim($dto->symbol) : $code;
        $currency = Currency::createNew(
            $code,
            $dto->name,
            $symbol,
            $dto->exchangeRate,
            $dto->isActive,
            $dto->sortOrder
        );
        $scope['repository']->save($currency);
        if ($dto->isBase) {
            $currency = $scope['repository']->setBaseCurrency($code) ?? $currency;
        }

        return $this->ok($scope['tier'], [
            'message' => "Currency {$code} has been added.",
            'data'    => $currency->toArray(),
        ], 201);
    }

    public function update(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        [$err, $dto] = $this->authorizeAndValidate($request, 'edit', CurrencyUpdateDto::class);
        if ($err !== null || !$dto instanceof CurrencyUpdateDto) {
            return $err ?? $this->fail(self::ERR_VALIDATION, 422);
        }

        $scope = $this->resolveScope($request, $dto->tier);
        $resolvedCode = $this->extractCode($request, $code);
        $currency = $scope['repository']->findByCode($resolvedCode);
        if (($guardErr = $this->assertActivatableCurrency($currency, $dto->isActive)) !== null) {
            return $guardErr;
        }
        assert($currency instanceof Currency);

        $currency->applyMetadataUpdates($dto->name, $dto->symbol, $dto->exchangeRate, $dto->isActive, $dto->sortOrder);
        $scope['repository']->save($currency);
        if ($dto->isBase === true && !$currency->isBase()) {
            $currency = $scope['repository']->setBaseCurrency($resolvedCode) ?? $currency;
        }

        return $this->ok($scope['tier'], [
            'message' => "Currency {$resolvedCode} has been updated.",
            'data'    => $currency->toArray(),
        ]);
    }

    public function setBase(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $scope = $this->resolveScope($request);
        $resolvedCode = $this->extractCode($request, $code);
        $updated = $scope['repository']->setBaseCurrency($resolvedCode);

        return $updated === null
            ? $this->fail(self::ERR_NOT_FOUND, 404)
            : $this->ok($scope['tier'], [
                'message' => "Default currency set to {$resolvedCode}.",
                'data'    => $updated->toArray(),
            ]);
    }

    public function updateStatus(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        [$err, $dto] = $this->authorizeAndValidate($request, 'edit', CurrencyStatusUpdateDto::class);
        if ($err !== null || !$dto instanceof CurrencyStatusUpdateDto) {
            return $err ?? $this->fail(self::ERR_VALIDATION, 422);
        }

        $scope = $this->resolveScope($request, $dto->tier);
        $resolvedCode = $this->extractCode($request, $code);
        $existing = $scope['repository']->findByCode($resolvedCode);
        if (($guardErr = $this->assertActivatableCurrency($existing, $dto->isActive)) !== null) {
            return $guardErr;
        }
        assert($existing instanceof Currency);

        $updated = $scope['repository']->updateStatus($resolvedCode, $dto->isActive);

        return $this->ok($scope['tier'], ['data' => ($updated ?? $existing)->toArray()]);
    }

    public function delete(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $scope = $this->resolveScope($request);
        $resolvedCode = $this->extractCode($request, $code);
        $currency = $scope['repository']->findByCode($resolvedCode);
        if (($error = $this->validateCurrencyDeletion($resolvedCode, $currency, $scope['prefix'])) !== null) {
            return $error;
        }

        $scope['repository']->deleteByCode($resolvedCode);

        return $this->ok($scope['tier'], ['message' => "Currency {$resolvedCode} has been deleted."]);
    }

    public function history(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $scope = $this->resolveScope($request);
        $resolvedCode = $this->extractCode($request, $code);
        $limit = min(100, max(1, (int) ($request->getQueryParams()['limit'] ?? 50)));
        $data = $resolvedCode !== ''
            ? $scope['repository']->getRateHistory($resolvedCode, $limit)
            : $scope['repository']->getAllRateHistory($limit);

        return $this->ok($scope['tier'], ['data' => $data]);
    }

    private function extractCode(ServerRequestInterface $request, ?string $code): string
    {
        return strtoupper(trim($code ?? (string) $request->getAttribute('code', '')));
    }

    private function assertMutableCurrency(?Currency $currency): ?ResponseInterface
    {
        if ($currency === null) {
            return $this->fail(self::ERR_NOT_FOUND, 404);
        }

        return $currency->isBase()
            ? $this->fail('Cannot override exchange rate of the base currency.', 422)
            : null;
    }

    private function assertActivatableCurrency(?Currency $currency, ?bool $isActive): ?ResponseInterface
    {
        if ($currency === null) {
            return $this->fail(self::ERR_NOT_FOUND, 404);
        }

        return ($currency->isBase() && $isActive === false)
            ? $this->fail('Cannot deactivate the base currency.', 422)
            : null;
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return array{0: ?ResponseInterface, 1: ?T}
     */
    private function authorizeAndValidate(ServerRequestInterface $request, string $action, string $dtoClass): array
    {
        if (($denied = $this->authorize($request, $action)) !== null) {
            return [$denied, null];
        }

        $validation = $this->validator->validateRequest($request, $dtoClass);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof $dtoClass) {
            $msg = $validation->getFirstError() ?? self::ERR_VALIDATION;

            return [$this->fail($msg, 422, ['errors' => $validation->getErrors()]), null];
        }

        return [null, $dto];
    }

    /**
     * @return array{
     *     tier: string,
     *     prefix: string,
     *     is_panel_host: bool,
     *     repository: CurrencyRepositoryInterface,
     *     sync_service: CurrencySyncServiceInterface,
     *     integration: array{driver: string, name: string, api_url: string, source_label: string}|null
     * }
     */
    private function resolveScope(ServerRequestInterface $request, string $dtoTier = ''): array
    {
        $query = $request->getQueryParams();
        $attrTier = $request->getAttribute('app_tier');
        $tierFromAttr = $attrTier instanceof AppTier ? $attrTier->value : null;
        $headerTier = trim($request->getHeaderLine('X-Admin-Tier'));
        $fallbackTier = $headerTier !== '' ? $headerTier : ($tierFromAttr ?? '');
        $requested = $dtoTier !== ''
            ? $dtoTier
            : (string) ($query['tier'] ?? $query['level'] ?? $fallbackTier);

        return $this->scopeResolver->resolve($requested !== '' ? $requested : null, false);
    }

    private function authorize(ServerRequestInterface $request, ?string $action = null): ?ResponseInterface
    {
        $ctx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated()) {
            return $this->fail('Authentication required.', 401);
        }
        $allowed = $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, self::MODULE_NAME)
            && ($action === null || $this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME));

        return $allowed ? null : $this->fail('Forbidden.', 403);
    }

    private function validateCurrencyDeletion(string $code, ?Currency $currency, string $prefix): ?ResponseInterface
    {
        if ($currency !== null) {
            return $currency->isBase() ? $this->fail("Cannot delete base currency {$code}.", 400) : null;
        }
        $baseCode = strtoupper(
            trim(RuntimeSettingResolver::getString('default_currency', null, $prefix, self::DEFAULT_BASE_CURRENCY))
        );

        return ($code === '' || $code === $baseCode)
            ? $this->fail("Cannot delete base currency {$baseCode}.", 400)
            : $this->fail(self::ERR_NOT_FOUND, 404);
    }

    /** @param array<string, string> $params */
    private function translate(string $id, string $fallback, array $params = []): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = $this->translator->translate($id, $params, 'app');

        return ($translated !== '' && $translated !== $id) ? $translated : $fallback;
    }

    /** @param array<string, mixed> $extra */
    private function ok(string $tier, array $extra = [], int $status = 200): ResponseInterface
    {
        return $this->jsonResponse($this->psr17Factory, ['success' => true, 'tier' => $tier] + $extra, $status);
    }

    /** @param array<string, mixed> $extra */
    private function fail(string $error, int $status = 400, array $extra = []): ResponseInterface
    {
        return $this->jsonResponse($this->psr17Factory, ['success' => false, 'error' => $error] + $extra, $status);
    }
}
