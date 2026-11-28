<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Tax\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Tax\Application\DTO\CalculateDocumentRequest;
use App\Modules\Tax\Application\DTO\TaxRateDto;
use App\Modules\Tax\Application\DTO\TaxRuleDto;
use App\Modules\Tax\Application\Service\TaxApplicationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * HTMX Controller for Tax management interface partials and modal interactions.
 */
final readonly class TaxHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'taxes';

    public function __construct(
        private TaxApplicationService $taxService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /**
     * Render Rates tab content (GET /htmx/tax/tab-rates).
     */
    public function tabRates(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $rates = $this->taxService->getTaxRates();
        $html = $this->twig->render('tax/partials/rates_tab.twig', [
            'rates' => $rates,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Render Groups tab content (GET /htmx/tax/tab-groups).
     */
    public function tabGroups(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $groups = $this->taxService->getTaxGroups();
        $rates = $this->taxService->getTaxRates(['is_active' => 1]);
        $html = $this->twig->render('tax/partials/groups_tab.twig', [
            'groups' => $groups,
            'rates' => $rates,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Render Rules tab content (GET /htmx/tax/tab-rules).
     */
    public function tabRules(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $rules = $this->taxService->getTaxRules();
        $rates = $this->taxService->getTaxRates(['is_active' => 1]);
        $html = $this->twig->render('tax/partials/rules_tab.twig', [
            'rules' => $rules,
            'rates' => $rates,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Render Engine Settings tab (GET /htmx/tax/tab-settings).
     */
    public function tabSettings(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $html = $this->twig->render('tax/partials/settings_tab.twig');

        return $this->htmlResponse($html);
    }

    /**
     * Render Live Simulator tab (GET /htmx/tax/tab-simulator).
     */
    public function tabSimulator(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $rates = $this->taxService->getTaxRates(['is_active' => 1]);
        $html = $this->twig->render('tax/partials/simulator_tab.twig', [
            'rates' => $rates,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Render Rate Modal for Create or Edit (GET /htmx/tax/rate-modal/{id:\d+}?).
     */
    public function rateModal(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $rate = $id > 0 ? $this->taxService->getTaxRate($id) : null;

        $html = $this->twig->render('tax/partials/rate_modal.twig', [
            'rate' => $rate,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Save Rate via HTMX Form (POST /htmx/tax/rate-save).
     */
    public function rateSave(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $data = $request->getParsedBody();
        $body = is_array($data) ? $data : [];

        try {
            $dto = TaxRateDto::fromArray($body);
            $this->taxService->saveTaxRate($dto);

            return $this->tabRates($request);
        } catch (Exception $e) {
            error_log('[TaxHtmxController] ' . $e->getMessage());
            return $this->htmlResponse(
                "<div class='alert alert-danger mb-3'>Invalid tax data or save failed.</div>",
                400
            );
        }
    }

    /**
     * Toggle Rate Active Status (POST /htmx/tax/rate-toggle/{id:\d+}).
     */
    public function rateToggle(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $rate = $this->taxService->getTaxRate($id);

        if ($rate !== null) {
            $rate->isActive = !$rate->isActive;
            $dto = new TaxRateDto(
                id: $rate->id,
                taxCode: $rate->taxCode,
                taxName: $rate->taxName,
                ratePercent: $rate->ratePercent,
                calculationMode: $rate->calculationMode->value,
                taxStatus: $rate->taxStatus->value,
                legalExemptionNote: $rate->legalExemptionNote,
                fiscalCode: $rate->fiscalCode,
                isDefault: $rate->isDefault,
                isActive: $rate->isActive,
            );
            $this->taxService->saveTaxRate($dto);
        }

        return $this->tabRates($request);
    }

    /**
     * Delete Rate (DELETE /htmx/tax/rate-delete/{id:\d+}).
     */
    public function rateDelete(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $this->taxService->deleteTaxRate($id);

        return $this->tabRates($request);
    }

    /**
     * Render Rule Modal (GET /htmx/tax/rule-modal/{id:\d+}?).
     */
    public function ruleModal(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $rule = $id > 0 ? $this->taxService->getTaxRule($id) : null;
        $rates = $this->taxService->getTaxRates(['is_active' => 1]);

        $html = $this->twig->render('tax/partials/rule_modal.twig', [
            'rule' => $rule,
            'rates' => $rates,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Save Rule (POST /htmx/tax/rule-save).
     */
    public function ruleSave(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $data = $request->getParsedBody();
        $body = is_array($data) ? $data : [];

        try {
            $dto = TaxRuleDto::fromArray($body);
            $this->taxService->saveTaxRule($dto);

            return $this->tabRules($request);
        } catch (Exception $e) {
            error_log('[TaxHtmxController] ' . $e->getMessage());
            return $this->htmlResponse(
                "<div class='alert alert-danger mb-3'>Invalid tax data or save failed.</div>",
                400
            );
        }
    }

    /**
     * Delete Rule (DELETE /htmx/tax/rule-delete/{id:\d+}).
     */
    public function ruleDelete(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        $this->taxService->deleteTaxRule($id);

        return $this->tabRules($request);
    }

    /**
     * Execute live simulation via HTMX (POST /htmx/tax/simulate).
     */
    public function simulate(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $data = $request->getParsedBody();
        $body = is_array($data) ? $data : [];

        $req = new CalculateDocumentRequest(
            items: [
                [
                    'unit_price' => (float) ($body['unit_price'] ?? 100.0),
                    'quantity' => (float) ($body['quantity'] ?? 1.0),
                    'discount' => (float) ($body['discount'] ?? 0.0),
                    'tax_rate_id' => !empty($body['tax_rate_id']) ? (int) $body['tax_rate_id'] : null,
                    'cost_price' => !empty($body['cost_price']) ? (float) $body['cost_price'] : null,
                    'item_type' => (string) ($body['item_type'] ?? 'product'),
                ]
            ],
            customerType: (string) ($body['customer_type'] ?? 'all'),
            geoZone: (string) ($body['geo_zone'] ?? 'domestic'),
            globalDiscount: (float) ($body['global_discount'] ?? 0.0),
            shippingNet: (float) ($body['shipping_net'] ?? 0.0),
            returnableDeposits: (float) ($body['returnable_deposits'] ?? 0.0),
            roundingStrategy: (string) ($body['rounding_strategy'] ?? 'line_level'),
            roundingMethod: (string) ($body['rounding_method'] ?? 'half_up')
        );

        $summary = $this->taxService->calculateDocument($req);
        $html = $this->twig->render('tax/partials/simulator_result.twig', [
            'summary' => $summary,
            'base_currency' => RuntimeSettingResolver::getString('default_currency'),
            'json' => json_encode($summary->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        ]);

        return $this->htmlResponse($html);
    }

    private function authorize(?ServerRequestInterface $request, ?string $action = null): ?ResponseInterface
    {
        if ($this->permissionGuard === null) {
            return $this->htmlResponse('Forbidden', 403);
        }

        $attrCtx = $request?->getAttribute('permission_context');
        $ctx = $attrCtx instanceof PermissionContext ? $attrCtx : $this->resolveContext($request);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->htmlResponse('Unauthorized', 401);
        }

        $allowed = $this->permissionGuard->canView($ctx, self::MODULE_NAME)
            && ($action === null || $this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME));

        return $allowed ? null : $this->htmlResponse('Forbidden', 403);
    }

    private function resolveContext(?ServerRequestInterface $request): ?PermissionContext
    {
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($request !== null) {
            return (new PermissionContextFactory($session))->createFromRequest($request);
        }
        if ($session !== null) {
            $user = $session->get('user');
            return is_array($user) && !empty($user['id'])
                ? PermissionContext::fromSession($user, '127.0.0.1')
                : PermissionContext::anonymous('127.0.0.1');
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
