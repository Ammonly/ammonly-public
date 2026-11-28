<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
use App\Modules\Shop\Catalog\Application\DTO\ShopCpqUploadRequestDto;
use App\Modules\Shop\Catalog\Application\DTO\ShopStockAlertDto;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopPdpMerchandisingService;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Modules\Shop\Shared\Application\Service\ShopMagicByteUploadValidator;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Handles PDP 2.0 interactive actions:
 * - `POST /shop/stock-alert` (Back-in-Stock email notification subscription)
 * - `POST /shop/cpq/upload` (Magic-byte verified CPQ specification file upload)
 */
final readonly class ShopCatalogPdpActionWebController
{
    use ApiResponseTrait;

    private const int MAX_CPQ_UPLOADS_PER_SESSION = 10;
    private const int MAX_CPQ_BYTES_PER_SESSION = 20_971_520;
    private const string SESSION_CPQ_COUNT_KEY = 'shop_cpq_upload_count';
    private const string SESSION_CPQ_BYTES_KEY = 'shop_cpq_upload_bytes';

    public function __construct(
        private ShopPdpMerchandisingService $pdpService,
        private ResponseFactoryInterface $responseFactory,
        private ShopMagicByteUploadValidator $uploadValidator = new ShopMagicByteUploadValidator(),
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?ShopCatalogService $catalogService = null,
        private ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?StorefrontCapabilityGateService $capabilityGate = null
    ) {
    }

    public function subscribeStockAlert(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, ShopStockAlertDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof ShopStockAlertDto) {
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
            $ok = $this->pdpService->subscribeBackInStockAlert($dto->productId, $dto->email, $dto->variantId);
            $response = $this->jsonSuccess($this->responseFactory, [
                'subscribed' => $ok,
                'message'    => 'You will be notified as soon as this product becomes available.',
            ]);
        } catch (InvalidArgumentException $e) {
            error_log('[ShopCatalogPdpActionWebController] stockAlert validation: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Unable to register stock notification alert.', 422);
        }

        return $response;
    }

    public function uploadCpqFile(ServerRequestInterface $request): ResponseInterface
    {
        $preError = $this->guardCpqUploadSessionAndCapability($request);
        $uploaded = $request->getUploadedFiles()['cpq_file'] ?? null;
        if ($preError === null && !$uploaded instanceof UploadedFileInterface) {
            $preError = $this->jsonError($this->responseFactory, 'No CPQ specification file provided.', 422);
        }
        if ($preError === null && $uploaded instanceof UploadedFileInterface) {
            $preError = $this->checkSessionUploadQuota($uploaded);
        }
        $cpqVal = $this->validationService->validateRequest($request, ShopCpqUploadRequestDto::class);
        if ($preError === null && (!$cpqVal->isValid || !$cpqVal->dto instanceof ShopCpqUploadRequestDto)) {
            $preError = $this->jsonError($this->responseFactory, 'Invalid CPQ product reference.', 422);
        }
        $productId = $cpqVal->dto instanceof ShopCpqUploadRequestDto ? $cpqVal->dto->productId : 0;
        if ($preError === null && $productId > 0) {
            $preError = $this->verifyCpqProductAccess($request, $productId);
        }
        if ($preError !== null) {
            return $preError;
        }
        assert($uploaded instanceof UploadedFileInterface);

        try {
            $stored = $this->uploadValidator->validateAndStore($uploaded, ['pdf', 'image', 'dxf'], 'shop_cpq');
            $this->recordSessionUploadQuota((int) $stored['size']);
            $response = $this->jsonSuccess($this->responseFactory, $stored);
        } catch (InvalidArgumentException $e) {
            error_log('[ShopCatalogPdpActionWebController] cpqUpload validation: ' . $e->getMessage());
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
            }
        }

        return $error;
    }

    private function verifyCpqProductAccess(ServerRequestInterface $request, int $productId): ?ResponseInterface
    {
        $error = null;
        if ($this->catalogService !== null) {
            $product = $this->catalogService->getProduct($productId);
            if ($product === null || !$this->isProductAccessible($request, $product)) {
                $error = $this->jsonError($this->responseFactory, 'Selected product is not available.', 404);
            } elseif ($this->pdpService->loadCpqFields($productId) === []) {
                $error = $this->jsonError($this->responseFactory, 'Product does not support CPQ file uploads.', 422);
            }
        }

        return $error;
    }

    private function isProductAccessible(ServerRequestInterface $request, Product $product): bool
    {
        if ($this->catalogService === null) {
            return true;
        }
        $visitorCtx = StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
        $policy = $this->viewAccessPolicy ?? new StorefrontViewAccessPolicy();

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

    private function guardCpqUploadSessionAndCapability(ServerRequestInterface $request): ?ResponseInterface
    {
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $hasActiveSession = $this->session !== null && $this->session->isActive();
        $cartCookie = trim((string) ($request->getCookieParams()['ammonly_cart_id'] ?? ''));
        $hasCartToken = preg_match('/^[a-f0-9]{16,128}$/i', $cartCookie) === 1;

        if ($customerId === null && !$hasActiveSession && !$hasCartToken) {
            return $this->jsonError(
                $this->responseFactory,
                'An active storefront session is required to upload CPQ files.',
                403
            );
        }
        if (
            $this->capabilityGate !== null
            && !$this->capabilityGate->isActionPermitted($request, $customerId, 'shop.manage_cart', 'shop_cart')
        ) {
            return $this->jsonError($this->responseFactory, 'File upload is not permitted.', 403);
        }

        return null;
    }

    private function checkSessionUploadQuota(UploadedFileInterface $uploaded): ?ResponseInterface
    {
        if ($this->session === null || !$this->session->isActive()) {
            return null;
        }
        $count = (int) $this->session->get(self::SESSION_CPQ_COUNT_KEY, 0);
        $bytes = (int) $this->session->get(self::SESSION_CPQ_BYTES_KEY, 0);
        $incomingSize = max(0, (int) ($uploaded->getSize() ?? 0));
        if ($count >= self::MAX_CPQ_UPLOADS_PER_SESSION || ($bytes + $incomingSize) > self::MAX_CPQ_BYTES_PER_SESSION) {
            return $this->jsonError($this->responseFactory, 'Upload quota exceeded for current session.', 429);
        }

        return null;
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
