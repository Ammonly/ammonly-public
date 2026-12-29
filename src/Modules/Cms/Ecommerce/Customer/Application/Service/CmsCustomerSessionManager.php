<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csrf\YiiSessionCsrfTokenManager;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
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
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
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
        if ($session !== null) {
            $id = $session->get(self::SESSION_KEY_CUSTOMER_ID);
            if ($id !== null && is_numeric($id) && (int) $id > 0) {
                return (int) $id;
            }
        }

        $attrId = $request->getAttribute(self::SESSION_KEY_CUSTOMER_ID);
        if ($attrId !== null && is_numeric($attrId) && (int) $attrId > 0) {
            return (int) $attrId;
        }

        return null;
    }

    /**
     * Resolves authenticated customer summary array from session for storefront header rendering.
     *
     * @return array<string, mixed>|null
     */
    public function getCustomerSessionData(
        ServerRequestInterface $request,
        ?SessionInterface $session = null
    ): ?array {
        $id = $this->getAuthenticatedCustomerId($request, $session);
        if ($id === null) {
            return null;
        }
        if ($session === null) {
            return ['id' => $id];
        }
        $data = $session->get(self::SESSION_KEY_CUSTOMER_DATA);

        return is_array($data) ? $data : [
            'id'        => $id,
            'email'     => (string) ($session->get(self::SESSION_KEY_CUSTOMER_EMAIL) ?? ''),
            'full_name' => (string) ($session->get(self::SESSION_KEY_CUSTOMER_NAME) ?? ''),
        ];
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
        $session->set(self::SESSION_KEY_CUSTOMER_ID, $customer->id);
        $session->set(self::SESSION_KEY_CUSTOMER_EMAIL, $customer->email);
        $session->set(self::SESSION_KEY_CUSTOMER_NAME, $customer->fullName());
        $session->set(self::SESSION_KEY_TIER_ID, CmsTierContext::tier()->tierId());
        $session->set(self::SESSION_KEY_USER_TYPE, self::USER_TYPE_CUSTOMER);
        $session->set(self::SESSION_KEY_AUTH_METHOD, $authMethod->value);
        $session->set(self::SESSION_KEY_LAST_ACTIVITY, time());
        if ($authLogId !== null && $authLogId > 0) {
            $session->set(self::SESSION_KEY_AUTH_LOG_ID, $authLogId);
        } else {
            $session->remove(self::SESSION_KEY_AUTH_LOG_ID);
        }
        $customerData = [
            'id'           => $customer->id,
            'email'        => $customer->email,
            'first_name'   => $customer->firstName,
            'last_name'    => $customer->lastName,
            'full_name'    => $customer->fullName(),
            'account_type' => $customer->accountType,
            'company_name' => $customer->companyName,
            'is_b2b'       => $customer->isB2b(),
        ];
        if ($customer->profileId !== null && $customer->profileId > 0) {
            $customerData['profile_id'] = $customer->profileId;
        }
        if ($customer->accessId !== null && $customer->accessId > 0) {
            $customerData['access_id'] = $customer->accessId;
        }
        $session->set(self::SESSION_KEY_CUSTOMER_DATA, $customerData);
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
