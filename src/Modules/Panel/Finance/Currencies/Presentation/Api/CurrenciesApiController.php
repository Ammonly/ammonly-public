<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyCreateDto;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyRateUpdateDto;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyStatusUpdateDto;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyUpdateDto;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencyApiApplicationService;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencySyncServiceInterface;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencyTierScopeResolver;
use App\Modules\Panel\Finance\Currencies\Domain\Model\Currency;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * REST API controller for multi-tier Currency management and exchange-rate synchronization (`/api/v1/currencies*`).
 */
final readonly class CurrenciesApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'currencies';
    private const string ERR_NOT_FOUND = 'Currency not found.';
    private const string ERR_VALIDATION = 'Validation failed.';
    private const string DEFAULT_BASE_CURRENCY = '';

    private CurrencyApiApplicationService $currencyService;
    private RequestValidationService $validator;

    /**
     * @param CurrencyApiApplicationService|object $currencyRepository
     */
    public function __construct(
        object $currencyRepository,
        ?CurrencySyncServiceInterface $syncService,
        private Psr17Factory $psr17Factory,
        private ?TranslatorInterface $translator = null,
        private ?PermissionGuard $permissionGuard = null,
        ?CurrencyTierScopeResolver $scopeResolver = null,
        ?RequestValidationService $validator = null,
    ) {
        $this->currencyService = CurrencyApiApplicationService::fromControllerArgs(
            $currencyRepository,
            $syncService,
            $scopeResolver
        );
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $onlyActive = !isset($params['all']) || $params['all'] !== '1';
        $result = $this->currencyService->listCurrencies($this->extractRequestedTier($request), $onlyActive);

        return $this->ok($result['tier'], [
            'integration' => $result['integration'],
            'data'        => array_map(static fn(Currency $c): array => $c->toArray(), $result['entities']),
        ]);
    }

    public function detail(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $found = $this->currencyService->findCurrency(
            $this->extractRequestedTier($request),
            $this->extractCode($request, $code)
        );

        return $found['currency'] === null
            ? $this->fail(self::ERR_NOT_FOUND, 404)
            : $this->ok($found['tier'], ['data' => $found['currency']->toArray()]);
    }

    public function sync(?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($request === null || ($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied ?? $this->fail('Authentication required.', 401);
        }

        $requestedTier = $this->extractRequestedTier($request);
        try {
            $synced = $this->currencyService->synchronizeRates($requestedTier);

            return $this->ok($synced['tier'], [
                'message' => $this->translate('currencies.sync.success', 'Exchange rates synchronized successfully.'),
                'data'    => $synced['data'],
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

        $requestedTier = $this->extractRequestedTier($request, $dto->tier);
        $resolvedCode = $this->extractCode($request, $code);
        $found = $this->currencyService->findCurrency($requestedTier, $resolvedCode);
        if (($guardErr = $this->assertMutableCurrency($found['currency'])) !== null) {
            return $guardErr;
        }

        $newRate = round($dto->exchangeRate, 8);
        $tier = $this->currencyService->updateExchangeRate($requestedTier, $resolvedCode, $newRate, date('Y-m-d'));

        return $this->ok($tier, [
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

        $requestedTier = $this->extractRequestedTier($request, $dto->tier);
        $code = strtoupper(trim($dto->code));
        if ($this->currencyService->findCurrency($requestedTier, $code)['currency'] !== null) {
            return $this->fail("Currency {$code} already exists.", 409);
        }

        $created = $this->currencyService->createCurrency($requestedTier, $code, $dto);

        return $this->ok($created['tier'], [
            'message' => "Currency {$code} has been added.",
            'data'    => $created['currency']->toArray(),
        ], 201);
    }

    public function update(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        [$err, $dto] = $this->authorizeAndValidate($request, 'edit', CurrencyUpdateDto::class);
        if ($err !== null || !$dto instanceof CurrencyUpdateDto) {
            return $err ?? $this->fail(self::ERR_VALIDATION, 422);
        }

        $requestedTier = $this->extractRequestedTier($request, $dto->tier);
        $resolvedCode = $this->extractCode($request, $code);
        $currency = $this->currencyService->findCurrency($requestedTier, $resolvedCode)['currency'];
        if (($guardErr = $this->assertActivatableCurrency($currency, $dto->isActive)) !== null) {
            return $guardErr;
        }
        assert($currency instanceof Currency);

        $updated = $this->currencyService->updateCurrency($requestedTier, $resolvedCode, $currency, $dto);

        return $this->ok($updated['tier'], [
            'message' => "Currency {$resolvedCode} has been updated.",
            'data'    => $updated['currency']->toArray(),
        ]);
    }

    public function setBase(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $resolvedCode = $this->extractCode($request, $code);
        $result = $this->currencyService->setBaseCurrency($this->extractRequestedTier($request), $resolvedCode);

        return $result['currency'] === null
            ? $this->fail(self::ERR_NOT_FOUND, 404)
            : $this->ok($result['tier'], [
                'message' => "Default currency set to {$resolvedCode}.",
                'data'    => $result['currency']->toArray(),
            ]);
    }

    public function updateStatus(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        [$err, $dto] = $this->authorizeAndValidate($request, 'edit', CurrencyStatusUpdateDto::class);
        if ($err !== null || !$dto instanceof CurrencyStatusUpdateDto) {
            return $err ?? $this->fail(self::ERR_VALIDATION, 422);
        }

        $requestedTier = $this->extractRequestedTier($request, $dto->tier);
        $resolvedCode = $this->extractCode($request, $code);
        $existing = $this->currencyService->findCurrency($requestedTier, $resolvedCode)['currency'];
        if (($guardErr = $this->assertActivatableCurrency($existing, $dto->isActive)) !== null) {
            return $guardErr;
        }
        assert($existing instanceof Currency);

        $result = $this->currencyService->updateCurrencyStatus(
            $requestedTier,
            $resolvedCode,
            $existing,
            $dto->isActive
        );

        return $this->ok($result['tier'], ['data' => $result['currency']->toArray()]);
    }

    public function delete(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $requestedTier = $this->extractRequestedTier($request);
        $resolvedCode = $this->extractCode($request, $code);
        $found = $this->currencyService->findCurrency($requestedTier, $resolvedCode);
        if (($error = $this->validateCurrencyDeletion($resolvedCode, $found['currency'], $found['prefix'])) !== null) {
            return $error;
        }

        $tier = $this->currencyService->deleteCurrencyByCode($requestedTier, $resolvedCode);

        return $this->ok($tier, ['message' => "Currency {$resolvedCode} has been deleted."]);
    }

    public function history(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $resolvedCode = $this->extractCode($request, $code);
        $limit = min(100, max(1, (int) ($request->getQueryParams()['limit'] ?? 50)));
        $history = $this->currencyService->getHistory($this->extractRequestedTier($request), $resolvedCode, $limit);

        return $this->ok($history['tier'], ['data' => $history['data']]);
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

    private function extractRequestedTier(ServerRequestInterface $request, string $dtoTier = ''): ?string
    {
        $query = $request->getQueryParams();
        $attrTier = $request->getAttribute('app_tier');
        $tierFromAttr = $attrTier instanceof AppTier ? $attrTier->value : null;
        $headerTier = trim($request->getHeaderLine('X-Admin-Tier'));
        $fallbackTier = $headerTier !== '' ? $headerTier : ($tierFromAttr ?? '');
        $requested = $dtoTier !== ''
            ? $dtoTier
            : (string) ($query['tier'] ?? $query['level'] ?? $fallbackTier);

        return $requested !== '' ? $requested : null;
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

        return ($code === '' || ($baseCode !== '' && $code === $baseCode))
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
