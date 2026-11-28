<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Currencies\Domain\Model\Currency;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Web Controller for Currencies management in App Admin Tools.
 */
final readonly class CurrenciesWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'currencies';

    private ?PermissionGuard $permissionGuard;

    public function __construct(
        private CurrencyRepositoryInterface $currencyRepository,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?InstanceContextManagerInterface $instanceManager = null,
        private string $appProfile = 'admin',
        ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
    ) {
        $this->permissionGuard = $permissionGuard;
    }

    /**
     * Renders Currencies management view (GET /settings/currencies).
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $currencies = $this->currencyRepository->findAll();
        $rateHistory = $this->currencyRepository->getAllRateHistory(50);
        $baseCurrency = null;
        $latestNbpTable = null;
        $latestEffectiveDate = null;

        foreach ($currencies as $curr) {
            if ($curr->isBase()) {
                $baseCurrency = $curr;
            }
            if ($curr->getNbpTableNo() !== null && $latestNbpTable === null) {
                $latestNbpTable = $curr->getNbpTableNo();
                $latestEffectiveDate = $curr->getEffectiveDate();
            }
        }

        $activeInstance = $this->instanceManager?->getActiveInstance();

        $html = $this->twig->render('currencies/index.twig', [
            'currencies' => $currencies,
            'rate_history' => $rateHistory,
            'base_currency' => $baseCurrency,
            'nbp_table_no' => $latestNbpTable ?? 'NBP Table A',
            'effective_date' => $latestEffectiveDate ?? date('Y-m-d'),
            'page_title' => 'Currencies & Exchange Rates',
            'active_instance' => $activeInstance,
            'app_profile' => $this->appProfile,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Handles adding a new currency from web form (POST /settings/currencies/add).
     */
    public function add(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'create')) !== null) {
            return $denied;
        }

        $body = (array) $request->getParsedBody();
        $code = strtoupper(trim((string) ($body['code'] ?? '')));
        $name = trim((string) ($body['name'] ?? ''));
        $symbol = trim((string) ($body['symbol'] ?? $code));
        $rate = (float) ($body['exchange_rate'] ?? 1.0);
        $isActive = !empty($body['is_active']);

        if (
            preg_match('/^[A-Z]{3}$/', $code)
            && $name !== ''
            && $this->currencyRepository->findByCode($code) === null
        ) {
            $currency = new Currency(
                id: null,
                code: $code,
                name: $name,
                symbol: $symbol !== '' ? $symbol : $code,
                exchangeRate: max(0.0001, $rate),
                nbpTableNo: null,
                effectiveDate: date('Y-m-d'),
                isBase: false,
                isActive: $isActive,
                sortOrder: 50
            );
            $this->currencyRepository->save($currency);
        }

        return $this->psr17Factory->createResponse(302)->withHeader('Location', '/settings/currencies');
    }

    /**
     * Handles deleting a currency from web form (POST /settings/currencies/delete).
     */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $body = (array) $request->getParsedBody();
        $code = strtoupper(trim((string) ($body['code'] ?? '')));
        $id = (int) ($body['id'] ?? 0);

        if ($id > 0) {
            $this->currencyRepository->delete($id);
        } elseif ($code !== '' && $code !== 'PLN') {
            $this->currencyRepository->deleteByCode($code);
        }

        return $this->psr17Factory->createResponse(302)->withHeader('Location', '/settings/currencies');
    }

    private function authorize(ServerRequestInterface $request, ?string $action = null): ?ResponseInterface
    {
        $attrCtx = $request->getAttribute('permission_context');
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        $ctx = $attrCtx instanceof PermissionContext
            ? $attrCtx
            : (new PermissionContextFactory($session))->createFromRequest($request);

        if (
            $this->permissionGuard === null
            || !$ctx->isAuthenticated()
            || !$this->permissionGuard->canView($ctx, self::MODULE_NAME)
        ) {
            return $this->htmlResponse('Forbidden', 403);
        }
        if ($action !== null && !$this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME)) {
            return $this->htmlResponse('Forbidden', 403);
        }

        return null;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
