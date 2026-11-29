<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Currencies\Application\Service\CurrencySyncServiceInterface;
use App\Modules\Currencies\Domain\Model\Currency;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * REST API controller for Currency management and NBP live rate synchronization.
 */
final readonly class CurrenciesApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'currencies';
    private const string ERR_NOT_FOUND = 'Currency not found.';
    private const string DEFAULT_BASE_CURRENCY = 'PLN';

    public function __construct(
        private CurrencyRepositoryInterface $currencyRepository,
        private CurrencySyncServiceInterface $syncService,
        private Psr17Factory $psr17Factory,
        private ?TranslatorInterface $translator = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Lists active or all currencies (GET /api/v1/currencies).
     */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $onlyActive = !isset($params['all']) || $params['all'] !== '1';
        $entities = $onlyActive
            ? $this->currencyRepository->findActive()
            : $this->currencyRepository->findAll();

        $data = array_map(static fn(Currency $c): array => $c->toArray(), $entities);

        return $this->jsonResponse(['success' => true, 'data' => $data]);
    }

    /**
     * Gets a single currency by 3-letter ISO code (GET /api/v1/currencies/{code}).
     */
    public function detail(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $code = $code ?? (string) $request->getAttribute('code', '');
        $currency = $this->currencyRepository->findByCode($code);
        if ($currency === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_NOT_FOUND], 404);
        }

        return $this->jsonResponse(['success' => true, 'data' => $currency->toArray()]);
    }

    /**
     * Synchronizes current exchange rates with NBP API (POST /api/v1/currencies/sync-nbp).
     */
    public function syncNbp(?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($request === null || ($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied ?? $this->jsonResponse(['success' => false, 'error' => 'Authentication required.'], 401);
        }
        try {
            $result = $this->syncService->syncRates();
            return $this->jsonResponse([
                'success' => true,
                'message' => $this->translate(
                    'currencies.sync.success',
                    'NBP exchange rates updated successfully.'
                ),
                'data' => $result,
            ]);
        } catch (Exception $e) {
            error_log('[CurrenciesApiController::syncNbp] ' . $e->getMessage());
            return $this->jsonResponse([
                'success' => false,
                'error'   => $this->translate(
                    'currencies.sync.failed',
                    'Failed to synchronize exchange rates with upstream provider.'
                ),
            ], 502);
        }
    }

    /**
     * Updates custom exchange rate for a currency (POST /api/v1/currencies/{code}/rate).
     */
    public function updateRate(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $code = strtoupper(trim($code ?? (string) $request->getAttribute('code', '')));
        $currency = $this->currencyRepository->findByCode($code);
        $body = $this->parseJsonBody($request);
        $newRate = (float) ($body['exchange_rate'] ?? 0.0);

        $validationError = match (true) {
            $currency === null => $this->jsonResponse(['success' => false, 'error' => self::ERR_NOT_FOUND], 404),
            $currency->isBase() => $this->jsonResponse(
                ['success' => false, 'error' => 'Cannot override exchange rate of the base currency.'],
                422
            ),
            $newRate <= 0.0 => $this->jsonResponse(
                ['success' => false, 'error' => 'Invalid exchange rate value.'],
                422
            ),
            default => null,
        };
        if ($validationError !== null) {
            return $validationError;
        }

        $this->currencyRepository->updateRate($code, $newRate, 'CUSTOM', date('Y-m-d'));
        $this->currencyRepository->recordRateHistory($code, $newRate, 'CUSTOM', date('Y-m-d'), 'MANUAL');

        return $this->jsonResponse([
            'success' => true,
            'message' => $this->translate(
                'currencies.rate_updated',
                "Exchange rate for {$code} has been updated to {$newRate}.",
                ['code' => $code, 'rate' => (string) $newRate]
            ),
        ]);
    }

    /**
     * Creates a new currency (POST /api/v1/currencies).
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'create')) !== null) {
            return $denied;
        }

        $body = $this->parseJsonBody($request);

        $code = strtoupper(trim((string) ($body['code'] ?? '')));
        $name = trim((string) ($body['name'] ?? ''));

        $error = $this->validateCurrencyCreation($code, $name);
        if ($error !== null) {
            return $error;
        }

        return $this->persistNewCurrency($code, $name, $body);
    }

    private function authorize(ServerRequestInterface $request, ?string $action = null): ?ResponseInterface
    {
        $ctx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => 'Authentication required.'], 401);
        }
        $allowed = $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, self::MODULE_NAME)
            && ($action === null || $this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME));

        return $allowed ? null : $this->jsonResponse(['success' => false, 'error' => 'Forbidden.'], 403);
    }

    private function validateCurrencyCreation(string $code, string $name): ?ResponseInterface
    {
        $error = $this->resolveCreationValidationError($code, $name);
        if ($error !== null) {
            return $this->jsonResponse(['success' => false, 'error' => $error[0]], $error[1]);
        }

        return null;
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private function resolveCreationValidationError(string $code, string $name): ?array
    {
        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            return ['Currency code must be 3 letters (ISO).', 422];
        }

        if ($name === '') {
            return ['Currency name is required.', 422];
        }

        return $this->currencyRepository->findByCode($code) !== null
            ? ["Currency {$code} already exists.", 409]
            : null;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function persistNewCurrency(string $code, string $name, array $body): ResponseInterface
    {
        $symbol = trim((string) ($body['symbol'] ?? $code));
        $rawRate = (float) ($body['exchange_rate'] ?? 1.0);
        $exchangeRate = $rawRate > 0.0 ? max(0.0001, $rawRate) : 1.0;
        $isActive = !isset($body['is_active']) || (bool) $body['is_active'];

        $currency = new Currency(
            id: null,
            code: $code,
            name: $name,
            symbol: $symbol,
            exchangeRate: $exchangeRate,
            nbpTableNo: null,
            effectiveDate: date('Y-m-d'),
            isBase: false,
            isActive: $isActive,
            sortOrder: 50
        );

        $this->currencyRepository->save($currency);

        return $this->jsonResponse([
            'success' => true,
            'message' => "Currency {$code} has been added.",
            'data'    => $currency->toArray(),
        ], 201);
    }

    /**
     * Deletes a non-base currency (DELETE /api/v1/currencies/{code}).
     */
    public function delete(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        $code = strtoupper($code ?? (string) $request->getAttribute('code', ''));
        $currency = $this->currencyRepository->findByCode($code);

        $error = $this->validateCurrencyDeletion($code, $currency);
        if ($error !== null) {
            return $error;
        }

        $this->currencyRepository->deleteByCode($code);

        return $this->jsonResponse([
            'success' => true,
            'message' => "Currency {$code} has been deleted.",
        ]);
    }

    private function validateCurrencyDeletion(string $code, ?Currency $currency): ?ResponseInterface
    {
        if ($currency !== null) {
            return $currency->isBase()
                ? $this->jsonResponse(['success' => false, 'error' => "Cannot delete base currency {$code}."], 400)
                : null;
        }
        $baseCode = strtoupper(
            trim(RuntimeSettingResolver::getString('default_currency', null, null, self::DEFAULT_BASE_CURRENCY))
        );
        if ($code === '' || $code === $baseCode) {
            return $this->jsonResponse(
                ['success' => false, 'error' => "Cannot delete base currency {$baseCode}."],
                400
            );
        }

        return $this->jsonResponse(['success' => false, 'error' => self::ERR_NOT_FOUND], 404);
    }

    /**
     * Retrieves rate history (GET /api/v1/currencies/{code}/history or GET /api/v1/currencies/history).
     */
    public function history(ServerRequestInterface $request, ?string $code = null): ResponseInterface
    {
        $code = $code ?? (string) $request->getAttribute('code', '');
        $limit = min(100, max(1, (int) ($request->getQueryParams()['limit'] ?? 50)));

        $data = $code !== ''
            ? $this->currencyRepository->getRateHistory($code, $limit)
            : $this->currencyRepository->getAllRateHistory($limit);

        return $this->jsonResponse(['success' => true, 'data' => $data]);
    }

    /**
     * @param array<string, string> $params
     */
    private function translate(string $id, string $fallback, array $params = []): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = $this->translator->translate($id, $params, 'app');

        return ($translated !== '' && $translated !== $id) ? $translated : $fallback;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE);
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));

        return $response;
    }
}
