<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\ProfileMfaPolicyCheckerInterface;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Core\Security\Sso\Domain\Model\FederatedIdentityClaims;
use App\Core\Security\Sso\Domain\Model\SsoMfaPolicy;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\Workspace\Start\Users\Domain\Model\User;

/**
 * Evaluates post-SSO second-factor requirements combining IdP MFA assertions (`amr` / `AuthnContextClassRef`),
 * provider `SsoMfaPolicy`, enrolled local TOTP/WebAuthn factors, and CBAC profile `require_mfa`.
 */
final readonly class SsoMfaPolicyEvaluator
{
    public function __construct(
        private UserMfaDeviceServiceInterface $mfaDeviceService,
        private WebAuthnCredentialRepositoryInterface $webAuthnRepository,
        private ProfileMfaPolicyCheckerInterface $profileMfaChecker
    ) {
    }

    /**
     * Evaluates whether local MFA verification or mandatory MFA enrollment must follow SSO authentication.
     *
     * @return array{
     *     require_local_mfa: bool,
     *     require_mfa_enrollment: bool,
     *     audit_tag: string,
     *     mfa_methods: list<string>
     * }
     */
    public function evaluate(
        SsoProviderConfig $provider,
        FederatedIdentityClaims $claims,
        User $user
    ): array {
        $hasTotp = $user->isMfaEnabled() || $this->mfaDeviceService->hasActiveMfa($user->getId());
        $hasWebAuthn = $this->webAuthnRepository->hasActiveCredentials($user->getId());
        $hasLocalFactor = $hasTotp || $hasWebAuthn;
        $methods = $this->resolveMfaMethods($hasTotp, $hasWebAuthn);

        $idpMfa = $claims->hasIdpMfaAssertion();
        $profileRequiresMfa = $this->profileMfaChecker->isMfaRequiredForProfile($user->getProfileId());

        return match ($provider->mfaPolicy) {
            SsoMfaPolicy::RequireLocal => $hasLocalFactor
                ? $this->decision(true, false, 'sso_local_mfa_challenge', $methods)
                : $this->decision(false, true, 'sso_local_mfa_enrollment_required', $methods),
            SsoMfaPolicy::TrustIdp => $this->evaluateTrustIdpPolicy(
                $profileRequiresMfa,
                $idpMfa,
                $hasLocalFactor,
                $methods
            ),
            SsoMfaPolicy::Adaptive => $this->evaluateAdaptivePolicy(
                $idpMfa,
                $hasLocalFactor,
                $profileRequiresMfa,
                $methods
            ),
        };
    }

    /**
     * @param list<string> $methods
     * @return array{
     *     require_local_mfa: bool, require_mfa_enrollment: bool, audit_tag: string, mfa_methods: list<string>
     * }
     */
    private function evaluateTrustIdpPolicy(
        bool $profileRequiresMfa,
        bool $idpMfa,
        bool $hasLocalFactor,
        array $methods
    ): array {
        if ($profileRequiresMfa && !$idpMfa) {
            return $hasLocalFactor
                ? $this->decision(true, false, 'sso_profile_mfa_stepup', $methods)
                : $this->decision(false, true, 'sso_profile_mfa_enrollment_required', $methods);
        }

        return $this->decision(false, false, $idpMfa ? 'sso_idp_mfa_trusted' : 'sso_idp_trusted', $methods);
    }

    /**
     * @param list<string> $methods
     * @return array{
     *     require_local_mfa: bool, require_mfa_enrollment: bool, audit_tag: string, mfa_methods: list<string>
     * }
     */
    private function evaluateAdaptivePolicy(
        bool $idpMfa,
        bool $hasLocalFactor,
        bool $profileRequiresMfa,
        array $methods
    ): array {
        return match (true) {
            $idpMfa => $this->decision(false, false, 'sso_adaptive_idp_mfa_satisfied', $methods),
            $hasLocalFactor => $this->decision(true, false, 'sso_adaptive_local_mfa_stepup', $methods),
            $profileRequiresMfa => $this->decision(false, true, 'sso_adaptive_enrollment_required', $methods),
            default => $this->decision(false, false, 'sso_adaptive_single_factor', $methods),
        };
    }

    /**
     * @return list<string>
     */
    private function resolveMfaMethods(bool $hasTotp, bool $hasWebAuthn): array
    {
        $methods = [];
        if ($hasTotp) {
            $methods[] = 'totp';
        }
        if ($hasWebAuthn) {
            $methods[] = 'webauthn';
        }

        return $methods;
    }

    /**
     * @param list<string> $mfaMethods
     * @return array{
     *     require_local_mfa: bool,
     *     require_mfa_enrollment: bool,
     *     audit_tag: string,
     *     mfa_methods: list<string>
     * }
     */
    private function decision(
        bool $requireLocalMfa,
        bool $requireEnrollment,
        string $auditTag,
        array $mfaMethods
    ): array {
        return [
            'require_local_mfa'      => $requireLocalMfa,
            'require_mfa_enrollment' => $requireEnrollment,
            'audit_tag'              => $auditTag,
            'mfa_methods'            => $mfaMethods,
        ];
    }
}
