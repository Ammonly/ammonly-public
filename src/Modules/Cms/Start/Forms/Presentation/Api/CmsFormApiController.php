<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\Controller\AbstractTierApiController;
use App\Core\Cms\Application\DTO\CmsFormSubmitRequestDto;
use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Domain\Model\CmsFormSchemaDefinition;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront Guest-Plane REST API Controller for declarative CMS Form (`cms_form`) submissions.
 *
 * Endpoint:
 * - `POST /api/v1/cms/forms/{slug}/submit`
 *
 * @package App\Modules\Cms\Start\Forms\Presentation\Api
 */
final readonly class CmsFormApiController extends AbstractTierApiController
{
    private CmsViewAccessPolicy $accessPolicy;

    public function __construct(
        ResponseFactoryInterface $responseFactory,
        private CmsPageService $pageService,
        private CmsFormSubmissionIntakeService $intakeService,
        private ?CmsConfigService $configService = null,
        private ?TierResidencyPolicy $residencyPolicy = null,
        ?CmsViewAccessPolicy $accessPolicy = null,
        private ?CmsCatalogService $catalogService = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
    ) {
        parent::__construct($responseFactory);
        $this->accessPolicy = $accessPolicy ?? new CmsViewAccessPolicy();
    }

    public function submit(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $validation = $this->validateDto($request, CmsFormSubmitRequestDto::class);
        if (!$validation->isValid || !$validation->dto instanceof CmsFormSubmitRequestDto) {
            return $this->jsonError(
                $this->responseFactory,
                'Invalid form submission payload.',
                422,
                $validation->errors
            );
        }

        $dto = $validation->dto;
        $locale = $this->resolveLocale($request, $dto->languageCode);
        $page = $this->resolveAccessibleFormPage($request, $slug, $locale);

        return $page === null
            ? $this->jsonError($this->responseFactory, 'Form page not found.', 404)
            : $this->processSubmission($request, $page, $dto, $locale);
    }

    private function processSubmission(
        ServerRequestInterface $request,
        CmsPage $page,
        CmsFormSubmitRequestDto $dto,
        string $locale,
    ): ResponseInterface {
        $schema = CmsFormSchemaDefinition::fromPageNode($page, $page->slug);
        $result = $this->intakeService->submit($schema, $dto, [
            'locale'      => $locale,
            'page_id'     => $page->id,
            'page_active' => $page->isActive && ((int) ($page->toAccessRow()['special_access'] ?? 1)) === 1,
            'client_ip'   => $this->resolveClientIp($request),
            'user_agent'  => trim($request->getHeaderLine('User-Agent')) ?: null,
            'source'      => 'shop_cms_form_api',
        ]);

        if (!$result['accepted']) {
            return $this->jsonError(
                $this->responseFactory,
                (string) $result['message'],
                (int) $result['http_status'],
                is_array($result['errors'] ?? null) ? $result['errors'] : []
            );
        }

        return $this->jsonSuccess($this->responseFactory, $this->buildSuccessPayload($result), 201);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function buildSuccessPayload(array $result): array
    {
        $isOnDemand = $this->residencyPolicy?->isOnDemandTier(CmsTierContext::tier()) === true;
        if ($isOnDemand || !empty($result['decoy'])) {
            return WriteOnlyIntakeReceipt::publicAcknowledgement() + [
                'message'      => $result['message'],
                'redirect_url' => $result['redirect_url'],
            ];
        }

        return [
            'accepted'      => true,
            'submission_id' => $result['submission_id'],
            'event_uuid'    => $result['event_uuid'],
            'message'       => $result['message'],
            'redirect_url'  => $result['redirect_url'],
        ];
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
