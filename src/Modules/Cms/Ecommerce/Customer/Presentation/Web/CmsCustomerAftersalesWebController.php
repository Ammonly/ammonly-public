<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsComplaintService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsPortalAftersalesThreadService;
use App\Modules\Cms\Ecommerce\Customer\Domain\Exception\CmsAftersalesException;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Dedicated storefront Web controller for post-purchase product defect complaints (RMA).
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Presentation\Web
 */
final readonly class CmsCustomerAftersalesWebController
{
    private const string ROUTE_LOGIN = '/cms/login';
    private const string ROUTE_ORDERS = '/cms/account/orders';

    public function __construct(
        private CmsComplaintService $complaintService,
        private CmsCustomerAccountService $customerService,
        private CmsCatalogService $catalogService,
        private CmsCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private ?CmsPortalAftersalesThreadService $threadService = null,
        private ?CmsCapabilityGateService $capabilityGate = null
    ) {
    }

    public function complaintsList(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $complaints = $this->complaintService->getCustomerComplaints($customerId);
        $common = $this->loadCommonViewData($request);

        $html = $this->twig->render('cms/account/complaints_list.twig', array_merge($common, [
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
        $html = $this->twig->render('cms/account/complaint_form.twig', array_merge($common, [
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
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderActor($request, 'cms.submit_complaint');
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
        $body = RequestValidationService::extractBody($request);
        $items = $this->extractSelectedComplaintItems((array) ($body['items'] ?? []));
        $desc = trim((string) ($body['defect_description'] ?? ''));
        $solution = (string) ($body['preferred_solution'] ?? 'repair');

        try {
            $photo = $request->getUploadedFiles()['defect_photo'] ?? null;
            if ($photo instanceof UploadedFileInterface) {
                $this->threadService?->assertValidComplaintAttachment($photo);
            }
            $res = $this->complaintService->createComplaint($orderId, $customerId, $items, $desc, $solution);
            if ($photo instanceof UploadedFileInterface
                && $photo->getError() === UPLOAD_ERR_OK
                && $this->threadService !== null
            ) {
                $this->threadService->postComplaintReply(
                    (int) $res['id'], $customerId, 'Initial defect attachment.', $photo
                );
            }
            return $this->redirect('/cms/account/complaints');
        } catch (Exception $e) {
            $isClientError = $e instanceof InvalidArgumentException || $e instanceof CmsAftersalesException;
            if (!$isClientError) {
                error_log('[CmsCustomerAftersalesWebController] submitComplaint failed: ' . $e->getMessage());
            }
            $msg = $isClientError
                ? $e->getMessage()
                : 'Complaint request could not be processed. Please try again.';
            $common = $this->loadCommonViewData($request);
            $html = $this->twig->render('cms/account/complaint_form.twig', array_merge($common, [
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

    /** @return array{0: ?int, 1: ?CmsCustomer, 2: ?ResponseInterface} */
    private function requireVerifiedOrderActor(ServerRequestInterface $request, ?string $action = null): array
    {
        $customerId = $this->requireAuth($request);
        $customer = $customerId !== null ? $this->customerService->getCustomer($customerId) : null;
        if ($customer === null || !$customer->canAccessAuthenticatedAccount()) {
            return [null, null, $this->redirect(self::ROUTE_LOGIN)];
        }
        $denied = null;
        if (!$customer->emailVerified) {
            $denied = $this->redirect('/cms/account/profile?notice=verify_email_required');
        } elseif (!$this->isOrderCapabilityPermitted($request, $customer, $action)) {
            $denied = $this->htmlResponse('Forbidden: profile lacks permission.', 403);
        }

        return $denied !== null ? [null, $customer, $denied] : [$customer->id, $customer, null];
    }

    private function isOrderCapabilityPermitted(
        ServerRequestInterface $request, CmsCustomer $customer, ?string $action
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
        $customer = $customerId !== null ? $this->customerService->getCustomer($customerId) : null;
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\CmsViewAccessPolicy(),
            \App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper::buildVisitorContext(
                $request, $this->sessionManager, $this->session, $customer
            )
        );

        return [
            'cart_items_count' => $cartCount,
            'cart_count'       => $cartCount,
            'categories'       => $categories,
            'shop_theme_mode'  => CmsThemeModeResolver::resolveThemeMode($request),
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
