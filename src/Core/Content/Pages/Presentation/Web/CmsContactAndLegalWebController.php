<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Portal\Inquiries\Application\DTO\CmsContactInquiryDto;
use App\Core\Portal\Inquiries\Application\Service\CmsProductChatService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Content\Pages\Application\Service\CmsContentPluginProcessor;
use App\Core\Content\Pages\Application\Service\CmsPageService;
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
 * @package App\Core\Content\Pages\Presentation\Web
 */
final readonly class CmsContactAndLegalWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';

    public function __construct(
        private CmsPageService $pageService,
        private CmsProductChatService $chatService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?TierVisibilityAccessPolicy $viewAccessPolicy = null,
        private ?CmsContentPluginProcessor $contentPluginProcessor = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsConfigService $configService = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?CmsCatalogService $catalogService = null,
        private ?TierResidencyPolicy $residencyPolicy = null,
        private ?PowChallengeService $powChallengeService = null,
        private bool $enforcePow = false,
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
        $policy = $this->viewAccessPolicy ?? new TierVisibilityAccessPolicy();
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
        $openBrace = '{}'[0];
        if ($this->contentPluginProcessor !== null && str_contains($contentHtml, $openBrace)) {
            $lang = $page->languageCode !== '*' ? $page->languageCode : $this->resolveLocale($request);
            $contentHtml = $this->contentPluginProcessor->process($contentHtml, [
                'language_code'   => $lang,
                'visitor_context' => $visitorCtx,
            ]);
        }

        $fullUrl = '/cms/' . ltrim($page->slug, '/');
        return $this->renderLegalModalHtml($page, $contentHtml, $fullUrl, 200);
    }

    /**
     * Processes storefront contact form submissions via HTMX partial swap or PRG redirect.
     */
    public function submitContact(ServerRequestInterface $request): ResponseInterface
    {
        $isHtmx = $request->getHeaderLine('HX-Request') !== '';
        $locale = $this->resolveLocale($request);

        $valResult = $this->validationService->validateRequest($request, CmsContactInquiryDto::class);
        $rawDto = $valResult->dto instanceof CmsContactInquiryDto ? $valResult->dto : null;
        if ($rawDto !== null && $rawDto->website !== '') {
            return $this->renderContactFormResponse($isHtmx, true, null, null, [], $locale, 200);
        }

        $stickyFormData = $rawDto?->toFormDataArray() ?? [];
        $dto = $valResult->isValid && $rawDto !== null ? $rawDto : null;
        $validationError = $this->resolveContactValidationError($dto, $valResult->getFirstError());
        if ($validationError !== null || $dto === null) {
            return $this->renderContactFormResponse(
                $isHtmx,
                false,
                null,
                $validationError,
                $stickyFormData,
                $locale,
                422
            );
        }

        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        [$submitted, $publicRef, $submitErr, $status] = $this->executeContactInquirySubmission($dto, $customerId);

        return $this->renderContactFormResponse(
            $isHtmx,
            $submitted,
            $publicRef,
            $submitErr,
            $submitted ? [] : $stickyFormData,
            $locale,
            $status
        );
    }

    /** @return array{0: bool, 1: ?string, 2: ?string, 3: int} */
    private function executeContactInquirySubmission(CmsContactInquiryDto $dto, ?int $customerId): array
    {
        try {
            $result = $this->chatService->submitGeneralInquiry($dto, $customerId);
            $publicRef = ($this->residencyPolicy?->isOnDemandTier(ActiveTierContext::tier()) === true)
                ? null
                : $result['ticket_ref'];

            return [true, $publicRef, null, 200];
        } catch (InvalidArgumentException $e) {
            error_log('[CmsContactAndLegalWebController] submitContact validation: ' . $e->getMessage());

            return [
                false,
                null,
                'Unable to submit your contact inquiry. Please verify the form fields and try again.',
                422,
            ];
        }
    }

    private function renderLegalModalHtml(
        mixed $page,
        string $contentHtml,
        string $fullUrl,
        int $status
    ): ResponseInterface {
        $html = $this->twig->render('cms/partials/legal_modal_body.twig', [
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
            $refSuffix = ($ticketRef !== null && $ticketRef !== '') ? ('&ref=' . urlencode($ticketRef)) : '';
            $target = '/cms/' . ltrim($contactSlug, '/') . '?sent=1' . $refSuffix;
            return $this->responseFactory->createResponse(303)->withHeader('Location', $target);
        }

        $html = $this->twig->render('cms/partials/contact_form.twig', [
            'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            'contact_submitted' => $submitted,
            'ticket_ref'        => $ticketRef,
            'error_msg'         => $errorMsg,
            'form_data'         => $formData,
            'pow_challenge'     => !$submitted ? $this->powChallengeService?->createChallenge() : null,
        ]);

        return $this->htmlResponse($html, $status);
    }

    private function resolveContactValidationError(?CmsContactInquiryDto $dto, ?string $firstErr): ?string
    {
        $error = null;
        if ($dto === null) {
            $error = $firstErr ?? 'Please complete all required fields.';
        } elseif (!$dto->privacyAccepted) {
            $error = 'You must accept the Privacy Policy to submit an inquiry.';
        } elseif ($this->powChallengeService !== null) {
            $powOk = $dto->powPayload === ''
                ? !$this->enforcePow
                : $this->powChallengeService->verifySolution($dto->powPayload);
            if (!$powOk) {
                $error = 'Proof-of-Work challenge verification failed.';
            }
        }

        return $error;
    }

    private function resolveLocale(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('storefront_locale');
        if (is_string($attr) && trim($attr) !== '') {
            return strtolower(trim($attr));
        }

        return $this->configService?->defaultLocale() ?? 'en';
    }

    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }
}
