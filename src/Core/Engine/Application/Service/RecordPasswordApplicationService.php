<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordPasswordRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Security\Password\CompromisedPasswordValidatorInterface;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserPasswordTargetInspectorInterface;
use Exception;
use Yiisoft\Session\SessionInterface;

/**
 * Cohesive application service handling record password validation, HIBP breach inspection,
 * lockout evaluation, constant-time hashing, persistence, session fingerprint rotation, and audit logging.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordPasswordApplicationService
{
    public const int MIN_PASSWORD_LENGTH = 12;
    public const int MAX_PASSWORD_LENGTH = 128;

    public function __construct(
        private ?RecordPasswordRepositoryInterface $passwordRepository,
        private CompromisedPasswordValidatorInterface $compromisedValidator,
        private ?AuditRepositoryInterface $auditRepo = null,
        private ?UserPasswordTargetInspectorInterface $targetInspector = null,
        private ?AccountLockoutManager $lockoutManager = null,
    ) {
    }

    public static function fromWiring(
        ?object $repoOrPdo = null,
        ?CompromisedPasswordValidatorInterface $compromisedValidator = null,
        ?object $auditRepo = null,
        ?UserPasswordTargetInspectorInterface $targetInspector = null,
    ): self {
        if ($repoOrPdo instanceof self) {
            return $repoOrPdo;
        }

        return new self(
            passwordRepository: EnginePresentationWiringFactory::resolveRecordPasswordRepository($repoOrPdo),
            compromisedValidator: $compromisedValidator
                ?? EnginePresentationWiringFactory::createHibpValidator($repoOrPdo),
            auditRepo: $auditRepo instanceof AuditRepositoryInterface ? $auditRepo : null,
            targetInspector: $targetInspector
                ?? EnginePresentationWiringFactory::resolveUserPasswordTargetInspector($repoOrPdo),
            lockoutManager: EnginePresentationWiringFactory::resolveAccountLockoutManager($repoOrPdo),
        );
    }

    public function getPasswordRepository(): ?RecordPasswordRepositoryInterface
    {
        return $this->passwordRepository;
    }

    public function hasPasswordRepository(): bool
    {
        return $this->passwordRepository !== null;
    }

    /** @return array<string, mixed>|null */
    public function inspectTarget(AppTier $targetTier, int $id): ?array
    {
        return $this->targetInspector?->inspectTarget($targetTier, $id);
    }

    /** @return array{id: int|null, name: string, url: string} */
    public function resolveHibpIntegrationMetadata(): array
    {
        return $this->targetInspector?->resolveHibpIntegrationMetadata() ?? [
            'id'   => null,
            'name' => 'Have I Been Pwned - Pwned Passwords',
            'url'  => '/automation/integrations',
        ];
    }

    public function isCompromised(string $password): bool
    {
        return $this->compromisedValidator->isCompromised($password);
    }

    public function validatePasswordPolicy(string $newPassword, string $confirmPassword): ?string
    {
        $length = mb_strlen($newPassword, 'UTF-8');

        return match (true) {
            $newPassword === '' || $confirmPassword === '' => 'All password fields are required.',
            $length < self::MIN_PASSWORD_LENGTH => sprintf(
                'Password must be at least %d characters long according to security standards.',
                self::MIN_PASSWORD_LENGTH
            ),
            $length > self::MAX_PASSWORD_LENGTH => sprintf(
                'Password cannot exceed %d characters.',
                self::MAX_PASSWORD_LENGTH
            ),
            $newPassword !== $confirmPassword => 'New password and confirmation do not match.',
            $this->compromisedValidator->isCompromised($newPassword)
                => 'The chosen password has appeared in a data breach. Please choose a different password.',
            default => null,
        };
    }

    public function isActorLockedOut(int $actorId): bool
    {
        return $actorId > 0
            && $this->lockoutManager?->checkActiveLockout('actor:' . $actorId, $actorId) !== null;
    }

    public function verifySelfCurrentPassword(string $effectiveModule, int $id, string $currentPassword): bool
    {
        return $currentPassword !== ''
            && $this->passwordRepository !== null
            && $this->passwordRepository->verifyCurrentPassword($effectiveModule, $id, $currentPassword);
    }

    public function recordFailedPasswordCheck(
        int $actorId,
        string $clientIp,
        string $userAgent,
        int $actorTierId,
    ): void {
        if ($actorId <= 0) {
            return;
        }
        $this->lockoutManager?->logAndEvaluateFailedPasswordCheck(
            'actor:' . $actorId,
            $clientIp,
            $userAgent,
            $actorId,
            $actorTierId
        );
    }

    public function updatePasswordAndAudit(
        string $module,
        int $id,
        string $newPassword,
        bool $isSelf,
        ?SessionInterface $session,
        PermissionContext $context,
    ): bool {
        if ($this->passwordRepository === null) {
            return false;
        }
        $hash = PasswordTimingEqualizer::hash($newPassword);
        $retainSessionToken = ($isSelf && $session !== null && $session->getId() !== '')
            ? $session->getId()
            : null;
        if (!$this->passwordRepository->updatePassword($module, $id, $hash, $retainSessionToken)) {
            return false;
        }
        if ($isSelf && $session !== null) {
            $session->regenerateId();
            $session->set('password_fingerprint', hash('sha256', $hash));
        }
        $this->auditPasswordChange($module, $id, $context);

        return true;
    }

    private function auditPasswordChange(string $module, int $id, PermissionContext $context): void
    {
        if ($this->auditRepo !== null) {
            try {
                $this->auditRepo->logUpdate(
                    $module,
                    $id,
                    ['password_hash' => ['old' => '(previous)', 'new' => '(updated)']],
                    $context
                );
                return;
            } catch (Exception $e) {
                error_log('Audit repository logging failed: ' . $e->getMessage());
            }
        }
        $this->passwordRepository?->logPasswordAudit($module, $id, $context);
    }
}
