<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterCustomerPreferencesDto;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterCustomerPreferenceService;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyClearDto;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyConsentDto;
use App\Modules\Cms\Start\Settings\Application\DTO\CmsPrivacyPreferencesDto;
use App\Modules\Cms\Start\Settings\Application\Service\CmsPrivacyCookieHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsPrivacyStateService;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Isolated authenticated Customer ("Klient") privacy, cookie consent, and security observability controller.
 *
 * Enforces strict BOLA customer identity binding and fails closed (401 JSON / 302 login) for Guests.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Web
 */
final readonly class CmsCustomerPrivacyWebController
{
    public function __construct(
        private CmsPrivacyStateService $privacyService,
        private CmsPrivacyHttpResponder $responder,
        private ?CmsCustomerAccountService $customerService = null,
        private ?CmsNewsletterCustomerPreferenceService $newsletterPrefService = null,
        private TrustedDomainService $trustedDomainService = new TrustedDomainService()
    ) {
    }

    public function page(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->requireCustomer($request, false);
        if ($auth['error_response'] !== null) {
            return $auth['error_response'];
        }

        $customerId = $auth['customer_id'];
        $customer = $auth['customer'];
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, $customerId, $customer);

        return $this->responder->renderHtml(
            $request,
            'cms/account/privacy.twig',
            [
                'active_tab' => 'privacy',
                'customer'   => $customer,
                'privacy'    => $snapshot,
                'is_modal'   => false,
            ]
        );
    }

    public function modal(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->requireCustomer($request, false);
        if ($auth['error_response'] !== null) {
            return $auth['error_response'];
        }

        $customerId = $auth['customer_id'];
        $customer = $auth['customer'];
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, $customerId, $customer);

        return $this->responder->renderHtml(
            $request,
            'cms/privacy/_privacy_modal.twig',
            [
                'customer' => $customer,
                'privacy'  => $snapshot,
                'is_modal' => true,
            ]
        );
    }

    public function consent(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->requireCustomer($request, true);
        if ($auth['error_response'] !== null) {
            return $auth['error_response'];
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
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, $auth['customer_id'], $auth['customer']);

        return $this->responder->json([
            'ok'         => true,
            'actor_type' => 'customer',
            'consent'    => $saved['consent'],
            'privacy'    => $snapshot,
        ], 200, $saved['cookies']);
    }

    public function preferences(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->requireCustomer($request, true);
        if ($auth['error_response'] !== null) {
            return $auth['error_response'];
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
        $customerId = $auth['customer_id'];
        $saved = $this->privacyService->savePreferences($request, $dto, $customerId);
        $snapshot = $this->privacyService->buildDetailedSnapshot($request, $customerId, $auth['customer']);

        return $this->responder->json([
            'ok'          => true,
            'actor_type'  => 'customer',
            'preferences' => $saved['preferences'],
            'privacy'     => $snapshot,
        ], 200, $saved['cookies']);
    }

    public function clear(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->requireCustomer($request, true);
        if ($auth['error_response'] !== null) {
            return $auth['error_response'];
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

        return $this->executeClear($request, $dto, (int) $auth['customer_id'], $auth['customer']);
    }

    public function newsletter(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->requireCustomer($request, false);
        $customer = $auth['customer'];
        if ($auth['error_response'] !== null || $customer === null || $this->newsletterPrefService === null) {
            return $auth['error_response'] ?? $this->unavailableNewsletterResponse($request);
        }

        $validation = $this->responder->validateNewsletterPreferencesDto($request);
        if (!$validation->isValid()) {
            return $this->responder->json([
                'ok'     => false,
                'error'  => $validation->getFirstError() ?? 'Invalid newsletter preferences payload.',
                'errors' => $validation->getErrors(),
            ], 422);
        }

        /** @var CmsNewsletterCustomerPreferencesDto $dto */
        $dto = $validation->getDto();

        return $this->executeNewsletterUpdate($request, (int) $auth['customer_id'], $customer, $dto);
    }

    private function unavailableNewsletterResponse(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responder->wantsJsonOrFragment($request)
            ? $this->responder->json(['ok' => false, 'error' => 'Newsletter preferences unavailable.'], 503)
            : $this->responder->redirect('/cms/account/privacy');
    }

    private function executeNewsletterUpdate(
        ServerRequestInterface $request,
        int $customerId,
        CmsCustomer $customer,
        CmsNewsletterCustomerPreferencesDto $dto
    ): ResponseInterface {
        $loc = strtolower(substr(trim((string) ($request->getAttribute('storefront_locale') ?? '')), 0, 2));
        $locale = preg_match('/^[a-z]{2}$/', $loc) === 1 ? $loc : 'en';
        $rawHost = trim($request->getUri()->getHost());
        $safeHost = ($rawHost !== '' && $this->trustedDomainService->isHostTrusted($rawHost)) ? $rawHost : null;
        $result = $this->newsletterPrefService?->updatePreferences(
            $customer,
            $dto,
            $locale,
            ClientIpResolver::fromEnvironment()->resolve($request),
            $safeHost
        ) ?? ['status' => 'unsubscribed', 'doi_sent' => false, 'active_categories' => [], 'pending_categories' => []];

        if (!$this->responder->wantsJsonOrFragment($request)) {
            return $this->responder->redirect($dto->safeReturnPath('/cms/account/privacy'), 303);
        }

        $snapshot = $this->privacyService->buildDetailedSnapshot($request, $customerId, $customer);

        return $this->responder->json([
            'ok'         => true,
            'actor_type' => 'customer',
            'newsletter' => $result,
            'privacy'    => $snapshot,
        ], 200);
    }

    private function executeClear(
        ServerRequestInterface $request,
        CmsPrivacyClearDto $dto,
        int $customerId,
        ?CmsCustomer $customer
    ): ResponseInterface {
        $cleared = $this->privacyService->clearOptionalData($request, $dto, $customerId);
        if ($cleared['status'] !== 200) {
            return $this->responder->json([
                'ok'    => false,
                'scope' => $cleared['scope'],
                'error' => $cleared['error'] ?? 'Requested data cannot be deleted.',
            ], $cleared['status']);
        }

        $snapshotRequest = CmsPrivacyCookieHelper::stripClearedCookies($request, $cleared['cleared']);
        $snapshot = $this->privacyService->buildDetailedSnapshot($snapshotRequest, $customerId, $customer);

        return $this->responder->json([
            'ok'         => true,
            'actor_type' => 'customer',
            'scope'      => $cleared['scope'],
            'cleared'    => $cleared['cleared'],
            'cart_count' => $snapshot['clearable_data']['cart']['items_count'] ?? 0,
            'privacy'    => $snapshot,
        ], 200, $cleared['cookies']);
    }

    /**
     * @return array{customer_id: int, customer: ?CmsCustomer, error_response: ?ResponseInterface}
     */
    private function requireCustomer(ServerRequestInterface $request, bool $isMutation): array
    {
        $customerId = $this->responder->resolveCustomerId($request);
        if ($customerId === null || $customerId <= 0) {
            return $this->unauthenticatedResult($request, $isMutation);
        }

        $customer = $this->customerService?->getCustomer($customerId);
        if ($this->customerService !== null && ($customer === null || !$customer->isActive)) {
            return $this->unauthenticatedResult($request, $isMutation);
        }

        return ['customer_id' => $customerId, 'customer' => $customer, 'error_response' => null];
    }

    /**
     * @return array{customer_id: int, customer: ?CmsCustomer, error_response: ResponseInterface}
     */
    private function unauthenticatedResult(ServerRequestInterface $request, bool $isMutation): array
    {
        if ($isMutation || $this->responder->wantsJsonOrFragment($request)) {
            return [
                'customer_id'    => 0,
                'customer'       => null,
                'error_response' => $this->responder->json([
                    'ok'        => false,
                    'error'     => 'Customer authentication required.',
                    'login_url' => '/cms/login',
                ], 401),
            ];
        }

        return [
            'customer_id'    => 0,
            'customer'       => null,
            'error_response' => $this->responder->redirect('/cms/login'),
        ];
    }
}
