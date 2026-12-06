<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\Service\{
    ShopComplaintService, ShopCustomerAccountService, ShopCustomerSessionManager,
    ShopPortalAftersalesThreadService, ShopReturnPdfService, ShopReturnService
};
use App\Modules\Shop\Customer\Domain\{Exception\ShopAftersalesException, Model\ShopCustomer};
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Exception;
use Twig\Environment;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\Session\SessionInterface;

/**
 * Dedicated storefront Web controller for post-purchase consumer returns (14-day) and defect complaints (RMA).
 *
 * @package App\Modules\Shop\Customer\Presentation\Web
 */
final readonly class ShopCustomerAftersalesWebController
{
    private const string ROUTE_LOGIN = '/shop/login';
    private const string ROUTE_ORDERS = '/shop/account/orders';

    public function __construct(
        private ShopReturnService $returnService,
        private ShopComplaintService $complaintService,
        private ShopReturnPdfService $returnPdfService,
        private ShopCustomerAccountService $customerService,
        private ShopCatalogService $catalogService,
        private ShopCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private ?ShopPortalAftersalesThreadService $threadService = null,
        private ?StorefrontCapabilityGateService $capabilityGate = null
    ) {
    }

    public function returnsList(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $returns = $this->returnService->getCustomerReturns($customerId);
        $common = $this->loadCommonViewData($request);

        $html = $this->twig->render('shop/account/returns_list.twig', array_merge($common, [
            'customer'   => $customer,
            'returns'    => $returns,
            'active_tab' => 'returns',
        ]));

        return $this->htmlResponse($html);
    }

    public function returnForm(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $order = $this->customerService->getCustomerOrderDetail($customerId, $orderId);
        if ($order === null) {
            return $this->redirect(self::ROUTE_ORDERS);
        }

        $status = strtolower(trim((string) ($order['status'] ?? '')));
        $payStatus = strtolower(trim((string) ($order['payment_status'] ?? '')));
        $deliveredRaw = trim((string) ($order['delivered_at'] ?? ''));
        $windowDays = max(14, $this->returnService->resolveReturnWindowDays());
        if ($status === 'cancelled' || ($payStatus !== '' && $payStatus !== 'paid')) {
            $isEligible = false;
        } elseif ($deliveredRaw !== '' || in_array($status, ['delivered', 'completed'], true)) {
            $refDateStr = $deliveredRaw !== ''
                ? $deliveredRaw
                : (string) ($order['updated_at'] ?? $order['created_at']);
            $cutoff = (new DateTimeImmutable())->modify(sprintf('-%d days', $windowDays));
            $isEligible = (new DateTimeImmutable($refDateStr)) >= $cutoff;
        } else {
            $isEligible = true;
        }

        $common = $this->loadCommonViewData($request);
        $html = $this->twig->render('shop/account/return_form.twig', array_merge($common, [
            'customer'    => $customer,
            'order'       => $order,
            'items'       => (array) ($order['items'] ?? []),
            'is_eligible' => $isEligible,
            'active_tab'  => 'returns',
            'error_msg'   => null,
        ]));

        return $this->htmlResponse($html);
    }

    public function submitReturn(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request, 'shop.submit_return');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $order = $this->customerService->getCustomerOrderDetail($customerId, $orderId);
        if ($order === null) {
            return $this->redirect(self::ROUTE_ORDERS);
        }

        return $this->executeReturnCreation($request, $orderId, $customerId, $customer, $order);
    }

    private function executeReturnCreation(
        ServerRequestInterface $request,
        int $orderId,
        int $customerId,
        mixed $customer,
        array $order
    ): ResponseInterface {
        $body = (array) $request->getParsedBody();
        $rawItems = (array) ($body['items'] ?? []);
        $reason = isset($body['reason']) ? trim((string) $body['reason']) : null;
        $iban = isset($body['refund_iban']) ? trim((string) $body['refund_iban']) : null;

        $selectedItems = [];
        foreach ($rawItems as $orderItemId => $itemData) {
            if (is_array($itemData) && !empty($itemData['selected'])) {
                $qty = max(1, (int) ($itemData['quantity'] ?? 1));
                $selectedItems[] = ['order_item_id' => (int) $orderItemId, 'quantity' => $qty];
            }
        }

        try {
            $res = $this->returnService->createReturn($orderId, $customerId, $selectedItems, $reason, $iban);
            if (($body['refund_payout_method'] ?? 'iban') === 'ewallet_bonus' && $this->threadService !== null) {
                $this->threadService->stageEwalletReturnBonusRequest($res['id'], $customerId);
            }
            return $this->redirect('/shop/account/returns');
        } catch (Exception $e) {
            if (!($e instanceof InvalidArgumentException) && !($e instanceof ShopAftersalesException)) {
                error_log('[ShopCustomerAftersalesWebController] submitReturn failed: ' . $e->getMessage());
            }
            $msg = ($e instanceof InvalidArgumentException || $e instanceof ShopAftersalesException)
                ? $e->getMessage()
                : 'Return request could not be processed. Please try again.';
            $common = $this->loadCommonViewData($request);
            $html = $this->twig->render('shop/account/return_form.twig', array_merge($common, [
                'customer'    => $customer,
                'order'       => $order,
                'items'       => (array) ($order['items'] ?? []),
                'is_eligible' => true,
                'active_tab'  => 'returns',
                'error_msg'   => $msg,
            ]));
            return $this->htmlResponse($html, 400);
        }
    }

    public function downloadReturnPdf(ServerRequestInterface $request, int $returnId): ResponseInterface
    {
        [$customerId, , $denied] = $this->requireVerifiedOrderActor($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        try {
            $pdf = $this->returnPdfService->generateReturnPdf($returnId, $customerId);

            $response = $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', ContentDispositionHeader::attachment((string) $pdf['filename']))
                ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('X-Frame-Options', 'DENY')
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');

            $response->getBody()->write($pdf['content']);

            return $response;
        } catch (Exception) {
            return $this->redirect('/shop/account/returns');
        }
    }

    public function complaintsList(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $complaints = $this->complaintService->getCustomerComplaints($customerId);
        $common = $this->loadCommonViewData($request);

        $html = $this->twig->render('shop/account/complaints_list.twig', array_merge($common, [
            'customer'   => $customer,
            'complaints' => $complaints,
            'active_tab' => 'complaints',
        ]));

        return $this->htmlResponse($html);
    }

    public function complaintForm(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $order = $this->customerService->getCustomerOrderDetail($customerId, $orderId);
        if ($order === null) {
            return $this->redirect(self::ROUTE_ORDERS);
        }

        $common = $this->loadCommonViewData($request);
        $serial = trim((string) ($request->getQueryParams()['serial'] ?? ''));
        $html = $this->twig->render('shop/account/complaint_form.twig', array_merge($common, [
            'customer'         => $customer,
            'order'            => $order,
            'items'            => (array) ($order['items'] ?? []),
            'prefilled_serial' => $serial,
            'active_tab'       => 'complaints',
            'error_msg'        => null,
        ]));

        return $this->htmlResponse($html);
    }

    public function submitComplaint(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request, 'shop.submit_complaint');
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $order = $this->customerService->getCustomerOrderDetail($customerId, $orderId);
        if ($order === null) {
            return $this->redirect(self::ROUTE_ORDERS);
        }

        return $this->executeComplaintCreation($request, $orderId, $customerId, $customer, $order);
    }

    private function executeComplaintCreation(
        ServerRequestInterface $request,
        int $orderId,
        int $customerId,
        mixed $customer,
        array $order
    ): ResponseInterface {
        $body = (array) $request->getParsedBody();
        $items = $this->extractSelectedComplaintItems((array) ($body['items'] ?? []));
        $desc = trim((string) ($body['defect_description'] ?? ''));
        $solution = (string) ($body['preferred_solution'] ?? 'repair');

        try {
            $res = $this->complaintService->createComplaint($orderId, $customerId, $items, $desc, $solution);
            $photo = $request->getUploadedFiles()['defect_photo'] ?? null;
            if ($photo instanceof UploadedFileInterface
                && $photo->getError() === UPLOAD_ERR_OK
                && $this->threadService !== null
            ) {
                $this->threadService->postComplaintReply(
                    (int) $res['id'], $customerId, 'Initial defect attachment.', $photo
                );
            }
            return $this->redirect('/shop/account/complaints');
        } catch (Exception $e) {
            $isClientError = $e instanceof InvalidArgumentException || $e instanceof ShopAftersalesException;
            if (!$isClientError) {
                error_log('[ShopCustomerAftersalesWebController] submitComplaint failed: ' . $e->getMessage());
            }
            $msg = $isClientError
                ? $e->getMessage()
                : 'Complaint request could not be processed. Please try again.';
            $common = $this->loadCommonViewData($request);
            $html = $this->twig->render('shop/account/complaint_form.twig', array_merge($common, [
                'customer'   => $customer,
                'order'      => $order,
                'items'      => (array) ($order['items'] ?? []),
                'active_tab' => 'complaints',
                'error_msg'  => $msg,
            ]));
            return $this->htmlResponse($html, 400);
        }
    }

    /**
     * @param array<int|string, mixed> $rawItems
     * @return list<array{order_item_id: int, quantity: int, serial_number: ?string}>
     */
    private function extractSelectedComplaintItems(array $rawItems): array
    {
        $items = [];
        foreach ($rawItems as $orderItemId => $itemData) {
            if (!is_array($itemData) || empty($itemData['selected'])) {
                continue;
            }
            $serial = isset($itemData['serial_number']) ? trim((string) $itemData['serial_number']) : '';
            $items[] = [
                'order_item_id' => (int) $orderItemId,
                'quantity'      => max(1, (int) ($itemData['quantity'] ?? 1)),
                'serial_number' => $serial !== '' ? $serial : null,
            ];
        }

        return $items;
    }

    private function requireAuth(ServerRequestInterface $request): ?int
    {
        return $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
    }

    /** @return array{0: ?int, 1: ?ShopCustomer, 2: ?ResponseInterface} */
    private function requireVerifiedOrderActor(ServerRequestInterface $request, ?string $action = null): array
    {
        $customerId = $this->requireAuth($request);
        $customer = $customerId !== null ? $this->customerService->getCustomer($customerId) : null;
        if ($customer === null || !$customer->canAccessAuthenticatedAccount()) {
            return [null, null, $this->redirect(self::ROUTE_LOGIN)];
        }
        $denied = null;
        if (!$customer->emailVerified) {
            $denied = $this->redirect('/shop/account/profile?notice=verify_email_required');
        } elseif (!$this->isOrderCapabilityPermitted($request, $customer, $action)) {
            $denied = $this->htmlResponse('Forbidden: profile lacks permission.', 403);
        }

        return $denied !== null ? [null, $customer, $denied] : [$customer->id, $customer, null];
    }

    private function isOrderCapabilityPermitted(
        ServerRequestInterface $request, ShopCustomer $customer, ?string $action
    ): bool {
        if ($this->capabilityGate === null) {
            return true;
        }

        return $action === null
            ? $this->capabilityGate->isVerifiedCustomerOrderViewPermitted($request, $customer)
            : $this->capabilityGate->isVerifiedCustomerOrderActionPermitted($request, $customer, $action);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadCommonViewData(ServerRequestInterface $request): array
    {
        $sessionToken = (string) (($request->getCookieParams())['ammonly_cart_id'] ?? '');
        $customerId = $this->requireAuth($request);
        $cartCount = $this->cartService->getCartItemCount($sessionToken, $customerId);
        $categories = $this->catalogService->getAllCategories();

        return [
            'cart_items_count' => $cartCount,
            'cart_count'       => $cartCount,
            'categories'       => $categories,
            'shop_theme_mode'  => StorefrontThemeModeResolver::resolveThemeMode($request),
            'current_path'     => $request->getUri()->getPath(),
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
