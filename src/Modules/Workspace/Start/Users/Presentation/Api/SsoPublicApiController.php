<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Application\SsoAuthenticationOrchestrator;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Workspace\Start\Users\Application\DTO\SamlSloRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\SsoInitiateRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\SsoLogoutTokenRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\SsoOidcExchangeRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\SsoSamlAcsRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Public REST API v1 controller for SSO provider discovery, OIDC/SAML ceremonies,
 * SP XML metadata, OIDC Back-Channel Logout, and SAML Single Logout (`/api/v1/auth/sso/*`).
 */
final readonly class SsoPublicApiController
{
    use ApiResponseTrait;

    private const string SESSION_SSO_BINDING_KEY = 'sso_session_binding';
    private const string ERR_IP_BLOCKED =
        'Too many failed login attempts from this IP address. Please try again later.';
    private const string ERR_SSO_GENERIC = 'SSO authentication failed.';

    /** @var array<int, string> Static allowlisted public error messages keyed by HTTP status. */
    private const array SAFE_STATUS_MESSAGES = [
        400 => 'Invalid SSO request.',
        401 => self::ERR_SSO_GENERIC,
        404 => 'SSO provider not found.',
    ];

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private SsoAuthenticationOrchestrator $orchestrator,
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private AuthUserContextResolver $contextResolver = new AuthUserContextResolver(),
        private ?AccountLockoutManager $lockoutManager = null
    ) {
    }

    public function listProviders(): ResponseInterface
    {
        return $this->jsonSuccess($this->responseFactory, [
            'providers' => $this->orchestrator->listPublicProviders(),
        ]);
    }

    public function initiate(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $ip = $this->contextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            return $this->jsonError($this->responseFactory, self::ERR_IP_BLOCKED, 429);
        }

        $val = $this->validationService->validateRequest($request, SsoInitiateRequestDto::class);
        if (!$val->isValid) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid request.', 400);
        }

        /** @var SsoInitiateRequestDto $dto */
        $dto = $val->dto;

        return $this->executeInitiation($request, $slug, $dto);
    }

    public function exchangeOidc(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $ip = $this->contextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            return $this->jsonError($this->responseFactory, self::ERR_IP_BLOCKED, 429);
        }

        $val = $this->validationService->validateRequest($request, SsoOidcExchangeRequestDto::class);
        if (!$val->isValid) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid OIDC callback.', 400);
        }

        /** @var SsoOidcExchangeRequestDto $dto */
        $dto = $val->dto;

        return $this->executeOidcExchange($request, $slug, $dto, $ip);
    }

    public function consumeSamlAcs(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $ip = $this->contextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            return $this->jsonError($this->responseFactory, self::ERR_IP_BLOCKED, 429);
        }

        $val = $this->validationService->validateRequest($request, SsoSamlAcsRequestDto::class);
        if (!$val->isValid) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid SAML ACS payload.', 400);
        }

        /** @var SsoSamlAcsRequestDto $dto */
        $dto = $val->dto;

        return $this->executeSamlAcs($request, $slug, $dto, $ip);
    }

    public function metadataXml(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $tier = $this->contextResolver->resolveTier($request);
        $tierUrl = $this->resolveTierBaseUrl($tier, $request);

        try {
            $xml = $this->orchestrator->generateSamlMetadataXml($slug, $tierUrl);
            $res = $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', 'application/samlmetadata+xml; charset=utf-8');
            $res->getBody()->write($xml);

            return $res;
        } catch (Exception $e) {
            return $this->handleSsoException($e, 404);
        }
    }

    public function backChannelLogout(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, SsoLogoutTokenRequestDto::class);
        if (!$val->isValid) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Missing logout_token.', 400);
        }

        /** @var SsoLogoutTokenRequestDto $dto */
        $dto = $val->dto;
        try {
            $revoked = $this->orchestrator->handleOidcBackChannelLogout($slug, $dto->logoutToken);

            return $this->jsonSuccess($this->responseFactory, ['revoked_sessions' => $revoked])
                ->withHeader('Cache-Control', 'no-store');
        } catch (Exception $e) {
            return $this->handleSsoException($e, 400);
        }
    }

    public function singleLogout(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, SamlSloRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof SamlSloRequestDto) {
            return $this->jsonError(
                $this->responseFactory,
                $val->getFirstError() ?? 'Missing SAMLRequest logout payload.',
                422
            );
        }

        $dto = $val->dto;
        $isRedirect = strtoupper($request->getMethod()) === 'GET';
        $tier = $this->contextResolver->resolveTier($request);
        $tierUrl = $this->resolveTierBaseUrl($tier, $request);

        try {
            $result = $this->orchestrator->handleSamlSingleLogout(
                $slug,
                $dto->samlRequest,
                $dto->relayState !== '' ? $dto->relayState : null,
                $tierUrl,
                $isRedirect,
                $dto->sigAlg !== '' ? $dto->sigAlg : null,
                $dto->signature !== '' ? $dto->signature : null,
                $request->getUri()->getQuery()
            );

            return $this->jsonSuccess($this->responseFactory, $result);
        } catch (Exception $e) {
            return $this->handleSsoException($e, 400);
        }
    }

    private function executeInitiation(
        ServerRequestInterface $request,
        string $slug,
        SsoInitiateRequestDto $dto
    ): ResponseInterface {
        $tier = $this->contextResolver->resolveTier($request);
        $tierUrl = $this->resolveTierBaseUrl($tier, $request);
        $stepUpUserId = $dto->stepUp ? $this->resolveAuthenticatedSessionUserId() : null;
        $sessionBinding = $this->ensureSessionBindingToken();

        try {
            $result = $this->orchestrator->initiateLogin(
                $slug,
                $tier,
                $tierUrl,
                $dto->returnPath !== '' ? $dto->returnPath : null,
                $stepUpUserId,
                $sessionBinding
            );

            return $this->jsonSuccess($this->responseFactory, $result);
        } catch (Exception $e) {
            return $this->handleSsoException($e, 400);
        }
    }

    private function executeOidcExchange(
        ServerRequestInterface $request,
        string $slug,
        SsoOidcExchangeRequestDto $dto,
        string $ip
    ): ResponseInterface {
        $tier = $this->contextResolver->resolveTier($request);
        $tierUrl = $this->resolveTierBaseUrl($tier, $request);
        $ua = $request->getHeaderLine('User-Agent') ?: null;

        try {
            $result = $this->orchestrator->completeOidcCallback(
                $slug,
                $dto->code,
                $dto->state,
                $tier,
                $tierUrl,
                $ip,
                $ua,
                $this->readSessionBindingToken()
            );
            $lockedResponse = $this->checkActiveLockoutForSsoResult($result);

            return $lockedResponse
                ?? $this->jsonSuccess($this->responseFactory, $this->enrichEnrollmentResult($result, $tier, $request));
        } catch (Exception $e) {
            $this->lockoutManager?->recordFailedAttemptAndEvaluate('sso:' . $slug, $ip, $ua, null);

            return $this->handleSsoException($e, 401);
        }
    }

    private function executeSamlAcs(
        ServerRequestInterface $request,
        string $slug,
        SsoSamlAcsRequestDto $dto,
        string $ip
    ): ResponseInterface {
        $tier = $this->contextResolver->resolveTier($request);
        $tierUrl = $this->resolveTierBaseUrl($tier, $request);
        $ua = $request->getHeaderLine('User-Agent') ?: null;

        try {
            $result = $this->orchestrator->completeSamlAcs(
                $slug,
                $dto->samlResponse,
                $tier,
                $tierUrl,
                $ip,
                $ua,
                $this->readSessionBindingToken()
            );
            $lockedResponse = $this->checkActiveLockoutForSsoResult($result);

            return $lockedResponse
                ?? $this->jsonSuccess($this->responseFactory, $this->enrichEnrollmentResult($result, $tier, $request));
        } catch (Exception $e) {
            $this->lockoutManager?->recordFailedAttemptAndEvaluate('sso:' . $slug, $ip, $ua, null);

            return $this->handleSsoException($e, 401);
        }
    }

    /** @param array<string, mixed> $result */
    private function checkActiveLockoutForSsoResult(array $result): ?ResponseInterface
    {
        $userData = is_array($result['data'] ?? null) ? $result['data'] : [];
        $resolvedUserId = (int) ($userData['user_id'] ?? $result['user_id'] ?? 0);
        if ($this->lockoutManager === null || $resolvedUserId <= 0) {
            return null;
        }
        $identifier = (string) ($userData['email'] ?? $userData['username'] ?? ('user:' . $resolvedUserId));
        $active = $this->lockoutManager->checkActiveLockout($identifier, $resolvedUserId);
        if ($active === null) {
            return null;
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => false, 'success' => false, 'locked' => true,
            'remaining_seconds' => $active->getRemainingSeconds(),
            'locked_until' => $active->getLockedUntil()?->format(DATE_ATOM),
            'allow_self_unlock' => $this->lockoutManager->isSelfUnlockAllowed(),
            'reset_password_url' => '/forgot-password',
            'message' => 'Account is temporarily locked due to multiple failed login attempts.',
        ], 423);
    }

    private function handleSsoException(Exception $e, int $status): ResponseInterface
    {
        error_log('[SsoPublicApiController] SSO error: ' . $e->getMessage());
        $safeMessage = self::SAFE_STATUS_MESSAGES[$status] ?? self::ERR_SSO_GENERIC;

        return $this->jsonError($this->responseFactory, $safeMessage, $status);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function enrichEnrollmentResult(array $result, AppTier $tier, ServerRequestInterface $request): array
    {
        if (!empty($result['mfa_required'])) {
            $pendingMethod = (SessionAuthMethod::tryFrom((string) ($result['auth_method'] ?? ''))
                ?? SessionAuthMethod::SsoOidc)->value;
            $this->session?->set('mfa_pending_auth_method', $pendingMethod);
        }
        if (!empty($result['mfa_enrollment_required'])) {
            $this->session?->set('mfa_enrollment_required', true);
            $base = rtrim($tier->baseUri($request->getUri()->getHost()), '/');
            $result['mfa_enrollment_url'] = $tier->hasCapability('cms')
                ? ($base . '/account/security?mfa_setup=1')
                : ($base . '/profile?mfa_setup=1');
        }

        return $result;
    }

    private function ensureSessionBindingToken(): ?string
    {
        if ($this->session === null) {
            return null;
        }
        $existing = $this->session->get(self::SESSION_SSO_BINDING_KEY);
        if (is_string($existing) && strlen($existing) >= 32) {
            return $existing;
        }
        $token = bin2hex(random_bytes(32));
        $this->session->set(self::SESSION_SSO_BINDING_KEY, $token);

        return $token;
    }

    private function readSessionBindingToken(): ?string
    {
        if ($this->session === null) {
            return null;
        }
        $existing = $this->session->get(self::SESSION_SSO_BINDING_KEY);

        return is_string($existing) ? $existing : '';
    }

    private function resolveTierBaseUrl(AppTier $tier, ServerRequestInterface $request): string
    {
        return AppUrlResolver::resolveTierUrl($tier, $request) ?? ('/' . $tier->folderName());
    }

    private function resolveAuthenticatedSessionUserId(): ?int
    {
        if ($this->session === null) {
            return null;
        }
        $uid = (int) ($this->session->get('user_id') ?? 0);

        return $uid > 0 ? $uid : null;
    }
}
