<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Core\Security\Sso\Domain\Model\FederatedIdentityClaims;
use App\Core\Security\Sso\Domain\Model\SsoProtocol;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\FederatedIdentityRepositoryInterface;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Security\Sso\Oidc\OidcAuthenticationService;
use App\Core\Security\Sso\Saml\SamlAssertionValidator;
use App\Core\Security\Sso\Saml\SamlAuthnRequestBuilder;
use App\Core\Security\Sso\Saml\SamlMetadataBuilder;
use App\Core\Security\Sso\Saml\SamlSingleLogoutService;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use UnexpectedValueException;

/**
 * High-level application orchestrator for multi-tier OIDC 1.0 and SAML 2.0 ceremonies,
 * account provisioning, adaptive MFA ticket elevation, SP metadata, and Single Logout.
 */
final readonly class SsoAuthenticationOrchestrator
{
    private const string SSO_AUTH_BASE_PATH = '/auth/sso/';
    public function __construct(
        private SsoProviderRepositoryInterface $providerRepository,
        private FederatedIdentityRepositoryInterface $federatedRepository,
        private UserRepositoryInterface $userRepository,
        private OidcAuthenticationService $oidcService,
        private SamlAuthnRequestBuilder $samlRequestBuilder,
        private SamlAssertionValidator $samlValidator,
        private SamlMetadataBuilder $samlMetadataBuilder,
        private SamlSingleLogoutService $samlLogoutService,
        private FederatedIdentityProvisioner $provisioner,
        private SsoMfaPolicyEvaluator $mfaEvaluator,
        private MfaTicketIssuerInterface $mfaTicketIssuer
    ) {
    }

    /**
     * Lists public SSO button descriptors for the active tier (`special_access = 1`).
     *
     * @return list<array{slug: string, protocol: string, display_name: string, icon_class: string}>
     */
    public function listPublicProviders(): array
    {
        $providers = $this->providerRepository->findActiveProviders();

        return array_values(array_map(
            static fn(SsoProviderConfig $p): array => $p->toPublicSummary(),
            $providers
        ));
    }

    /**
     * Initiates an OIDC or SAML 2.0 authorization redirect URL for the requested provider slug.
     *
     * @return array{redirect_url: string, protocol: string, state: string, request_id?: string}
     */
    public function initiateLogin(
        string $slug,
        AppTier $tier,
        string $tierBaseUrl,
        ?string $returnPath = null,
        ?int $stepUpUserId = null,
        ?string $sessionBindingToken = null
    ): array {
        $provider = $this->requireActiveProvider($slug);
        $safeReturn = $this->sanitizeRelativeReturnPath($returnPath);

        if ($provider->protocol === SsoProtocol::Oidc) {
            $callbackUri = rtrim($tierBaseUrl, '/') . self::SSO_AUTH_BASE_PATH . $provider->slug . '/callback';
            $initiated = $this->oidcService->initiateAuthorization(
                $provider,
                $callbackUri,
                $tier->tierId(),
                $safeReturn,
                $stepUpUserId,
                $sessionBindingToken
            );

            return [
                'redirect_url' => $initiated['authorization_url'],
                'protocol'     => SsoProtocol::Oidc->value,
                'state'        => $initiated['state'],
            ];
        }

        $spEntityId = $this->resolveSpEntityId($provider, $tierBaseUrl);
        $acsUrl = rtrim($tierBaseUrl, '/') . self::SSO_AUTH_BASE_PATH . $provider->slug . '/acs';
        $initiated = $this->samlRequestBuilder->initiateAuthnRequest(
            $provider,
            $spEntityId,
            $acsUrl,
            $tier->tierId(),
            $safeReturn,
            $stepUpUserId,
            $sessionBindingToken
        );

        return [
            'redirect_url' => $initiated['redirect_url'],
            'protocol'     => SsoProtocol::Saml2->value,
            'state'        => $initiated['relay_state'],
            'request_id'   => $initiated['request_id'],
        ];
    }

    /**
     * Completes an OIDC callback, provisions/links the user, and evaluates adaptive MFA.
     *
     * @return array<string, mixed>
     */
    public function completeOidcCallback(
        string $slug,
        string $code,
        string $state,
        AppTier $tier,
        string $tierBaseUrl,
        string $ipAddress,
        ?string ...$clientContext
    ): array {
        $userAgent = $clientContext['userAgent'] ?? ($clientContext[0] ?? null);
        $sessionBindingToken = $clientContext['sessionBindingToken'] ?? ($clientContext[1] ?? null);
        $provider = $this->requireActiveProvider($slug);
        $callbackUri = rtrim($tierBaseUrl, '/') . self::SSO_AUTH_BASE_PATH . $provider->slug . '/callback';
        $claims = $this->oidcService->exchangeAndValidateCallback(
            $provider,
            $code,
            $state,
            $callbackUri,
            $tier->tierId(),
            $sessionBindingToken
        );

        return $this->finalizeAuthenticatedClaims($provider, $claims, $tier, $ipAddress, $userAgent);
    }

    /**
     * Completes a SAML 2.0 HTTP-POST ACS assertion, provisions/links the user, and evaluates adaptive MFA.
     *
     * @return array<string, mixed>
     */
    public function completeSamlAcs(
        string $slug,
        string $base64SamlResponse,
        AppTier $tier,
        string $tierBaseUrl,
        string $ipAddress,
        ?string $userAgent = null,
        ?string $sessionBindingToken = null
    ): array {
        $provider = $this->requireActiveProvider($slug);
        $spEntityId = $this->resolveSpEntityId($provider, $tierBaseUrl);
        $acsUrl = rtrim($tierBaseUrl, '/') . self::SSO_AUTH_BASE_PATH . $provider->slug . '/acs';
        $claims = $this->samlValidator->validatePostResponse(
            $provider,
            $base64SamlResponse,
            $spEntityId,
            $acsUrl,
            $tier->tierId(),
            $sessionBindingToken
        );

        return $this->finalizeAuthenticatedClaims($provider, $claims, $tier, $ipAddress, $userAgent);
    }

    /**
     * Generates SAML 2.0 SP `EntityDescriptor` XML metadata for the given provider slug.
     */
    public function generateSamlMetadataXml(string $slug, string $tierBaseUrl): string
    {
        $provider = $this->requireActiveProvider($slug);
        if ($provider->protocol !== SsoProtocol::Saml2) {
            throw new UnexpectedValueException('Metadata XML is only supported for SAML 2.0 providers.');
        }

        $spEntityId = $this->resolveSpEntityId($provider, $tierBaseUrl);
        $acsUrl = rtrim($tierBaseUrl, '/') . self::SSO_AUTH_BASE_PATH . $provider->slug . '/acs';
        $sloUrl = rtrim($tierBaseUrl, '/') . self::SSO_AUTH_BASE_PATH . $provider->slug . '/slo';

        return $this->samlMetadataBuilder->buildSpMetadataXml($provider, $spEntityId, $acsUrl, $sloUrl);
    }

    /**
     * Validates an OIDC Back-Channel Logout JWT and revokes matching user sessions across tiers.
     */
    public function handleOidcBackChannelLogout(string $slug, string $logoutToken): int
    {
        $provider = $this->requireActiveProvider($slug);
        $target = $this->oidcService->validateBackChannelLogoutToken($provider, $logoutToken);
        $userIds = $this->federatedRepository->findUserIdsForLogout(
            $provider->id,
            $target['sub'],
            $target['sid']
        );

        $revoked = 0;
        foreach ($userIds as $userId) {
            $revoked += $this->userRepository->revokeAllUserSessions($userId, true);
        }

        return $revoked;
    }

    /**
     * Validates an IdP SAML 2.0 `LogoutRequest`, revokes linked sessions, and builds a `LogoutResponse` URL.
     *
     * @return array{revoked_sessions: int, redirect_url: string|null}
     */
    public function handleSamlSingleLogout(
        string $slug,
        string $samlRequest,
        ?string $relayState,
        string $tierBaseUrl,
        bool $isRedirectDeflated = false,
        ?string $sigAlg = null,
        ?string ...$redirectSignatureContext
    ): array {
        $signatureB64 = $redirectSignatureContext['signatureB64'] ?? ($redirectSignatureContext[0] ?? null);
        $rawQueryString = $redirectSignatureContext['rawQueryString'] ?? ($redirectSignatureContext[1] ?? null);
        $provider = $this->requireActiveProvider($slug);
        $parsed = $this->samlLogoutService->validateLogoutRequest(
            $provider,
            $samlRequest,
            $isRedirectDeflated,
            $relayState,
            $sigAlg,
            $signatureB64,
            $rawQueryString
        );
        $userIds = $this->federatedRepository->findUserIdsForLogout(
            $provider->id,
            $parsed['name_id'],
            $parsed['session_index']
        );

        $revoked = 0;
        foreach ($userIds as $userId) {
            $revoked += $this->userRepository->revokeAllUserSessions($userId, true);
        }

        $spEntityId = $this->resolveSpEntityId($provider, $tierBaseUrl);
        $redirectUrl = $this->samlLogoutService->buildLogoutResponseRedirectUrl(
            $provider,
            $spEntityId,
            $parsed['request_id'],
            $relayState
        );

        return [
            'revoked_sessions' => $revoked,
            'redirect_url'     => $redirectUrl,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function finalizeAuthenticatedClaims(
        SsoProviderConfig $provider,
        FederatedIdentityClaims $claims,
        AppTier $tier,
        string $ipAddress,
        ?string $userAgent
    ): array {
        $user = $this->provisioner->provisionOrResolveUser($provider, $claims);
        $mfaDecision = $this->mfaEvaluator->evaluate($provider, $claims, $user);
        $authMethod = (strtolower($provider->protocol->value) === 'saml2'
            ? SessionAuthMethod::SsoSaml : SessionAuthMethod::SsoOidc)->value;

        if ($mfaDecision['require_local_mfa']) {
            $ticket = $this->mfaTicketIssuer->generateMfaTicket($user->getId(), $tier->tierId());

            return [
                'status'       => true, 'mfa_required' => true, 'mfa_ticket' => $ticket,
                'mfa_methods'  => $mfaDecision['mfa_methods'], 'auth_method' => $authMethod,
                'audit_tag'    => $mfaDecision['audit_tag'], 'return_path' => $claims->returnPath,
                'step_up_user' => $claims->stepUpUserId, 'user_id' => $user->getId(),
            ];
        }

        $authLogId = $this->logSuccessfulSsoLogin($user, $provider, $tier, $ipAddress, $userAgent, $authMethod);
        $requireEnrollment = (bool) $mfaDecision['require_mfa_enrollment'];

        return [
            'status'                  => true,
            'mfa_required'            => false,
            'mfa_enrollment_required' => $requireEnrollment,
            'audit_tag'               => $mfaDecision['audit_tag'],
            'return_path'             => $claims->returnPath,
            'step_up_user'            => $claims->stepUpUserId,
            'data'                    => [
                'user_id'                 => $user->getId(),
                'username'                => $user->getUsername(),
                'email'                   => $user->getEmail(),
                'is_superuser'            => $user->isSuperuser(),
                'status'                  => $user->getStatus(),
                'special_access'          => $user->getSpecialAccess(),
                'profile_id'              => $user->getProfileId(),
                'locale'                  => $user->getLocale(),
                'auth_log_id'             => $authLogId,
                'auth_method'             => $authMethod,
                'is_mfa_verified'         => $claims->hasIdpMfaAssertion(),
                'mfa_enrollment_required' => $requireEnrollment,
            ],
        ];
    }

    private function logSuccessfulSsoLogin(
        User $user,
        SsoProviderConfig $provider,
        AppTier $tier,
        string $ipAddress,
        ?string $userAgent,
        string $authMethod = SessionAuthMethod::SsoOidc->value,
    ): int {
        $userType = match (true) {
            $tier === AppTier::from('panel')          => 'administrator',
            $tier->hasCapability('company_isolation') => 'customer',
            $tier === AppTier::from('cms')            => 'cms_customer',
            default                                   => 'user',
        };

        return $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId: $user->getId(), status: true, failureReason: AuthFailureReason::SUCCESS->value,
            ipAddress: $ipAddress !== '' ? $ipAddress : '127.0.0.1', userAgent: $userAgent,
            httpProtocol: 'SSO/' . strtoupper($provider->protocol->value), requestId: null,
            loginIdentifier: $user->getEmail(), userType: $userType, actorTierId: $tier->tierId(),
            eventType: 'sso_login', authMethod: $authMethod
        ));
    }

    /** Resolves SHA-256 session password fingerprint for server-side browser SSO sessions without JSON exposure. */
    public function resolveUserPasswordFingerprint(int $userId): ?string
    {
        $hash = $userId > 0 ? ($this->userRepository->findById($userId)?->getPasswordHash() ?? '') : '';

        return $hash !== '' ? hash('sha256', $hash) : null;
    }

    private function requireActiveProvider(string $slug): SsoProviderConfig
    {
        $cleanSlug = strtolower(trim($slug));
        if ($cleanSlug === '') {
            throw new UnexpectedValueException('SSO provider slug cannot be empty.');
        }

        $provider = $this->providerRepository->findActiveBySlug($cleanSlug);
        if ($provider === null || !$provider->isAvailable()) {
            throw new UnexpectedValueException('Requested SSO provider "' . $cleanSlug . '" is not active.');
        }

        return $provider;
    }

    private function resolveSpEntityId(SsoProviderConfig $provider, string $tierBaseUrl): string
    {
        if ($provider->spEntityId !== null && trim($provider->spEntityId) !== '') {
            return trim($provider->spEntityId);
        }

        return rtrim($tierBaseUrl, '/') . self::SSO_AUTH_BASE_PATH . $provider->slug . '/metadata.xml';
    }

    private function sanitizeRelativeReturnPath(?string $returnPath): ?string
    {
        if ($returnPath === null) {
            return null;
        }
        $trimmed = trim($returnPath);

        return $trimmed !== '' && SafeRedirectPathNormalizer::isSafe($trimmed) ? $trimmed : null;
    }
}
