<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\Controller\AbstractTierApiController;
use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsB2bLeadModalSubmitDto;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Storefront Guest-Plane REST API Controller for Modal B2B Lead & Partner Inquiry submissions
 * (`POST /api/v1/cms/lead-inquiry/submit`), backed by unified `CmsFormSubmissionIntakeService` (`#146 cms_forms`).
 *
 * @package App\Modules\Cms\Start\Forms\Presentation\Api
 */
final readonly class CmsB2bLeadModalApiController extends AbstractTierApiController
{
    public function __construct(
        ResponseFactoryInterface $responseFactory,
        private CmsFormSubmissionIntakeService $intakeService,
        private ?CmsConfigService $configService = null,
        private ?TierResidencyPolicy $residencyPolicy = null,
    ) {
        parent::__construct($responseFactory);
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validateDto($request, CmsB2bLeadModalSubmitDto::class);
        $rawDto = $validation->dto instanceof CmsB2bLeadModalSubmitDto ? $validation->dto : null;
        if ($rawDto !== null && trim($rawDto->websiteUrl) !== '') {
            return $this->jsonSuccess($this->responseFactory, WriteOnlyIntakeReceipt::publicAcknowledgement(), 201);
        }
        if (!$validation->isValid || !$rawDto instanceof CmsB2bLeadModalSubmitDto) {
            return $this->jsonError(
                $this->responseFactory,
                'Invalid B2B lead submission payload.',
                422,
                $validation->errors
            );
        }

        return $this->processValidatedLead($request, $rawDto);
    }

    private function processValidatedLead(
        ServerRequestInterface $request,
        CmsB2bLeadModalSubmitDto $dto,
    ): ResponseInterface {
        [$schema, $cmsDto] = $dto->toCmsFormSchemaAndSubmitDto();
        $result = $this->intakeService->submit($schema, $cmsDto, [
            'locale'     => $this->resolveLocale($request, $dto->languageCode),
            'client_ip'  => $this->resolveClientIp($request),
            'user_agent' => trim($request->getHeaderLine('User-Agent')) ?: null,
            'source'     => 'b2b_lead_modal',
        ]);

        if (!$result['accepted']) {
            return $this->jsonError(
                $this->responseFactory,
                (string) $result['message'],
                (int) $result['http_status'],
                is_array($result['errors'] ?? null) ? $result['errors'] : []
            );
        }

        $isOnDemand = $this->residencyPolicy?->isOnDemandTier(CmsTierContext::tier()) === true;
        $payload = ($isOnDemand || !empty($result['decoy']))
            ? WriteOnlyIntakeReceipt::publicAcknowledgement()
            : [
                'accepted'   => true,
                'lead_id'    => $result['submission_id'],
                'event_uuid' => $result['event_uuid'],
            ];

        return $this->jsonSuccess($this->responseFactory, $payload, 201);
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
