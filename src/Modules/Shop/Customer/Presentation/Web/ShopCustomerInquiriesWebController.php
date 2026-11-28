<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Chat\Application\DTO\ShopCustomerInquiryReplyDto;
use App\Modules\Shop\Chat\Application\Service\ShopCustomerInquiriesService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Customer Portal Web controller for viewing product inquiries and posting thread replies.
 *
 * @package App\Modules\Shop\Customer\Presentation\Web
 */
final readonly class ShopCustomerInquiriesWebController
{
    private const string ROUTE_LOGIN = '/shop/login';
    private const string ROUTE_INQUIRIES = '/shop/account/inquiries';

    public function __construct(
        private ShopCustomerInquiriesService $inquiriesService,
        private ShopCustomerAccountService $customerService,
        private ShopCatalogService $catalogService,
        private ShopCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
    }

    public function inquiriesList(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->requireAuth($request);
        if ($customerId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }

        $customer = $this->customerService->getCustomer($customerId);
        $inquiries = $this->inquiriesService->getCustomerInquiries($customerId);
        $summary = $this->inquiriesService->getCustomerInquiriesSummary($customerId);
        $common = $this->loadCommonViewData($request, $customerId, $summary['total']);

        $html = $this->twig->render('shop/account/inquiries.twig', array_merge($common, [
            'customer'          => $customer,
            'inquiries'         => $inquiries,
            'inquiries_summary' => $summary,
            'active_tab'        => 'inquiries',
        ]));

        return $this->htmlResponse($html);
    }

    public function inquiryDetail(
        ServerRequestInterface $request,
        int $inquiryId,
        ?string $errorMsg = null,
        int $status = 200
    ): ResponseInterface {
        $customerId = $this->requireAuth($request);
        if ($customerId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }

        $inquiry = $this->inquiriesService->getCustomerInquiryDetail($customerId, $inquiryId);
        if ($inquiry === null) {
            return $this->redirect(self::ROUTE_INQUIRIES);
        }

        $customer = $this->customerService->getCustomer($customerId);
        $inquiriesCount = $this->inquiriesService->countCustomerInquiries($customerId);
        $common = $this->loadCommonViewData($request, $customerId, $inquiriesCount);
        $replied = ($request->getQueryParams()['replied'] ?? '') === '1';

        $html = $this->twig->render('shop/account/inquiry_detail.twig', array_merge($common, [
            'customer'   => $customer,
            'inquiry'    => $inquiry,
            'messages'   => (array) ($inquiry['messages'] ?? []),
            'replied'    => $replied,
            'error_msg'  => $errorMsg,
            'active_tab' => 'inquiries',
        ]));

        return $this->htmlResponse($html, $status);
    }

    public function reply(ServerRequestInterface $request, int $inquiryId): ResponseInterface
    {
        $customerId = $this->requireAuth($request);
        if ($customerId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }

        $valResult = $this->validationService->validateRequest($request, ShopCustomerInquiryReplyDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof ShopCustomerInquiryReplyDto) {
            $msg = $valResult->getFirstError() ?? 'Reply message must be between 2 and 4000 characters.';
            return $this->inquiryDetail($request, $inquiryId, $msg, 422);
        }

        $customer = $this->customerService->getCustomer($customerId);
        $senderName = '';
        if ($customer !== null) {
            $senderName = $customer->fullName() !== '' ? $customer->fullName() : $customer->email;
        }

        try {
            $this->inquiriesService->replyToCustomerInquiry(
                $customerId,
                $inquiryId,
                $valResult->dto->message,
                $senderName
            );
            $response = $this->responseFactory->createResponse(303)
                ->withHeader('Location', self::ROUTE_INQUIRIES . '/' . $inquiryId . '?replied=1');
        } catch (InvalidArgumentException $e) {
            $response = $this->inquiryDetail($request, $inquiryId, $e->getMessage(), 422);
        }

        return $response;
    }

    private function requireAuth(ServerRequestInterface $request): ?int
    {
        return $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadCommonViewData(ServerRequestInterface $request, int $customerId, int $inquiriesCount): array
    {
        $sessionToken = (string) (($request->getCookieParams())['ammonly_cart_id'] ?? '');
        $cartCount = $this->cartService->getCartItemCount($sessionToken, $customerId);
        $customer = $this->customerService->getCustomer($customerId);
        $isB2b = $customer !== null && $customer->isB2b();
        $visitorCtx = [
            'is_authenticated' => true,
            'user_id'          => $customerId,
            'is_b2b'           => $isB2b,
            'account_type'     => $isB2b ? 'b2b' : 'b2c',
        ];
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy(),
            $visitorCtx
        );

        return [
            'cart_items_count'         => $cartCount,
            'cart_count'               => $cartCount,
            'customer_inquiries_count' => $inquiriesCount,
            'categories'               => $categories,
            'shop_theme_mode'          => StorefrontThemeModeResolver::resolveThemeMode($request),
            'current_path'             => $request->getUri()->getPath(),
        ];
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    private function redirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $url);
    }
}
