<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csrf\YiiSessionCsrfTokenManager;
use App\Core\Security\Identity\TierPortalSessionManager;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Portal\Account\Domain\Model\CmsCustomer;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Manages isolated storefront customer authentication sessions.
 *
 * Dedicated strictly to Tier 4 (Shop) customer state, avoiding contamination with Admin/CRM sessions.
 *
 * @package App\Core\Portal\Account\Application\Service
 */
final class CmsCustomerSessionManager
{
    private const string SESSION_KEY_CUSTOMER_ID = 'cms_customer_id';
    private const string SESSION_KEY_CUSTOMER_EMAIL = 'shop_customer_email';
    private const string SESSION_KEY_CUSTOMER_NAME = 'shop_customer_name';
    private const string SESSION_KEY_CUSTOMER_DATA = 'cms_customer';
    private const string SESSION_KEY_TIER_ID = 'auth_tier_id';
    private const string SESSION_KEY_USER_TYPE = 'user_type';
    private const string SESSION_KEY_AUTH_LOG_ID = 'auth_log_id';
    private const string SESSION_KEY_AUTH_METHOD = 'auth_method';
    private const string SESSION_KEY_LAST_ACTIVITY = 'last_activity';
    private const string USER_TYPE_CUSTOMER = 'customer';

    /**
     * @param ?Closure(SessionInterface, int, ?int): void $onLoginCallback
     * @param ?Closure(?int, string, ?int): void          $onLogoutCallback
     */
    public function __construct(
        private readonly ?CmsCustomerAuthAuditService $authAuditService = null,
        private readonly ?\App\Core\Template\Application\Service\TierShellTemplateResolver $shellResolver = null,
        private readonly ?Closure $onLoginCallback = null,
        private readonly ?Closure $onLogoutCallback = null,
    ) {
    }

    /**
     * Resolves authenticated customer ID from PSR-7 request session or attributes.
     */
    public function getAuthenticatedCustomerId(
        ServerRequestInterface $request,
        ?SessionInterface $session = null
    ): ?int {
        return TierPortalSessionManager::resolveActorId($request, $session);
    }

    /**
     * Resolves authenticated actor summary array from session for header and portal rendering on any tier.
     *
     * @return array<string, mixed>|null
     */
    public function getCustomerSessionData(
        ServerRequestInterface $request,
        ?SessionInterface $session = null
    ): ?array {
        return TierPortalSessionManager::resolveActorSessionData($request, $session, null, false);
    }

    /**
     * Registers authenticated customer into storefront session.
     */
    public function login(
        SessionInterface $session,
        CmsCustomer $customer,
        ?int $authLogId = null,
        SessionAuthMethod $authMethod = SessionAuthMethod::PasswordLogin
    ): void {
        if (!$session->isActive()) {
            $session->open();
        }

        $session->regenerateId();
        $session->set(YiiSessionCsrfTokenManager::SESSION_CSRF_KEY, bin2hex(random_bytes(32)));
        $session->set(TierPortalSessionManager::KEY_PORTAL_ACTOR_ID, $customer->id);
        $session->set(self::SESSION_KEY_CUSTOMER_ID, $customer->id);
        $session->set(self::SESSION_KEY_CUSTOMER_EMAIL, $customer->email);
        $session->set(self::SESSION_KEY_CUSTOMER_NAME, $customer->fullName());
        $session->set(self::SESSION_KEY_TIER_ID, ActiveTierContext::tier()->tierId());
        $session->set(self::SESSION_KEY_USER_TYPE, self::USER_TYPE_CUSTOMER);
        $session->set(self::SESSION_KEY_AUTH_METHOD, $authMethod->value);
        $session->set(self::SESSION_KEY_LAST_ACTIVITY, time());
        if ($authLogId !== null && $authLogId > 0) {
            $session->set(self::SESSION_KEY_AUTH_LOG_ID, $authLogId);
        } else {
            $session->remove(self::SESSION_KEY_AUTH_LOG_ID);
        }
        $isVerifiedEmail = $customer->emailVerified && !$customer->isVirtual();
        $isVerifiedB2b = $isVerifiedEmail && $customer->b2bMembershipVerified;
        $customerData = [
            'id'                      => $customer->id,
            'email'                   => $customer->email,
            'first_name'              => $customer->firstName,
            'last_name'               => $customer->lastName,
            'full_name'               => $customer->fullName(),
            'account_type'            => $customer->accountType,
            'company_name'            => $customer->companyName,
            'email_verified'          => $isVerifiedEmail,
            'b2b_membership_verified' => $isVerifiedB2b,
            'is_verified_b2b'         => $isVerifiedB2b,
            'is_b2b'                  => $isVerifiedB2b,
            'has_b2b_claim'           => $customer->isB2b(),
        ];
        if ($customer->profileId !== null && $customer->profileId > 0) {
            $customerData['profile_id'] = $customer->profileId;
        }
        if ($customer->accessId !== null && $customer->accessId > 0) {
            $customerData['access_id'] = $customer->accessId;
        }
        $session->set(TierPortalSessionManager::KEY_PORTAL_ACTOR_DATA, $customerData);
        $session->set(self::SESSION_KEY_CUSTOMER_DATA, $customerData);
    }

