<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;

/**
 * Immutable interactive session MFA step-up state attached to PermissionContext.
 *
 * Carries whether the current request is an interactive browser session, whether a fresh
 * 300-second MFA verification exists in the session, and lazy callbacks for MFA enrollment
 * and the global `security.enable_operation_mfa_step_up` toggle so non-MFA requests incur
 * zero extra SQL queries.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class SessionStepUpState
{
    /**
     * @param bool                   $isInteractiveSession True when authenticated via browser session cookie.
     * @param bool                   $hasFreshMfa          True when MFA verification is within the 300s window.
     * @param bool|null              $hasEnrolledMfa       Explicit enrollment flag, or null for lazy lookup.
     * @param (Closure(int): bool)|null $enrollmentResolver Lazy resolver returning active MFA status for userId.
     * @param (Closure(): bool)|null $enabledResolver      Lazy resolver checking runtime step-up toggle.
     */
    public function __construct(
        public bool $isInteractiveSession,
        public bool $hasFreshMfa = false,
        public ?bool $hasEnrolledMfa = null,
        private ?Closure $enrollmentResolver = null,
        private ?Closure $enabledResolver = null,
    ) {
    }

    /**
     * Checks whether operational Profile MFA step-up enforcement is globally enabled.
     */
    public function isOperationStepUpEnabled(): bool
    {
        if ($this->enabledResolver !== null) {
            return ($this->enabledResolver)();
        }

        return true;
    }

    /**
     * Checks whether the given user currently has at least one active MFA factor enrolled.
     */
    public function isUserMfaEnrolled(int $userId): bool
    {
        if ($this->hasEnrolledMfa !== null) {
            return $this->hasEnrolledMfa;
        }
        if ($this->enrollmentResolver !== null && $userId > 0) {
            return ($this->enrollmentResolver)($userId);
        }

        return false;
    }
}
