<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyClearDto;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyConsentDto;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyPreferencesDto;
use App\Modules\Cms\Start\Settings\Application\Service\CmsPrivacyCookieHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsPrivacyStateService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Isolated Guest ("Gosc") storefront privacy, cookie consent, and optional data management controller.
 *
 * Strictly denies authenticated customer sessions (302 redirect on GET, 403 JSON on POST).
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Web
 */
final readonly class CmsGuestPrivacyWebController
{
    private const string CUSTOMER_PRIVACY_URL = '/cms/account/privacy';

    public function __construct(
        private CmsPrivacyStateService $privacyService,
        private CmsPrivacyHttpResponder $responder
    ) {
    }

    public function page(ServerRequestInterface $request): ResponseInterface
    {
        $guard = $this->guardGuestOnly($request, false, self::CUSTOMER_PRIVACY_URL);
        if ($guard !== null) {
            return $guard;
        }

        $this->responder->ensureSessionActive();
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, null, null);

        return $this->responder->renderHtml(
            $request,
            'cms/privacy/guest_privacy.twig',
            ['privacy' => $snapshot, 'is_modal' => false]
        );
    }

    public function modal(ServerRequestInterface $request): ResponseInterface
    {
        $guard = $this->guardGuestOnly($request, false, '/cms/account/privacy/modal');
        if ($guard !== null) {
            return $guard;
        }

        $this->responder->ensureSessionActive();
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, null, null);

        return $this->responder->renderHtml(
            $request,
            'cms/privacy/_privacy_modal.twig',
            ['privacy' => $snapshot, 'is_modal' => true]
        );
    }

    public function consent(ServerRequestInterface $request): ResponseInterface
    {
        $guard = $this->guardGuestOnly($request, true);
        if ($guard !== null) {
            return $guard;
        }

        $validation = $this->responder->validateConsentDto($request);
        if (!$validation->isValid()) {
            return $this->responder->json([
                'ok'     => false,
                'error'  => $validation->getFirstError() ?? 'Invalid cookie consent payload.',
                'errors' => $validation->getErrors(),
            ], 422);
        }

        /** @var CmsPrivacyConsentDto $dto */
        $dto = $validation->getDto();
        $saved = $this->privacyService->saveConsent($request, $dto);
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, null, null);

        return $this->responder->json([
            'ok'         => true,
            'actor_type' => 'guest',
            'consent'    => $saved['consent'],
            'privacy'    => $snapshot,
        ], 200, $saved['cookies']);
    }

    public function preferences(ServerRequestInterface $request): ResponseInterface
    {
        $guard = $this->guardGuestOnly($request, true);
        if ($guard !== null) {
            return $guard;
        }

        $validation = $this->responder->validatePreferencesDto($request);
        if (!$validation->isValid()) {
            return $this->responder->json([
                'ok'     => false,
                'error'  => $validation->getFirstError() ?? 'Invalid preferences payload.',
                'errors' => $validation->getErrors(),
            ], 422);
        }

        /** @var CmsPrivacyPreferencesDto $dto */
        $dto = $validation->getDto();
        $saved = $this->privacyService->savePreferences($request, $dto, null);
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, null, null);

        return $this->responder->json([
            'ok'          => true,
            'actor_type'  => 'guest',
            'preferences' => $saved['preferences'],
            'privacy'     => $snapshot,
        ], 200, $saved['cookies']);
    }

    public function clear(ServerRequestInterface $request): ResponseInterface
    {
        $guard = $this->guardGuestOnly($request, true);
        if ($guard !== null) {
            return $guard;
        }

        $validation = $this->responder->validateClearDto($request);
        if (!$validation->isValid()) {
            return $this->responder->json([
                'ok'     => false,
                'error'  => $validation->getFirstError() ?? 'Invalid clear scope payload.',
                'errors' => $validation->getErrors(),
            ], 422);
        }

        /** @var CmsPrivacyClearDto $dto */
        $dto = $validation->getDto();

        return $this->executeClear($request, $dto);
    }

    private function executeClear(ServerRequestInterface $request, CmsPrivacyClearDto $dto): ResponseInterface
    {
        $cleared = $this->privacyService->clearOptionalData($request, $dto, null);
        if ($cleared['status'] !== 200) {
            return $this->responder->json([
                'ok'    => false,
                'scope' => $cleared['scope'],
                'error' => $cleared['error'] ?? 'Requested data cannot be deleted.',
            ], $cleared['status']);
        }

        $snapshotRequest = CmsPrivacyCookieHelper::stripClearedCookies($request, $cleared['cleared']);
        $snapshot = $this->privacyService->buildDetailedSnapshot($snapshotRequest, null, null);

        return $this->responder->json([
            'ok'         => true,
            'actor_type' => 'guest',
            'scope'      => $cleared['scope'],
            'cleared'    => $cleared['cleared'],
            'cart_count' => $snapshot['clearable_data']['cart']['items_count'] ?? 0,
            'privacy'    => $snapshot,
        ], 200, $cleared['cookies']);
    }

    private function guardGuestOnly(
        ServerRequestInterface $request,
        bool $isMutation,
        string $redirectTarget = self::CUSTOMER_PRIVACY_URL
    ): ?ResponseInterface {
        $customerId = $this->responder->resolveCustomerId($request);
        if ($customerId !== null && $customerId > 0) {
            return $this->rejectAuthenticatedCustomer($request, $isMutation, $redirectTarget);
        }

        if ($isMutation && !$this->responder->ensureSessionActive()) {
            return $this->responder->json([
                'ok'    => false,
                'error' => 'Active guest session is required for privacy mutations.',
            ], 403);
        }

        return null;
    }

    private function rejectAuthenticatedCustomer(
        ServerRequestInterface $request,
        bool $isMutation,
        string $redirectTarget
    ): ResponseInterface {
        if ($isMutation || $this->responder->wantsJsonOrFragment($request)) {
            return $this->responder->json([
                'ok'           => false,
                'error'        => 'Authenticated customers must use customer privacy settings.',
                'redirect_url' => self::CUSTOMER_PRIVACY_URL,
            ], 403);
        }

        return $this->responder->redirect($redirectTarget);
    }
}
