<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Oidc;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\FederatedIdentityClaims;
use App\Core\Security\Sso\Domain\Model\SsoProtocol;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use App\Shared\Http\SafeUriParser;
use RuntimeException;
use UnexpectedValueException;

/**
 * Orchestrates OpenID Connect 1.0 Authorization Code + PKCE (`S256`) flows, ID Token validation,
 * UserInfo claim enrichment, RP-Initiated Logout, and OIDC Back-Channel Logout 1.0 verification.
 */
final readonly class OidcAuthenticationService
{
    private const int STATE_TTL_SECONDS = 300;

    public function __construct(
        private OidcDiscoveryService $discoveryService,
        private JwtSignatureVerifier $jwtVerifier,
        private OidcClaimsValidator $claimsValidator,
        private SsoAuthStateRepositoryInterface $stateRepository,
        private SsrfProtectionClientInterface $httpClient
    ) {
    }

    /**
     * Initiates an OIDC Authorization Code + PKCE (`S256`) ceremony and stores atomic state/nonce.
     *
     * @return array{authorization_url: string, state: string}
     */
    public function initiateAuthorization(
        SsoProviderConfig $provider,
        string $redirectUri,
        int $tierId,
        ?string $returnPath = null,
        ?int $stepUpUserId = null,
        ?string $sessionBindingToken = null
    ): array {
        $this->assertOidcProvider($provider);
        $endpoints = $this->discoveryService->discoverEndpoints($provider);

        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $pkceVerifier = JwtSignatureVerifier::base64UrlEncode(random_bytes(48));
        $codeChallenge = JwtSignatureVerifier::base64UrlEncode(hash('sha256', $pkceVerifier, true));

        $metadata = ['redirect_uri' => $redirectUri];
        if ($sessionBindingToken !== null && $sessionBindingToken !== '') {
            $metadata['session_binding_hash'] = hash('sha256', $sessionBindingToken);
        }

        $this->stateRepository->storeState(
            $state,
            SsoAuthStateRepositoryInterface::TYPE_OIDC_AUTH,
            $tierId,
            self::STATE_TTL_SECONDS,
            $provider->id,
            [
                'raw_nonce'       => $nonce,
                'pkce_verifier'   => $pkceVerifier,
                'return_path'     => $returnPath,
                'step_up_user_id' => $stepUpUserId,
                'metadata'        => $metadata,
            ]
        );

        $scopes = array_values(array_unique(array_merge(['openid'], $provider->scopes)));
        $params = [
            'response_type'         => 'code',
            'client_id'             => (string) $provider->clientId,
            'redirect_uri'          => $redirectUri,
            'scope'                 => implode(' ', $scopes),
            'state'                 => $state,
            'nonce'                 => $nonce,
            'code_challenge'        => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];
        if ($stepUpUserId !== null) {
            $params['prompt'] = 'login';
            $params['max_age'] = '0';
        }

        $sep = str_contains($endpoints['authorization_endpoint'], '?') ? '&' : '?';

        return [
            'authorization_url' => $endpoints['authorization_endpoint'] . $sep . http_build_query($params),
            'state'             => $state,
        ];
    }

    /**
     * Exchanges the authorization code + PKCE verifier and cryptographically validates the OIDC ID Token.
     */
    public function exchangeAndValidateCallback(
        SsoProviderConfig $provider,
        string $code,
        string $state,
        string $redirectUri,
        int $tierId,
        ?string $sessionBindingToken = null
    ): FederatedIdentityClaims {
        $this->assertOidcProvider($provider);
        if (trim($code) === '' || trim($state) === '') {
            throw new UnexpectedValueException('OIDC authorization code and state are required.');
        }

        $stored = $this->stateRepository->consumeState(
            $state,
            SsoAuthStateRepositoryInterface::TYPE_OIDC_AUTH,
            $tierId
        );
        if ($stored === null || $stored['provider_id'] !== $provider->id) {
            throw new UnexpectedValueException('Invalid, expired, or replayed OIDC state parameter.');
        }

        $expectedRedirect = isset($stored['metadata']['redirect_uri']) && is_string($stored['metadata']['redirect_uri'])
            ? $stored['metadata']['redirect_uri']
            : '';
        if ($expectedRedirect === '' || !hash_equals($expectedRedirect, $redirectUri)) {
            throw new UnexpectedValueException('OIDC callback redirect_uri mismatch against initiated ceremony.');
        }

        $this->assertSessionBinding($stored['metadata'], $sessionBindingToken);

        $endpoints = $this->discoveryService->discoverEndpoints($provider);
        $tokenPayload = $this->exchangeCodeForTokens(
            $provider,
            $endpoints['token_endpoint'],
            $code,
            $redirectUri,
            (string) ($stored['pkce_verifier'] ?? '')
        );

        $idToken = isset($tokenPayload['id_token']) && is_string($tokenPayload['id_token'])
            ? $tokenPayload['id_token']
            : '';
        if ($idToken === '') {
            throw new UnexpectedValueException('OIDC token endpoint did not return an id_token.');
        }

        $verified = $this->verifyJwtWithRotationRetry($provider, $idToken);
        $claims = $verified['claims'];
        $this->claimsValidator->validateIdTokenClaims(
            $claims,
            $endpoints['issuer'],
            (string) $provider->clientId,
            (string) ($stored['nonce_hash'] ?? ''),
            $stored['step_up_user_id']
        );

        $accessToken = isset($tokenPayload['access_token']) && is_string($tokenPayload['access_token'])
            ? $tokenPayload['access_token']
            : null;
        $mergedClaims = $this->enrichWithUserInfoIfNeeded($endpoints['userinfo_endpoint'], $accessToken, $claims);

        return $this->claimsValidator->mapToFederatedClaims(
            $provider,
            $mergedClaims,
            $stored['return_path'],
            $stored['step_up_user_id']
        );
    }

    /**
     * Builds an OIDC RP-Initiated Logout redirect URL when `end_session_endpoint` is available.
     */
    public function buildRpInitiatedLogoutUrl(
        SsoProviderConfig $provider,
        string $postLogoutRedirectUri,
        ?string $idTokenHint = null
    ): ?string {
        $endSessionUrl = $provider->endSessionEndpoint;
        if ($endSessionUrl === null || trim($endSessionUrl) === '') {
            try {
                $endSessionUrl = $this->discoveryService->discoverEndpoints($provider)['end_session_endpoint'];
            } catch (RuntimeException $e) {
                error_log('[OidcAuthenticationService] Logout discovery skipped: ' . $e->getMessage());
                return null;
            }
        }
        if ($endSessionUrl === null || trim($endSessionUrl) === '') {
            return null;
        }
        $cleanLogoutUrl = $this->assertHttpsLogoutUrl($endSessionUrl);

        $params = ['post_logout_redirect_uri' => $postLogoutRedirectUri];
        if ($provider->clientId !== null && $provider->clientId !== '') {
            $params['client_id'] = $provider->clientId;
        }
        if ($idTokenHint !== null && $idTokenHint !== '') {
            $params['id_token_hint'] = $idTokenHint;
        }

        $sep = str_contains($cleanLogoutUrl, '?') ? '&' : '?';

        return $cleanLogoutUrl . $sep . http_build_query($params);
    }

    private function assertHttpsLogoutUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        $parsed = SafeUriParser::parse($trimmed);
        if (
            $parsed === null
            || $parsed->scheme !== 'https'
            || $parsed->host === null
            || $parsed->hasCredentials()
        ) {
            throw new UnexpectedValueException('OIDC end_session_endpoint must use a valid https:// URL.');
        }

        return $trimmed;
    }

    /**
     * Validates an OIDC Back-Channel Logout 1.0 `logout_token` JWT and returns `sub`/`sid`.
     *
     * @return array{sub: string|null, sid: string|null}
     */
    public function validateBackChannelLogoutToken(SsoProviderConfig $provider, string $logoutToken): array
    {
        $this->assertOidcProvider($provider);
        $endpoints = $this->discoveryService->discoverEndpoints($provider);
        $verified = $this->verifyJwtWithRotationRetry($provider, $logoutToken);

        return $this->claimsValidator->validateLogoutTokenClaims(
            $verified['claims'],
            $endpoints['issuer'],
            (string) $provider->clientId
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function exchangeCodeForTokens(
        SsoProviderConfig $provider,
        string $tokenEndpoint,
        string $code,
        string $redirectUri,
        string $pkceVerifier
    ): array {
        if ($pkceVerifier === '') {
            throw new UnexpectedValueException('Missing stored PKCE code_verifier for OIDC state.');
        }

        $form = [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'client_id'     => (string) $provider->clientId,
            'code_verifier' => $pkceVerifier,
        ];
        if ($provider->clientSecret !== null && $provider->clientSecret !== '') {
            $form['client_secret'] = $provider->clientSecret;
        }

        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept'       => 'application/json',
        ];
        $response = $this->httpClient->post($tokenEndpoint, $headers, http_build_query($form), 8);
        if ($response['status'] !== 200 || trim($response['body']) === '') {
            throw new UnexpectedValueException(
                'OIDC token exchange failed with HTTP status ' . $response['status'] . '.'
            );
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new UnexpectedValueException('OIDC token endpoint returned malformed JSON.');
        }

        return $decoded;
    }

    /**
     * @return array{header: array<string, mixed>, claims: array<string, mixed>}
     */
    private function verifyJwtWithRotationRetry(SsoProviderConfig $provider, string $jwt): array
    {
        $jwks = $this->discoveryService->resolveJwks($provider, false);
        try {
            return $this->jwtVerifier->verify($jwt, $jwks);
        } catch (UnknownJwkKeyIdException) {
            $refreshedJwks = $this->discoveryService->resolveJwks($provider, true);
            return $this->jwtVerifier->verify($jwt, $refreshedJwks);
        }
    }

    /**
     * @param array<string, mixed> $idTokenClaims
     * @return array<string, mixed>
     */
    private function enrichWithUserInfoIfNeeded(
        ?string $userinfoEndpoint,
        ?string $accessToken,
        array $idTokenClaims
    ): array {
        $hasEmail = is_string($idTokenClaims['email'] ?? null) && $idTokenClaims['email'] !== '';
        if ($userinfoEndpoint === null || $userinfoEndpoint === ''
            || $accessToken === null || $accessToken === '' || $hasEmail) {
            return $idTokenClaims;
        }

        $headers = ['Authorization' => 'Bearer ' . $accessToken, 'Accept' => 'application/json'];
        $response = $this->httpClient->get($userinfoEndpoint, $headers, 5);
        $userInfo = ($response['status'] === 200 && trim($response['body']) !== '')
            ? json_decode($response['body'], true)
            : null;
        if (!is_array($userInfo)) {
            return $idTokenClaims;
        }

        $uiSub = is_string($userInfo['sub'] ?? null) ? $userInfo['sub'] : '';
        if ($uiSub === '' || !hash_equals((string) $idTokenClaims['sub'], $uiSub)) {
            throw new UnexpectedValueException('OIDC UserInfo sub claim mismatch against ID Token sub.');
        }

        return array_merge($userInfo, $idTokenClaims);
    }

    private function assertOidcProvider(SsoProviderConfig $provider): void
    {
        if ($provider->protocol !== SsoProtocol::Oidc) {
            throw new UnexpectedValueException('Provider "' . $provider->slug . '" is not configured for OIDC.');
        }
        if ($provider->clientId === null || trim($provider->clientId) === '') {
            throw new UnexpectedValueException('OIDC provider "' . $provider->slug . '" is missing client_id.');
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function assertSessionBinding(array $metadata, ?string $sessionBindingToken): void
    {
        $storedHash = isset($metadata['session_binding_hash']) && is_string($metadata['session_binding_hash'])
            ? $metadata['session_binding_hash']
            : '';
        if ($storedHash === '' && $sessionBindingToken === null) {
            return;
        }
        if (
            $storedHash === ''
            || $sessionBindingToken === null
            || $sessionBindingToken === ''
            || !hash_equals($storedHash, hash('sha256', $sessionBindingToken))
        ) {
            throw new UnexpectedValueException('OIDC state session binding mismatch (Login CSRF blocked).');
        }
    }
}