    /**
     * Synchronizes post-hydration B2B verification flags from a freshly loaded customer entity into active session.
     */
    public function syncHydratedCustomerSnapshot(?SessionInterface $session, ?CmsCustomer $customer): void
    {
        if ($session === null || !$session->isActive() || $customer === null) {
            return;
        }
        $data = $session->get(self::SESSION_KEY_CUSTOMER_DATA);
        $current = is_array($data) ? $data : [];
        $verifiedEmail = $customer->emailVerified && !$customer->isVirtual();
        $verifiedB2b = $verifiedEmail && $customer->b2bMembershipVerified;
        $unchanged = ($current['is_verified_b2b'] ?? null) === $verifiedB2b
            && ($current['email_verified'] ?? null) === $verifiedEmail;
        if ($unchanged) {
            return;
        }
        $current['id'] = $customer->id;
        $current['email'] = $customer->email;
        $current['email_verified'] = $verifiedEmail;
        $current['b2b_membership_verified'] = $verifiedB2b;
        $current['is_verified_b2b'] = $verifiedB2b;
        $current['is_b2b'] = $verifiedB2b;
        $current['has_b2b_claim'] = $customer->isB2b();
        $session->set(TierPortalSessionManager::KEY_PORTAL_ACTOR_DATA, $current);
        $session->set(self::SESSION_KEY_CUSTOMER_DATA, $current);
    }

    /**
     * Reloads customer from DB when session holds an unverified B2B claim that may have been promoted by hydration.
     */
    public function resolveFreshVisitorCustomer(
        ServerRequestInterface $request,
        ?SessionInterface $session,
        ?CmsCustomerAccountService $accountService,
    ): ?CmsCustomer {
        $id = $this->getAuthenticatedCustomerId($request, $session);
        if ($id === null || $accountService === null) {
            return null;
        }
        $data = $this->getCustomerSessionData($request, $session);
        if (!is_array($data) || empty($data['has_b2b_claim']) || !empty($data['is_verified_b2b'])) {
            return null;
        }
        $customer = $accountService->getCustomer($id);
        $this->syncHydratedCustomerSnapshot($session, $customer);

        return $customer;
    }

    /**
     * Records customer login/registration audit log and opens authenticated customer session.
     */
    public function loginWithAudit(
        SessionInterface $session,
        CmsCustomer $customer,
        ServerRequestInterface $request,
        bool $isRegistration = false,
        SessionAuthMethod $authMethod = SessionAuthMethod::PasswordLogin
    ): ?int {
        $hadChoice = \App\Core\Template\Application\Service\UserLoginTemplateSyncService::hasExplicitLoginChoice(
            $request,
            $session
        );
        $authLogId = $this->authAuditService?->recordLoginSuccess($request, $customer, $isRegistration, $authMethod);
        $this->login($session, $customer, $authLogId, $authMethod);
        if ($this->onLoginCallback !== null) {
            ($this->onLoginCallback)($session, $customer->id, $authLogId);
        }
        \App\Core\Template\Application\Service\UserLoginTemplateSyncService::synchronizeOnLogin(
            $this->shellResolver,
            $customer->id,
            $request,
            $session,
            $hadChoice
        );

        return $authLogId;
    }

