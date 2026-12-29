<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Ecommerce\Catalog\Application\DTO\CmsCpqUploadRequestDto;
use App\Modules\Cms\Ecommerce\Catalog\Application\DTO\CmsStockAlertConfirmDto;
use App\Modules\Cms\Ecommerce\Catalog\Application\DTO\CmsStockAlertDto;
use App\Modules\Cms\Ecommerce\Catalog\Application\Security\CmsCpqUploadQuotaGuard;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsPdpMerchandisingService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsMagicByteUploadValidator;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use DomainException;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Handles PDP 2.0 interactive actions:
 * - `POST /shop/stock-alert` (Back-in-Stock email notification subscription)
 * - `POST /shop/cpq/upload` (Magic-byte verified CPQ specification file upload)
 */
final readonly class CmsCatalogPdpActionWebController
{
    use ApiResponseTrait;

    private const int MAX_CPQ_UPLOADS_PER_SESSION = 10;
    private const int MAX_CPQ_BYTES_PER_SESSION = 20_971_520;
    private const string SESSION_CPQ_COUNT_KEY = 'shop_cpq_upload_count';
    private const string SESSION_CPQ_BYTES_KEY = 'shop_cpq_upload_bytes';

    private ?CmsCustomerSessionManager $sessionManager;
    private ?SessionInterface $session;
    private ?CmsCapabilityGateService $capabilityGate;
    private ?CmsCustomerAccountService $customerService;
    private ?TwigEnvironment $twig;

    public function __construct(
        private CmsPdpMerchandisingService $pdpService,
        private ResponseFactoryInterface $responseFactory,
        private CmsMagicByteUploadValidator $uploadValidator = new CmsMagicByteUploadValidator(
            requireDatabase: false
        ),
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?CmsCatalogService $catalogService = null,
        private ?CmsViewAccessPolicy $viewAccessPolicy = null,
        mixed ...$extraDeps
    ) {
        $sessMgr = $extraDeps['sessionManager'] ?? ($extraDeps[0] ?? null);
        $this->sessionManager = $sessMgr instanceof CmsCustomerSessionManager ? $sessMgr : null;
        $sess = $extraDeps['session'] ?? ($extraDeps[1] ?? null);
        $this->session = $sess instanceof SessionInterface ? $sess : null;
        $gate = $extraDeps['capabilityGate'] ?? ($extraDeps[2] ?? null);
        $this->capabilityGate = $gate instanceof CmsCapabilityGateService ? $gate : null;
        $custSvc = $extraDeps['customerService'] ?? ($extraDeps[3] ?? null);
        $this->customerService = $custSvc instanceof CmsCustomerAccountService ? $custSvc : null;
        $twigEnv = $extraDeps['twig'] ?? ($extraDeps[4] ?? null);
        $this->twig = $twigEnv instanceof TwigEnvironment ? $twigEnv : null;
    }

    public function subscribeStockAlert(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, CmsStockAlertDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof CmsStockAlertDto) {
            return $this->jsonError(
                $this->responseFactory,
                $valResult->getFirstError() ?? 'Please provide a valid email address.',
                422
            );
        }

        $dto = $valResult->dto;
        $accessError = $this->verifyProductAndVariantAccess($request, $dto->productId, $dto->variantId);
        if ($accessError !== null) {
            return $accessError;
        }

        try {
            $locale = CmsWebContextHelper::resolveShopLocale($request);
            $isVerifiedOwner = $this->isVerifiedAuthenticatedEmail($request, $dto->email);
            $ok = $this->pdpService->subscribeBackInStockAlert(
                $dto->productId,
                $dto->email,
                $dto->variantId,
                $locale,
                $isVerifiedOwner
            );
            $response = $ok
                ? $this->jsonSuccess($this->responseFactory, [
                    'subscribed' => true,
                    'message'    => 'You will be notified as soon as this product becomes available.',
                ])
                : $this->jsonError($this->responseFactory, 'Product is already in stock or unavailable.', 422);
        } catch (InvalidArgumentException $e) {
            error_log('[CmsCatalogPdpActionWebController] stockAlert validation: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Unable to register stock notification alert.', 422);
        }

        return $response;
    }

    public function confirmStockAlertForm(ServerRequestInterface $request): ResponseInterface
    {
        $rawToken = trim((string) ($request->getQueryParams()['token'] ?? ''));
        $validToken = preg_match('/^[a-fA-F0-9]{64}$/', $rawToken) === 1 ? $rawToken : '';

        return $this->renderStockAlertConfirmation($validToken, false, false, $validToken !== '' ? 200 : 400);
    }

    public function confirmStockAlertSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, CmsStockAlertConfirmDto::class);
        $confirmed = $val->isValid
            && $val->dto instanceof CmsStockAlertConfirmDto
            && $this->pdpService->confirmBackInStockAlert($val->dto->token);

        return $this->renderStockAlertConfirmation('', true, $confirmed, $confirmed ? 200 : 422);
    }

    public function uploadCpqFile(ServerRequestInterface $request): ResponseInterface
    {
        $preError = $this->guardCpqUploadSessionAndCapability($request);
        $uploaded = $request->getUploadedFiles()['cpq_file'] ?? null;
        if ($preError === null && !$uploaded instanceof UploadedFileInterface) {
            $preError = $this->jsonError($this->responseFactory, 'No CPQ specification file provided.', 422);
        }
        $cpqVal = $this->validationService->validateRequest($request, CmsCpqUploadRequestDto::class);
        $productId = $cpqVal->dto instanceof CmsCpqUploadRequestDto ? $cpqVal->dto->productId : 0;
        if ($preError === null && (!$cpqVal->isValid || $productId <= 0)) {
            $preError = $this->jsonError($this->responseFactory, 'Invalid CPQ product reference.', 422);
        }
        if ($preError === null) {
            $preError = $this->verifyCpqProductAccess($request, $productId);
        }
        $clientIp = ClientIpResolver::fromEnvironment()->resolve($request) ?: '127.0.0.1';
        if ($preError === null && $uploaded instanceof UploadedFileInterface) {
            $preError = $this->checkUploadQuotas($uploaded, $clientIp);
        }
        if ($preError !== null) {
            return $preError;
        }
        assert($uploaded instanceof UploadedFileInterface);

        try {
            $stored = $this->uploadValidator->validateAndStore($uploaded, ['pdf', 'image', 'dxf'], 'shop_cpq');
            $this->recordSessionUploadQuota((int) $stored['size']);
            CmsCpqUploadQuotaGuard::recordStoredUpload($clientIp, (int) $stored['size']);
            $response = $this->jsonSuccess($this->responseFactory, $stored);
        } catch (InvalidArgumentException|DomainException $e) {
            error_log('[CmsCatalogPdpActionWebController] cpqUpload validation: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Uploaded CPQ specification file is invalid.', 422);
        }

        return $response;
    }

    private function verifyProductAndVariantAccess(
        ServerRequestInterface $request,
        int $productId,
        ?int $variantId
    ): ?ResponseInterface {
        $error = null;
        if ($this->catalogService !== null) {
            $product = $this->catalogService->getProduct($productId);
            if ($product === null || !$this->isProductAccessible($request, $product)) {
                $error = $this->jsonError($this->responseFactory, 'Selected product is not available.', 404);
            } elseif ($variantId !== null && $variantId > 0 && !$this->hasMatchingVariant($product, $variantId)) {
                $error = $this->jsonError($this->responseFactory, 'Selected product variant is invalid.', 422);
            } elseif ($this->isCatalogItemInStock($product, $variantId)) {
                $error = $this->jsonError($this->responseFactory, 'Selected product is currently in stock.', 422);
            }
        }

        return $error;
    }

    private function verifyCpqProductAccess(ServerRequestInterface $request, int $productId): ?ResponseInterface
    {
        if ($productId <= 0) {
            return $this->jsonError($this->responseFactory, 'Invalid CPQ product reference.', 422);
        }
        $product = $this->catalogService?->getProduct($productId);
        if ($this->catalogService !== null && ($product === null || !$this->isProductAccessible($request, $product))) {
            return $this->jsonError($this->responseFactory, 'Selected product is not available.', 404);
        }

        return $this->hasFileCpqField($this->pdpService->loadCpqFields($productId))
            ? null
            : $this->jsonError($this->responseFactory, 'Product does not support CPQ file uploads.', 422);
    }

    /** @param list<array<string, mixed>> $cpqFields */
    private function hasFileCpqField(array $cpqFields): bool
    {
        foreach ($cpqFields as $field) {
            $type = strtolower(trim((string) ($field['type'] ?? '')));
            if ($type === 'file' || $type === 'upload') {
                return true;
            }
        }

        return false;
    }

    private function isProductAccessible(ServerRequestInterface $request, Product $product): bool
    {
        if ($this->catalogService === null) {
            return true;
        }
        $visitorCtx = CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
        $policy = $this->viewAccessPolicy ?? new CmsViewAccessPolicy();

        return $this->catalogService->isCategoryIdAccessible(
            $product->categoryId,
            $this->catalogService->getAllCategories(),
            $policy,
            $visitorCtx
        );
    }

    private function hasMatchingVariant(Product $product, int $variantId): bool
    {
        foreach ($product->variants as $variant) {
            if ($variant->id === $variantId && $variant->isActive) {
                return true;
            }
        }

        return false;
    }

    private function isCatalogItemInStock(Product $product, ?int $variantId): bool
    {
        if (!$product->isForSale) {
            return false;
        }
        if ($variantId !== null && $variantId > 0) {
            foreach ($product->variants as $variant) {
                if ($variant->id === $variantId && $variant->isActive) {
                    return $variant->stockQuantity > 0;
                }
            }
        }

        return $product->stockQuantity > 0;
    }

    private function isVerifiedAuthenticatedEmail(ServerRequestInterface $request, string $email): bool
    {
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null || $this->customerService === null) {
            return false;
        }
        $customer = $this->customerService->getCustomer($customerId);

        return $customer !== null
            && $customer->canAccessAuthenticatedAccount()
            && $customer->emailVerified
            && strcasecmp(trim($customer->email), trim($email)) === 0;
    }

    private function renderStockAlertConfirmation(
        string $token,
        bool $submitDone,
        bool $confirmed,
        int $status
    ): ResponseInterface {
        if ($this->twig !== null) {
            $html = $this->twig->render('cms/catalog/stock_alert_confirm.twig', [
                'token'       => $token,
                'submit_done' => $submitDone,
                'confirmed'   => $confirmed,
            ]);
            return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, $status);
        }

        $msg = 'Confirm availability alert via POST.';
        if ($submitDone) {
            $msg = $confirmed ? 'Availability alert confirmed.' : 'Confirmation link invalid or already used.';
        }

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $msg, $status);
    }

    private function guardCpqUploadSessionAndCapability(ServerRequestInterface $request): ?ResponseInterface
    {
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $hasActiveSession = $this->session !== null && $this->session->isActive();

        if ($customerId === null && !$hasActiveSession) {
            return $this->jsonError(
                $this->responseFactory,
                'An active storefront session is required to upload CPQ files.',
                403
            );
        }
        if (
            $this->capabilityGate !== null
            && !$this->capabilityGate->isActionPermitted($request, $customerId, 'cms.manage_cart', 'cms_cart')
        ) {
            return $this->jsonError($this->responseFactory, 'File upload is not permitted.', 403);
        }

        return null;
    }

    private function checkUploadQuotas(UploadedFileInterface $uploaded, string $clientIp): ?ResponseInterface
    {
        $incomingSize = max(1, (int) ($uploaded->getSize() ?? 0));
        if (!CmsCpqUploadQuotaGuard::canAcceptUpload($clientIp, $incomingSize)) {
            return $this->jsonError($this->responseFactory, 'Upload quota exceeded.', 429);
        }
        $exceedsSession = $this->session !== null
            && $this->session->isActive()
            && ((int) $this->session->get(self::SESSION_CPQ_COUNT_KEY, 0) >= self::MAX_CPQ_UPLOADS_PER_SESSION
                || ((int) $this->session->get(self::SESSION_CPQ_BYTES_KEY, 0) + $incomingSize)
                    > self::MAX_CPQ_BYTES_PER_SESSION);

        return $exceedsSession
            ? $this->jsonError($this->responseFactory, 'Upload quota exceeded for current session.', 429)
            : null;
    }

    private function recordSessionUploadQuota(int $storedBytes): void
    {
        if ($this->session === null || !$this->session->isActive()) {
            return;
        }
        $count = (int) $this->session->get(self::SESSION_CPQ_COUNT_KEY, 0);
        $bytes = (int) $this->session->get(self::SESSION_CPQ_BYTES_KEY, 0);
        $this->session->set(self::SESSION_CPQ_COUNT_KEY, $count + 1);
        $this->session->set(self::SESSION_CPQ_BYTES_KEY, $bytes + max(0, $storedBytes));
    }
}
