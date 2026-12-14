<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Chat\Application\DTO\ShopCustomerInquiryReplyDto;
use App\Modules\Shop\Chat\Application\Service\ShopCustomerInquiriesService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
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
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?StorefrontCapabilityGateService $capabilityGate = null
    ) {
    }

    public function inquiriesList(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, null);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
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
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, null);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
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
        [$customerId, $denied] = $this->requireAuthorizedCustomer($request, 'edit');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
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

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function requireAuthorizedCustomer(ServerRequestInterface $request, ?string $mutation): array
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return [null, $this->redirect(self::ROUTE_LOGIN)];
        }
        if ($this->capabilityGate === null) {
            return [$customerId, null];
        }
        $cust = $this->customerService->getCustomer($customerId);
        $denied = match (true) {
            $cust === null || !$cust->canAccessAuthenticatedAccount() => $this->redirect(self::ROUTE_LOGIN),
            !$cust->emailVerified => $this->redirect('/shop/account/profile?notice=verify_email_required'),
            !$this->isInquiryCapabilityAllowed($request, $customerId, $mutation)
                => $this->htmlResponse('Forbidden: profile lacks inquiry permissions.', 403),
            default => null,
        };

        return $denied !== null ? [null, $denied] : [$customerId, null];
    }

    private function isInquiryCapabilityAllowed(
        ServerRequestInterface $request,
        int $customerId,
        ?string $mutation
    ): bool {
        if ($this->capabilityGate === null) {
            return true;
        }

        return $mutation === null
            ? ($this->capabilityGate->isViewPermitted($request, $customerId, 'shop_product_chats')
                || $this->capabilityGate->isViewPermitted($request, $customerId, 'product_chats'))
            : ($this->capabilityGate->isRecordMutationPermitted($request, $customerId, $mutation, 'shop_product_chats')
                || $this->capabilityGate->isRecordMutationPermitted($request, $customerId, $mutation, 'product_chats'));
    }

    /**
     * @return array<string, mixed>
     */
    private function loadCommonViewData(ServerRequestInterface $request, int $customerId, int $inquiriesCount): array
    {
        $sessionToken = (string) (($request->getCookieParams())['ammonly_cart_id'] ?? '');
        $cartCount = $this->cartService->getCartItemCount($sessionToken, $customerId);
        $customer = $this->customerService->getCustomer($customerId);
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy(),
            StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session, $customer)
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