    /**
     * Alias for login() to support both naming conventions.
     */
    public function loginCustomer(
        SessionInterface $session,
        CmsCustomer $customer,
        ?int $authLogId = null,
        SessionAuthMethod $authMethod = SessionAuthMethod::PasswordLogin
    ): void {
        $this->login($session, $customer, $authLogId, $authMethod);
    }

    /**
     * Terminates storefront customer session.
     */
    public function logout(SessionInterface $session, ?ServerRequestInterface $request = null): void
    {
        $rawId = $session->get(self::SESSION_KEY_CUSTOMER_ID);
        $customerId = ($rawId !== null && is_numeric($rawId) && (int) $rawId > 0) ? (int) $rawId : null;
        if ($this->onLogoutCallback !== null) {
            $rawSessionId = $session->isActive() ? (string) ($session->getId() ?? '') : '';
            $rawAuthLog = $session->get(self::SESSION_KEY_AUTH_LOG_ID);
            $authLogId = (is_numeric($rawAuthLog) && (int) $rawAuthLog > 0) ? (int) $rawAuthLog : null;
            ($this->onLogoutCallback)($customerId, $rawSessionId, $authLogId);
        }
        if ($customerId !== null && $this->authAuditService !== null) {
            $rawEmail = $session->get(self::SESSION_KEY_CUSTOMER_EMAIL);
            $resolvedMethod = SessionAuthMethod::normalize($session->get(self::SESSION_KEY_AUTH_METHOD), true);
            $this->authAuditService->recordLogout(
                $request,
                $customerId,
                is_string($rawEmail) ? $rawEmail : null,
                $resolvedMethod
            );
        }

        $session->remove(TierPortalSessionManager::KEY_PORTAL_ACTOR_ID);
        $session->remove(TierPortalSessionManager::KEY_PORTAL_ACTOR_DATA);
        $session->remove(self::SESSION_KEY_CUSTOMER_ID);
        $session->remove(self::SESSION_KEY_CUSTOMER_EMAIL);
        $session->remove(self::SESSION_KEY_CUSTOMER_NAME);
        $session->remove(self::SESSION_KEY_CUSTOMER_DATA);
        $session->remove(self::SESSION_KEY_TIER_ID);
        $session->remove(self::SESSION_KEY_USER_TYPE);
        $session->remove(self::SESSION_KEY_AUTH_LOG_ID);
        $session->remove(self::SESSION_KEY_AUTH_METHOD);
        $session->remove(self::SESSION_KEY_LAST_ACTIVITY);
        $session->remove(YiiSessionCsrfTokenManager::SESSION_CSRF_KEY);
        if ($session->isActive()) {
            $session->destroy();
        }
    }

    public function verifyCustomerMfaFactor(
        ?UserMfaDeviceServiceInterface $mfaService,
        int $customerId,
        string $code
    ): ?SessionAuthMethod {
        if ($mfaService instanceof UserMfaDeviceService) {
            return $mfaService->verifyUserMfaFactor($customerId, $code);
        }
        if ($mfaService === null || !$mfaService->verifyUserMfa($customerId, $code)) {
            return null;
        }

        return preg_match('/^\d{6,8}$/', trim($code)) === 1
            ? SessionAuthMethod::PasswordLogin
            : SessionAuthMethod::RecoveryCode;
    }

    public function consumePendingMfaAuthMethod(
        ?SessionInterface $session,
        SessionAuthMethod $factor
    ): SessionAuthMethod {
        $rawPending = $session?->get('mfa_pending_auth_method');
        $pending = is_string($rawPending) ? SessionAuthMethod::tryFrom(trim($rawPending)) : null;
        $session?->remove('mfa_pending_auth_method');

        return $factor === SessionAuthMethod::RecoveryCode
            ? SessionAuthMethod::RecoveryCode
            : ($pending ?? SessionAuthMethod::PasswordLogin);
    }
}
