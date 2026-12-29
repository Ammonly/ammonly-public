<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\ProfileMfaPolicyCheckerInterface;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use InvalidArgumentException;
use Yiisoft\Session\SessionInterface;

/**
 * Cohesive Application service managing WebAuthn passkey credentials, revocation, and mandatory MFA policy sync.
 */
final readonly class WebAuthnCredentialManagementService
{
    public function __construct(
        private WebAuthnCredentialRepositoryInterface $credentialRepository,
        private UserIdentityAccountService $accountService,
    ) {
    }

    public static function fromSources(object $credentialSource, object $userSource): self
    {
        if ($credentialSource instanceof self) {
            return $credentialSource;
        }
        if (!$credentialSource instanceof WebAuthnCredentialRepositoryInterface) {
            throw new InvalidArgumentException('Unsupported WebAuthn credential source.');
        }

        return new self($credentialSource, UserIdentityAccountService::fromSource($userSource, $credentialSource));
    }

    public function accountService(): UserIdentityAccountService
    {
        return $this->accountService;
    }

    public function userRepository(): UserRepositoryInterface
    {
        return $this->accountService->userRepository();
    }

    /** @return list<array<string, mixed>> */
    public function listFormattedCredentials(int $userId): array
    {
        return array_map(static fn(array $c): array => [
            'id'           => (int) ($c['id'] ?? 0),
            'device_name'  => (string) ($c['device_name'] ?? 'Security Key'),
            'algorithm'    => (int) ($c['algorithm'] ?? -7),
            'transports'   => $c['transports'] ?? [],
            'created_at'   => (string) ($c['created_at'] ?? ''),
            'last_used_at' => $c['last_used_at'] ?? null,
        ], $this->credentialRepository->findActiveByUser($userId));
    }

    /** @return array{email: string, display_name: string} */
    public function resolveRegistrationIdentity(int $userId): array
    {
        $user = $this->accountService->findById($userId);
        $email = $user?->getEmail() ?? ('user-' . $userId);

        return [
            'email'        => $email,
            'display_name' => $user?->getUsername() ?? $email,
        ];
    }

    /**
     * Revokes a credential and returns null if missing, or bool indicating whether MFA re-enrollment is now required.
     */
    public function revokeAndEvaluateMandatoryPolicy(
        int $userId,
        int $credentialId,
        ?UserMfaDeviceServiceInterface $mfaService,
        ?ProfileMfaPolicyCheckerInterface $profileMfaChecker,
        ?SessionInterface $session,
    ): ?bool {
        if (!$this->credentialRepository->revokeCredential($userId, $credentialId)) {
            return null;
        }
        $hasRemainingFactor = $mfaService instanceof UserMfaDeviceService
            ? $mfaService->syncUserMfaStatus($userId)
            : ($this->credentialRepository->hasActiveCredentials($userId)
                || ($mfaService !== null && $mfaService->hasActiveMfa($userId)));
        $user = (!$hasRemainingFactor && $profileMfaChecker !== null)
            ? $this->accountService->findById($userId)
            : null;
        if (
            $hasRemainingFactor
            || $profileMfaChecker === null
            || !$profileMfaChecker->isMfaRequiredForProfile($user?->getProfileId())
        ) {
            return false;
        }
        $session?->set('mfa_enrollment_required', true);

        return true;
    }
}
