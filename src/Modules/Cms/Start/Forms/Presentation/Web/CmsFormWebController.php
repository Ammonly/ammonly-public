<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\DTO\CmsFormSubmitRequestDto;
use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Domain\Model\CmsFormSchemaDefinition;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsPrivacyHttpResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront Web & HTMX Controller handling declarative CMS Form (`cms_form`) submissions
 * (`POST /forms/{slug}/submit` & `POST /shop/forms/{slug}/submit`).
 *
 * @package App\Modules\Cms\Start\Forms\Presentation\Web
 */
final readonly class CmsFormWebController
{
    private CmsViewAccessPolicy $accessPolicy;

    public function __construct(
        private CmsPageService $pageService,
        private CmsFormSubmissionIntakeService $intakeService,
        private CmsPrivacyHttpResponder $responder,
        private RequestValidationService $validator = new RequestValidationService(),
        private ?CmsConfigService $configService = null,
        ?CmsViewAccessPolicy $accessPolicy = null,
        private ?CmsCatalogService $catalogService = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
    ) {
        $this->accessPolicy = $accessPolicy ?? new CmsViewAccessPolicy();
    }

    public function submit(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $validation = $this->validator->validateRequest($request, CmsFormSubmitRequestDto::class);
        if (!$validation->isValid() || !$validation->getDto() instanceof CmsFormSubmitRequestDto) {
            return $this->renderOutcome($request, [
                'accepted'     => false,
                'http_status'  => 422,
                'message'      => 'Invalid form submission payload.',
                'redirect_url' => null,
                'errors'       => ['_form' => 'Invalid form submission payload.'],
            ]);
        }

        $dto = $validation->getDto();
        $locale = $this->resolveLocale($request, $dto->languageCode);
        $page = $this->resolveAccessibleFormPage($request, $slug, $locale);
        if ($page === null) {
            return $this->renderOutcome($request, [
                'accepted'     => false,
                'http_status'  => 404,
                'message'      => 'Form page not found.',
                'redirect_url' => null,
                'errors'       => ['_form' => 'Form page not found.'],
            ]);
        }

        $schema = CmsFormSchemaDefinition::fromPageNode($page, $page->slug);
        $outcome = $this->intakeService->submit($schema, $dto, [
            'locale'      => $locale,
            'page_id'     => $page->id,
            'page_active' => $page->isActive && ((int) ($page->toAccessRow()['special_access'] ?? 1)) === 1,
            'client_ip'   => ClientIpResolver::fromEnvironment()->resolve($request),
            'user_agent'  => trim($request->getHeaderLine('User-Agent')) ?: null,
            'source'      => 'shop_cms_form_web',
        ]);

        return $this->renderOutcome($request, $outcome);
    }

    /**
     * @param array<string, mixed> $outcome
     */
    private function renderOutcome(ServerRequestInterface $request, array $outcome): ResponseInterface
    {
        $accepted = !empty($outcome['accepted']);
        $status = $accepted ? 200 : (int) ($outcome['http_status'] ?? 422);
        $redirect = is_string($outcome['redirect_url'] ?? null)
            && SafeRedirectPathNormalizer::isSafe($outcome['redirect_url'])
            ? trim($outcome['redirect_url'])
            : null;
        $isHtmx = strtolower($request->getHeaderLine('HX-Request')) === 'true';

        if ($isHtmx) {
            $resp = $this->responder->renderHtml($request, 'cms/_partials/cms_form_submit_result.twig', [
                'accepted'     => $accepted,
                'message'      => (string) ($outcome['message'] ?? ''),
                'redirect_url' => $redirect,
                'errors'       => is_array($outcome['errors'] ?? null) ? $outcome['errors'] : [],
            ], $status);

            return ($accepted && $redirect !== null) ? $resp->withHeader('HX-Redirect', $redirect) : $resp;
        }

        if ($accepted && $redirect !== null) {
            return $this->responder->redirect($redirect);
        }

        return $this->responder->json([
            'accepted'     => $accepted,
            'message'      => (string) ($outcome['message'] ?? ''),
            'redirect_url' => $redirect,
            'errors'       => is_array($outcome['errors'] ?? null) ? $outcome['errors'] : [],
        ], $accepted ? 201 : $status);
    }

    private function resolveAccessibleFormPage(
        ServerRequestInterface $request,
        string $slug,
        string $locale,
    ): ?CmsPage {
        $page = $this->pageService->getPageBySlug($slug, $locale) ?? $this->pageService->getPageBySlug($slug);
        if ($page === null) {
            return null;
        }
        $visitorCtx = CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);

        return $this->pageService->isPageAccessible($page, $this->accessPolicy, $visitorCtx, $this->catalogService)
            ? $page
            : null;
    }

    private function resolveLocale(ServerRequestInterface $request, string $dtoLanguageCode = ''): string
    {
        $allowed = $this->configService?->allowedLocales() ?? ['en', 'pl'];
        foreach ([$dtoLanguageCode, (string) ($request->getAttribute('storefront_locale') ?? '')] as $candidate) {
            $clean = strtolower(substr(trim($candidate), 0, 2));
            if ($clean !== '' && in_array($clean, $allowed, true)) {
                return $clean;
            }
        }
        $accept = trim($request->getHeaderLine('Accept-Language'));
        if ($accept !== '' && preg_match('/^([a-zA-Z]{2})(?:[-_,;]|$)/', $accept, $m) === 1) {
            $browserLang = strtolower($m[1]);
            if (in_array($browserLang, $allowed, true)) {
                return $browserLang;
            }
        }

        return $this->configService?->defaultLocale() ?? 'en';
    }
}
