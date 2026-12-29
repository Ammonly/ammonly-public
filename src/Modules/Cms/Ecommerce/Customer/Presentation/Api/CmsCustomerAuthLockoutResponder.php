<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountLockout;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Evaluates pre-auth account/IP lockouts and failed password/MFA attempts for `CmsCustomerAuthApiController`.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Presentation\Api
 */
final readonly class CmsCustomerAuthLockoutResponder
{
    use ApiResponseTrait;

    /**
     * @param Closure(string, string, ?string, ?int, int): void|null $failedAttemptRecorder
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?AccountLockoutManager $lockoutManager = null,
        private ?Closure $failedAttemptRecorder = null
    ) {
    }

    public function checkPreAuthLockout(
        string $normalizedEmail,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownCustomerId = null
    ): ?ResponseInterface {
        unset($userAgent);
        if ($this->lockoutManager === null) {
            return null;
        }
        if ($this->lockoutManager->isIpBlocked($ipAddress)) {
            return $this->jsonError(
                $this->responseFactory,
                'Too many failed login attempts from your IP address. Please try again later.',
                423
            );
        }
        $activeLockout = $this->lockoutManager->checkActiveLockout($normalizedEmail, $knownCustomerId);

        return $activeLockout !== null ? $this->buildLockedResponse($activeLockout) : null;
    }

    public function handleFailedPasswordAttempt(
        string $normalizedEmail,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownCustomerId = null
    ): ResponseInterface {
        if ($this->failedAttemptRecorder !== null) {
            ($this->failedAttemptRecorder)($normalizedEmail, $ipAddress, $userAgent, $knownCustomerId, 1);
        }
        $lockout = $this->lockoutManager?->recordFailedAttemptAndEvaluate(
            $normalizedEmail,
            $ipAddress,
            $userAgent,
            $knownCustomerId
        );
        if ($lockout !== null) {
            return $this->buildLockedResponse($lockout);
        }

        return $this->jsonError($this->responseFactory, 'Invalid email address or password.', 401);
    }

    public function handleFailedMfaAttempt(
        ServerRequestInterface $request,
        int $customerId,
        ?MfaTicketIssuerInterface $mfaTicketIssuer = null,
        string $mfaTicket = ''
    ): ResponseInterface {
        $ipAddress = ClientIpResolver::fromEnvironment()->resolve($request);
        $ua = trim($request->getHeaderLine('User-Agent'));
        $userAgent = $ua !== '' ? $ua : null;
        $identifier = (string) $customerId;

        if ($this->failedAttemptRecorder !== null) {
            ($this->failedAttemptRecorder)($identifier, $ipAddress, $userAgent, $customerId, 3);
        }
        $lockout = $this->lockoutManager?->recordFailedMfaAttemptAndEvaluate(
            $identifier,
            $ipAddress,
            $userAgent,
            $customerId
        );
        if ($lockout !== null) {
            if ($mfaTicket !== '') {
                $mfaTicketIssuer?->consumeMfaTicket($mfaTicket);
            }
            return $this->buildLockedResponse($lockout);
        }

        return $this->jsonError($this->responseFactory, 'Invalid MFA verification code.', 401);
    }

    public function buildLockedResponse(AccountLockout $lockout): ResponseInterface
    {
        $remaining = max(0, $lockout->getRemainingSeconds());
        $response = $this->jsonError(
            $this->responseFactory,
            'Account is temporarily locked due to failed login attempts. Please try again later.',
            423
        );

        return $remaining > 0
            ? $response->withHeader('Retry-After', (string) $remaining)
            : $response;
    }
}
