<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Customer\Application\Service\ShopElectronicWithdrawalService;
use App\Modules\Shop\Customer\Application\Service\ShopReturnPdfService;
use App\Modules\Shop\Pages\Application\DTO\ShopWithdrawalFormDto;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront legal & statutory compliance controller:
 * - EU Directive 2023/2673 Art. 11a 2-Step Electronic Contract Withdrawal (`/shop/withdrawal`)
 * - Durable-medium withdrawal confirmation PDF (`/shop/withdrawal/{returnNumber}/pdf`)
 * - European Accessibility Act WCAG 2.2 AA/AAA Accessibility Statement (`/shop/accessibility-statement`)
 */
final readonly class ShopLegalComplianceWebController
{
    public function __construct(
        private ShopElectronicWithdrawalService $withdrawalService,
        private ShopReturnPdfService $returnPdfService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?StorefrontConfigService $configService = null,
        private ?ShopCatalogService $catalogService = null,
        private ?ShopCartService $cartService = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?ShopCustomerAccountService $customerService = null,
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
    }

    public function withdrawalForm(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $customer = $this->resolveCustomer($request);
        $defaultEmail = is_array($customer) ? (string) ($customer['email'] ?? '') : '';

        return $this->renderWithdrawal($request, 'lookup', [
            'order_number' => trim((string) ($query['order'] ?? '')),
            'buyer_email'  => trim((string) ($query['email'] ?? $defaultEmail)),
        ]);
    }

    public function submitWithdrawal(ServerRequestInterface $request): ResponseInterface
    {
        $rawBody = (array) $request->getParsedBody();
        $normalized = ShopWithdrawalFormDto::normalizeBody($rawBody);
        $valResult = $this->validationService->validateRequest(
            $request->withParsedBody($normalized),
            ShopWithdrawalFormDto::class
        );
        if (!$valResult->isValid || !$valResult->dto instanceof ShopWithdrawalFormDto) {
            $err = $valResult->getFirstError() ?? 'Please provide a valid order number and email address.';
            return $this->renderWithdrawal($request, 'lookup', $rawBody, null, null, $err, 422);
        }

        $dto = $valResult->dto;
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);

        try {
            if ($dto->stepAction === 'confirm') {
                if ($dto->selectedOrderItemIds === []) {
                    throw new InvalidArgumentException('Select at least one item to withdraw from contract.');
                }
                $receipt = $this->withdrawalService->confirmWithdrawal(
                    $dto->orderNumber,
                    $dto->buyerEmail,
                    (string) ($dto->stepToken ?? ''),
                    $dto->selectedOrderItemIds,
                    $dto->iban,
                    $dto->reason,
                    $customerId
                );
                $response = $this->renderWithdrawal($request, 'confirmed', $rawBody, null, $receipt);
            } else {
                $review = $this->withdrawalService->prepareWithdrawalReview(
                    $dto->orderNumber,
                    $dto->buyerEmail,
                    $dto->selectedOrderItemIds,
                    $customerId
                );
                $response = $this->renderWithdrawal($request, 'review', $rawBody, $review);
            }
        } catch (InvalidArgumentException $e) {
            error_log('[ShopLegalComplianceWebController] withdrawal validation: ' . $e->getMessage());
            $response = $this->renderWithdrawal(
                $request,
                'lookup',
                $rawBody,
                null,
                null,
                'Unable to process withdrawal request. Please verify your order details and try again.',
                422
            );
        }

        return $response;
    }

    public function downloadWithdrawalPdf(ServerRequestInterface $request, string $returnNumber): ResponseInterface
    {
        $token = trim((string) ($request->getQueryParams()['token'] ?? ''));
        $data = $this->withdrawalService->getWithdrawalForPdfToken($returnNumber, $token);
        if ($data === null) {
            return $this->responseFactory->createResponse(404);
        }

        $doc = $this->returnPdfService->renderFromReturnData($data);
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', ContentDispositionHeader::attachment($doc['filename']))
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('X-Document-Digest-SHA256', hash('sha256', $doc['content']));
        $response->getBody()->write($doc['content']);

        return $response;
    }

    public function accessibilityStatement(ServerRequestInterface $request): ResponseInterface
    {
        $locale = StorefrontWebContextHelper::resolveShopLocale($request);
        $html = $this->twig->render('shop/legal/accessibility_statement.twig', array_merge(
            $this->buildBaseContext($request),
            [
                'page_title'        => StorefrontWebContextHelper::translateLabel(
                    $this->twig, 'accessibility_statement_title', 'Accessibility Statement (WCAG 2.2)'
                ),
                'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            ]
        ));

        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html);
    }

    /**
     * @param array<string, mixed>      $formData
     * @param array<string, mixed>|null $review
     * @param array<string, mixed>|null $receipt
     */
    private function renderWithdrawal(
        ServerRequestInterface $request,
        string $stage,
        array $formData,
        ?array $review = null,
        ?array $receipt = null,
        ?string $error = null,
        int $status = 200
    ): ResponseInterface {
        $locale = StorefrontWebContextHelper::resolveShopLocale($request);
        $html = $this->twig->render('shop/legal/withdrawal.twig', array_merge(
            $this->buildBaseContext($request),
            [
                'page_title'        => StorefrontWebContextHelper::translateLabel(
                    $this->twig, 'withdrawal_page_title', 'Withdraw from Contract Online'
                ),
                'withdrawal_stage'  => $stage,
                'form_data'         => $formData,
                'withdrawal_review' => $review,
                'withdrawal_receipt' => $receipt,
                'withdrawal_error'  => $error,
                'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            ]
        ));

        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html, $status);
    }

    private function resolveCustomer(ServerRequestInterface $request): mixed
    {
        return StorefrontWebContextHelper::resolveCustomer(
            $request, $this->sessionManager, $this->session, $this->customerService
        );
    }

    /** @return array<string, mixed> */
    private function buildBaseContext(ServerRequestInterface $request): array
    {
        $cart = StorefrontWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;

        return [
            'mini_cart'        => $cart,
            'cart_count'       => $cnt,
            'cart_items_count' => $cnt,
            'customer'         => $this->resolveCustomer($request),
            'categories'       => $this->catalogService?->getAllCategories() ?? [],
            'shop_theme_mode'  => StorefrontThemeModeResolver::resolveThemeMode($request),
            'current_path'     => $request->getUri()->getPath(),
        ];
    }
}
