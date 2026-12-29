<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserAuthAttemptLogger;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Records storefront customer authentication lifecycle events into `s_logs_user_auth_records`.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsCustomerAuthAuditService
{
    public const string USER_TYPE_CUSTOMER = 'customer';
    public const int REASON_INVALID_CREDENTIALS = 1;
    public const int REASON_INVALID_MFA = 3;
    public const int REASON_ACCOUNT_LOCKED = 4;
    public const int REASON_LOGIN_SUCCESS = 9;
    public const int REASON_REGISTERED_LOGIN = 10;
    public const int REASON_LOGOUT = 11;
    private const string DEFAULT_PROTOCOL = 'HTTP/1.1';

    public function __construct(
        private SqlUserAuthAttemptLogger $authLogger,
    ) {
    }

    /**
     * Records a successful customer login or registration+login and returns its log ID.
     */
    public function recordLoginSuccess(
        ServerRequestInterface $request,
        CmsCustomer $customer,
        bool $isRegistration = false,
        SessionAuthMethod $authMethod = SessionAuthMethod::PasswordLogin
    ): ?int {
        $reason = $isRegistration ? self::REASON_REGISTERED_LOGIN : self::REASON_LOGIN_SUCCESS;
        $eventType = $isRegistration ? 'register_login' : 'login';
        $id = $this->authLogger->logAuthAttempt(new AuthAttemptLog(
            userId: $customer->id,
            status: true,
            failureReason: $reason,
            ipAddress: ClientIpResolver::fromEnvironment()->resolve($request),
            userAgent: $this->extractHeaderOrNull($request, 'User-Agent'),
            httpProtocol: $this->extractProtocol($request),
            requestId: $this->extractHeaderOrNull($request, 'X-Request-Id'),
            loginIdentifier: $this->normalizeIdentifier($customer->email),
            userType: self::USER_TYPE_CUSTOMER,
            actorTierId: CmsTierContext::tier()->tierId(),
            eventType: $eventType,
            authMethod: $authMethod->value,
            acceptLanguage: $this->extractHeaderOrNull($request, 'Accept-Language'),
        ));

        return $id > 0 ? $id : null;
    }

    /**
     * Records a customer logout event in `s_logs_user_auth_records`.
     */
    public function recordLogout(
        ?ServerRequestInterface $request,
        int $customerId,
        ?string $email = null,
        SessionAuthMethod $authMethod = SessionAuthMethod::PasswordLogin
    ): ?int {
        $ipAddress = $request !== null ? ClientIpResolver::fromEnvironment()->resolve($request) : '0.0.0.0';
        $id = $this->authLogger->logAuthAttempt(new AuthAttemptLog(
            userId: $customerId,
            status: true,
            failureReason: self::REASON_LOGOUT,
            ipAddress: $ipAddress,
            userAgent: $request !== null ? $this->extractHeaderOrNull($request, 'User-Agent') : null,
            httpProtocol: $request !== null ? $this->extractProtocol($request) : self::DEFAULT_PROTOCOL,
            requestId: $request !== null ? $this->extractHeaderOrNull($request, 'X-Request-Id') : null,
            loginIdentifier: $email !== null ? $this->normalizeIdentifier($email) : null,
            userType: self::USER_TYPE_CUSTOMER,
            actorTierId: CmsTierContext::tier()->tierId(),
            eventType: 'logout',
            authMethod: $authMethod->value,
            acceptLanguage: $request !== null ? $this->extractHeaderOrNull($request, 'Accept-Language') : null,
        ));

        return $id > 0 ? $id : null;
    }

    /**
     * Records a failed login, MFA, or lockout event in `s_logs_user_auth_records`.
     */
    public function recordFailure(
        string $identifier,
        string $ipAddress,
        ?string $userAgent,
        ?int $userId,
        int $failureReason = self::REASON_INVALID_CREDENTIALS
    ): int {
        return $this->authLogger->logAuthAttempt(new AuthAttemptLog(
            userId: $userId,
            status: false,
            failureReason: $failureReason,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            httpProtocol: self::DEFAULT_PROTOCOL,
            requestId: null,
            loginIdentifier: $this->normalizeIdentifier($identifier),
            userType: self::USER_TYPE_CUSTOMER,
            actorTierId: CmsTierContext::tier()->tierId(),
        ));
    }

    private function normalizeIdentifier(string $identifier): ?string
    {
        $clean = mb_strtolower(trim($identifier));

        return $clean !== '' ? mb_substr($clean, 0, 128) : null;
    }

    private function extractHeaderOrNull(ServerRequestInterface $request, string $headerName): ?string
    {
        $value = trim($request->getHeaderLine($headerName));

        return $value !== '' ? $value : null;
    }

    private function extractProtocol(ServerRequestInterface $request): string
    {
        $version = trim($request->getProtocolVersion());

        return $version !== '' ? 'HTTP/' . $version : self::DEFAULT_PROTOCOL;
    }
}
