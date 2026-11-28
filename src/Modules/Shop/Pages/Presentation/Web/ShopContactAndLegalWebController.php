<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Chat\Application\DTO\ShopContactInquiryDto;
use App\Modules\Shop\Chat\Application\Service\ShopProductChatService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Pages\Application\Service\CmsContentPluginProcessor;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Markup;
use Yiisoft\Session\SessionInterface;

/**
 * Handles HTMX legal document modal previews (`GET /shop/legal/{slug}`) and
 * storefront contact form submissions (`POST /shop/contact/submit`).
 *
 * @package App\Modules\Shop\Pages\Presentation\Web
 */
final readonly class ShopContactAndLegalWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';

    public function __construct(
        private ShopPageService $pageService,
        private ShopProductChatService $chatService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        private ?CmsContentPluginProcessor $contentPluginProcessor = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?StorefrontConfigService $configService = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?ShopCatalogService $catalogService = null
    ) {
    }

    /**
     * Renders a legal/CMS page body fragment for the quick-preview modal without leaving Checkout/Register.
     */
    public function legalModal(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $cleanSlug = trim($slug, '/ ');
        $locale = $this->resolveLocale($request);
        $page = $cleanSlug !== '' ? $this->pageService->getPageBySlug($cleanSlug, $locale) : null;
        if ($page === null) {
            return $this->renderLegalModalHtml(null, '', '', 404);
        }

        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $visitorCtx = ['is_authenticated' => $customerId !== null, 'user_id' => $customerId];
        $policy = $this->viewAccessPolicy ?? new StorefrontViewAccessPolicy();
        $catAllowed = $this->catalogService === null || $this->catalogService->isCategoryIdAccessible(
            $page->categoryId,
            $this->catalogService->getAllCategories(),
            $policy,
            $visitorCtx
        );
        if (!$policy->canAccess($page->viewAccess, $visitorCtx, $page->toArray()) || !$catAllowed) {
            return $this->renderLegalModalHtml(null, '', '', 404);
        }

        $contentHtml = HtmlSanitizerService::sanitizeRichText($page->content);
        if ($this->contentPluginProcessor !== null && str_contains($contentHtml, '{')) {
            $lang = $page->languageCode !== '*' ? $page->languageCode : $this->resolveLocale($request);
            $contentHtml = $this->contentPluginProcessor->process($contentHtml, [
                'language_code'   => $lang,
                'visitor_context' => $visitorCtx,
            ]);
        }

        $fullUrl = '/shop/' . ltrim($page->slug, '/');
        return $this->renderLegalModalHtml($page, $contentHtml, $fullUrl, 200);
    }

    /**
     * Processes storefront contact form submissions via HTMX partial swap or PRG redirect.
     */
    public function submitContact(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $isHtmx = $request->getHeaderLine('HX-Request') !== '';
        $locale = $this->resolveLocale($request);

        $valResult = $this->validationService->validateRequest($request, ShopContactInquiryDto::class);
        $dto = $valResult->isValid && $valResult->dto instanceof ShopContactInquiryDto ? $valResult->dto : null;
        $validationError = null;
        if ($dto === null) {
            $validationError = $valResult->getFirstError() ?? 'Please complete all required fields.';
        } elseif (!$dto->privacyAccepted) {
            $validationError = 'You must accept the Privacy Policy to submit an inquiry.';
        }

        if ($validationError !== null || $dto === null) {
            return $this->renderContactFormResponse($isHtmx, false, null, $validationError, $body, $locale, 422);
        }

        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        try {
            $result = $this->chatService->submitGeneralInquiry($dto, $customerId);

            return $this->renderContactFormResponse(
                $isHtmx,
                true,
                $result['ticket_ref'],
                null,
                [],
                $locale,
                200
            );
        } catch (InvalidArgumentException $e) {
            error_log('[ShopContactAndLegalWebController] submitContact validation: ' . $e->getMessage());

            return $this->renderContactFormResponse(
                $isHtmx,
                false,
                null,
                'Unable to submit your contact inquiry. Please verify the form fields and try again.',
                $body,
                $locale,
                422
            );
        }
    }

    private function renderLegalModalHtml(
        mixed $page,
        string $contentHtml,
        string $fullUrl,
        int $status
    ): ResponseInterface {
        $html = $this->twig->render('shop/partials/legal_modal_body.twig', [
            'page'           => $page,
            'content_markup' => new Markup($contentHtml, 'UTF-8'),
            'full_page_url'  => $fullUrl,
        ]);

        return $this->htmlResponse($html, $status);
    }

    /**
     * @param array<string, mixed> $formData
     */
    private function renderContactFormResponse(
        bool $isHtmx,
        bool $submitted,
        ?string $ticketRef,
        ?string $errorMsg,
        array $formData,
        string $locale,
        int $status
    ): ResponseInterface {
        if (!$isHtmx && $submitted) {
            $contactSlug = $this->configService?->contactPageSlug($locale) ?? 'kontakt';
            $target = '/shop/' . ltrim($contactSlug, '/') . '?sent=1&ref=' . urlencode((string) $ticketRef);
            return $this->responseFactory->createResponse(303)->withHeader('Location', $target);
        }

        $html = $this->twig->render('shop/partials/contact_form.twig', [
            'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            'contact_submitted' => $submitted,
            'ticket_ref'        => $ticketRef,
            'error_msg'         => $errorMsg,
            'form_data'         => $formData,
        ]);

        return $this->htmlResponse($html, $status);
    }

    private function resolveLocale(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('storefront_locale');
        if (is_string($attr) && trim($attr) !== '') {
            return strtolower(trim($attr));
        }

        return $this->configService?->defaultLocale() ?? 'pl';
    }

    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }
}
