<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\PermissionDeniedException;

/**
 * Thrown when a declarative Profile MFA policy (`mfa_create`, `mfa_edit`, `mfa_delete`, `require_mfa`)
 * requires fresh 300-second MFA confirmation or MFA factor enrollment for an interactive session actor.
 *
 * Extends PermissionDeniedException so any legacy catch block fails closed (HTTP 403), while
 * MFA-aware HTTP/HTMX handlers translate it into `MFA_STEP_UP_REQUIRED` or `MFA_ENROLLMENT_REQUIRED`.
 *
 * @package App\Core\Security\StepUp\Exception
 */
final class MfaStepUpRequiredException extends PermissionDeniedException
{
    public const string CODE_STEP_UP_REQUIRED = 'MFA_STEP_UP_REQUIRED';
    public const string CODE_ENROLLMENT_REQUIRED = 'MFA_ENROLLMENT_REQUIRED';

    public function __construct(
        public readonly bool $isEnrolled,
        public readonly string $targetModule,
        public readonly string $targetOperation,
    ) {
        $message = $isEnrolled
            ? 'Enter your one-time MFA verification code to confirm this operation.'
            : 'This operation requires Multi-Factor Authentication (MFA). '
                . 'Enable MFA in your account security settings first.';
        parent::__construct($message, 403);
    }

    public function errorCode(): string
    {
        return $this->isEnrolled ? self::CODE_STEP_UP_REQUIRED : self::CODE_ENROLLMENT_REQUIRED;
    }
}
