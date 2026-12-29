<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Pdf\Infrastructure\Driver\ChromiumRendererDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\MinimalBinaryPdfFallbackDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\PdfRendererDriverInterface;
use App\Modules\Cms\Ecommerce\Cart\Application\DTO\CmsCartExtendedActionDto;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartExtendedService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Exception\CmsCartException;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\Http\Header;
use Yiisoft\Session\SessionInterface;

/**
 * Handles Cart 2.0 Web actions hydrated strictly via `RequestValidationService`:
 * - `POST /shop/cart/gift-card`
 * - `POST /shop/cart/quick-order`
 * - `POST /shop/cart/save-for-later` & `POST /shop/cart/move-to-cart`
 * - `GET /shop/cart/quote-pdf`
 */
final readonly class CmsCartExtendedWebController
{
    private const string ROUTE_CART = '/cms/cart';

    private PdfRendererDriverInterface $pdfDriver;

    public function __construct(
        private CmsCartService $cartService,
        private CmsCartExtendedService $extendedService,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        ?PdfRendererDriverInterface $pdfDriver = null,
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
        $this->pdfDriver = $pdfDriver ?? new ChromiumRendererDriver(new MinimalBinaryPdfFallbackDriver());
    }

    public function quickOrder(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $isNew, $userId] = $this->resolveContext($request);
        $dto = $this->hydrateDto($request);
        $lines = $dto->skuLines;
        $files = $request->getUploadedFiles();
        $csvFile = $files['sku_csv_file'] ?? null;
        if ($csvFile instanceof \Psr\Http\Message\UploadedFileInterface && $csvFile->getError() === UPLOAD_ERR_OK) {
            $csvContent = $this->extractSafeCsvContent($csvFile);
            if ($csvContent !== '') {
                $lines = trim($lines . "\n" . $csvContent);
            }
        }
        try {
            $added = $this->extendedService->bulkAddBySkuCsv($token, $userId, $lines);
        } catch (CmsCartException) {
            $added = 0;
        }

        return $this->redirectCart($request, $token, $isNew, '?quick_added=' . $added);
    }

    public function redeemGiftCard(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $isNew, $userId] = $this->resolveContext($request);
        if ($userId === null || $userId <= 0) {
            return $this->responseFactory->createResponse(303)->withHeader('Location', '/cms/login');
        }
        $dto = $this->hydrateDto($request);
        try {
            $this->extendedService->redeemGiftCardForUser($userId, $dto->giftCardCode);
            return $this->redirectCart($request, $token, $isNew, '?gift_card_applied=1');
        } catch (\InvalidArgumentException) {
            return $this->redirectCart($request, $token, $isNew, '?gift_card_error=1');
        }
    }

    public function saveForLater(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $isNew, $userId] = $this->resolveContext($request);
        $dto = $this->hydrateDto($request);
        if ($dto->itemId > 0) {
            $this->extendedService->saveItemForLater($token, $userId, $dto->itemId);
        }

        return $this->redirectCart($request, $token, $isNew, '#saved-for-later');
    }

    public function moveToCart(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $isNew, $userId] = $this->resolveContext($request);
        $dto = $this->hydrateDto($request);
        if ($dto->savedId > 0) {
            try {
                $this->extendedService->moveSavedItemToCart($token, $userId, $dto->savedId);
            } catch (CmsCartException) {
                return $this->redirectCart($request, $token, $isNew, '?error=unavailable');
            }
        }

        return $this->redirectCart($request, $token, $isNew);
    }

    public function downloadQuotePdf(ServerRequestInterface $request): ResponseInterface
    {
        [$token, , $userId] = $this->resolveContext($request);
        $cart = $this->cartService->resolveSafeViewCart($token, $userId);
        if ($cart->isEmpty()) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', self::ROUTE_CART);
        }

        $html = $this->extendedService->renderPreliminaryQuoteHtml($cart);
        $pdfBytes = $this->pdfDriver->renderPdf($html, ['format' => 'A4', 'printBackground' => true]);
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader(Header::CONTENT_DISPOSITION, ContentDispositionHeader::attachment('cart-quote.pdf'))
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY');
        $response->getBody()->write($pdfBytes);

        return $response;
    }

    private function hydrateDto(ServerRequestInterface $request): CmsCartExtendedActionDto
    {
        $val = $this->validationService->validateRequest($request, CmsCartExtendedActionDto::class);

        return $val->dto instanceof CmsCartExtendedActionDto ? $val->dto : new CmsCartExtendedActionDto();
    }

    private function extractSafeCsvContent(\Psr\Http\Message\UploadedFileInterface $file): string
    {
        $filename = strtolower(trim((string) ($file->getClientFilename() ?? '')));
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        if ($filename !== '' && !in_array($ext, ['csv', 'txt'], true)) {
            return '';
        }
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $content = $stream->read(65537);
        if ($content === '' || strlen($content) > 65536 || str_contains($content, "\0")) {
            return '';
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : '';
    }

    /** @return array{0: string, 1: bool, 2: ?int} */
    private function resolveContext(ServerRequestInterface $request): array
    {
        [$token, $isNew] = \App\Modules\Cms\Ecommerce\Cart\Application\Support\CmsCartCookieToken::resolveFromRequest(
            $request
        );
        $userId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);

        return [$token, $isNew, $userId];
    }

    private function redirectCart(
        ServerRequestInterface $request,
        string $token,
        bool $isNew,
        string $suffix = ''
    ): ResponseInterface {
        $res = $this->responseFactory->createResponse(303)->withHeader('Location', self::ROUTE_CART . $suffix);
        if ($isNew) {
            $cookie = \App\Modules\Cms\Ecommerce\Cart\Application\Support\CmsCartCookieToken::buildSetCookieHeader(
                $request,
                $token
            );
            return $res->withAddedHeader('Set-Cookie', $cookie);
        }

        return $res;
    }
}
