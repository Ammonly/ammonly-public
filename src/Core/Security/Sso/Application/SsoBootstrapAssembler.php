<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Core\Security\Mfa\MfaTicketService;
use App\Core\Security\Mfa\ProfileMfaPolicyChecker;
use App\Core\Security\Mfa\ProfileMfaPolicyCheckerInterface;
use App\Core\Security\Mfa\WebAuthn\SqlWebAuthnCredentialRepository;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCeremonyService;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Core\Security\Sso\Domain\Repository\FederatedIdentityRepositoryInterface;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Security\Sso\Infrastructure\SqlFederatedIdentityRepository;
use App\Core\Security\Sso\Infrastructure\SqlSsoAuthStateRepository;
use App\Core\Security\Sso\Infrastructure\SqlSsoProviderRepository;
use App\Core\Security\Sso\Infrastructure\SqlSsoStateNonceCache;
use App\Core\Security\Sso\Oidc\JwtSignatureVerifier;
use App\Core\Security\Sso\Oidc\OidcAuthenticationService;
use App\Core\Security\Sso\Oidc\OidcClaimsValidator;
use App\Core\Security\Sso\Oidc\OidcDiscoveryService;
use App\Core\Security\Sso\Saml\SamlAssertionValidator;
use App\Core\Security\Sso\Saml\SamlAuthnRequestBuilder;
use App\Core\Security\Sso\Saml\SamlClaimsExtractor;
use App\Core\Security\Sso\Saml\SamlMetadataBuilder;
use App\Core\Security\Sso\Saml\SamlSingleLogoutService;
use App\Core\Security\Sso\Saml\SamlXmlSignatureVerifier;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Core\Time\Infrastructure\Service\NtpTimeSyncService;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Closure;
use PDO;

/**
 * Shared composition factory assembling SSO (OIDC 1.0 + SAML 2.0), WebAuthn/FIDO2,
 * and SQL-backed MFA ticket services across Web, Shop, and REST API dispatchers.
 */
final readonly class SsoBootstrapAssembler
{
    public function __construct(
        public SsoProviderRepositoryInterface $providerRepository,
        public SsoAuthStateRepositoryInterface $stateRepository,
        public FederatedIdentityRepositoryInterface $federatedRepository,
        public WebAuthnCredentialRepositoryInterface $webAuthnRepository,
        public MfaTicketIssuerInterface $mfaTicketIssuer,
        public ProfileMfaPolicyCheckerInterface $profileMfaChecker,
        public OidcDiscoveryService $oidcDiscoveryService,
        public SsoAuthenticationOrchestrator $orchestrator,
        public WebAuthnCeremonyService $webAuthnService
    ) {
    }

    /**
     * @param (Closure(string): list<string>)|null $dnsResolver
     */
    public static function create(
        ?PDO $pdo,
        string $prefix,
        ?UserRepositoryInterface $userRepository = null,
        ?UserMfaDeviceServiceInterface $mfaDeviceService = null,
        ?SsrfProtectionClientInterface $httpClient = null,
        ?NtpTimeSyncServiceInterface $ntpClock = null,
        ?Closure $dnsResolver = null
    ): ?self {
        if ($pdo === null) {
            return null;
        }

        $encryption = new AesGcmEncryptionService();
        $clock = $ntpClock ?? new NtpTimeSyncService($pdo);
        $ssrfClient = $httpClient ?? new SsrfProtectionClient();
        $users = $userRepository ?? new SqlUserRepository($pdo, $prefix);
        $mfa = $mfaDeviceService ?? new UserMfaDeviceService($pdo, $users, null, null, $prefix);

        $providerRepo = new SqlSsoProviderRepository($pdo, $prefix, $encryption, $clock);
        $stateRepo = new SqlSsoAuthStateRepository($pdo, $prefix, $encryption, $clock);
        $federatedRepo = new SqlFederatedIdentityRepository($pdo, $prefix);
        $webAuthnRepo = new SqlWebAuthnCredentialRepository($pdo, $prefix);
        $ticketIssuer = new MfaTicketService($stateRepo);
        $profileChecker = new ProfileMfaPolicyChecker($pdo, $prefix);

        $tierId = (AppTier::tryFromPrefix($prefix) ?? AppTier::from('panel'))->tierId();
        $nonceCache = new SqlSsoStateNonceCache($stateRepo, $tierId);
        $domains = new TrustedDomainService();

        $discovery = new OidcDiscoveryService($ssrfClient, $providerRepo, $clock, $dnsResolver, 3600);
        $jwtVerifier = new JwtSignatureVerifier();
        $claimsValidator = new OidcClaimsValidator($clock, $nonceCache);
        $oidcService = new OidcAuthenticationService(
            $discovery,
            $jwtVerifier,
            $claimsValidator,
            $stateRepo,
            $ssrfClient
        );

        $xmlVerifier = new SamlXmlSignatureVerifier();
        $samlReqBuilder = new SamlAuthnRequestBuilder($stateRepo, $clock);
        $samlValidator = new SamlAssertionValidator(
            $xmlVerifier,
            new SamlClaimsExtractor(),
            $stateRepo,
            $clock
        );
        $samlMetadata = new SamlMetadataBuilder();
        $samlLogout = new SamlSingleLogoutService($xmlVerifier, $samlReqBuilder, $clock, $nonceCache);

        $provisioner = new FederatedIdentityProvisioner($federatedRepo, $users);
        $mfaEvaluator = new SsoMfaPolicyEvaluator($mfa, $webAuthnRepo, $profileChecker);
        $orchestrator = new SsoAuthenticationOrchestrator(
            $providerRepo,
            $federatedRepo,
            $users,
            $oidcService,
            $samlReqBuilder,
            $samlValidator,
            $samlMetadata,
            $samlLogout,
            $provisioner,
            $mfaEvaluator,
            $ticketIssuer
        );
        $webAuthnService = new WebAuthnCeremonyService($webAuthnRepo, $stateRepo, $domains);

        return new self(
            $providerRepo,
            $stateRepo,
            $federatedRepo,
            $webAuthnRepo,
            $ticketIssuer,
            $profileChecker,
            $discovery,
            $orchestrator,
            $webAuthnService
        );
    }
}
