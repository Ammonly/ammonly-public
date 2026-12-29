<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for Multi-Factor Authentication Verification.
 *
 * Enforces centralized validation for ticket and one-time code format.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class MfaVerifyRequestDto
{
    public const string RECOVERY_CODE_REGEX =
        '/^(?:[A-Fa-f0-9]{4}(?:-[A-Fa-f0-9]{4}){3,7}|[A-Fa-f0-9]{16,32}'
        . '|[A-Za-z0-9]{5}-[A-Za-z0-9]{5}|[A-Za-z0-9]{10})$/';

    public const string MFA_CODE_REGEX =
        '/^(?:\d{6,8}|[A-Fa-f0-9]{4}(?:-[A-Fa-f0-9]{4}){3,7}|[A-Fa-f0-9]{16,32}'
        . '|[A-Za-z0-9]{5}-[A-Za-z0-9]{5}|[A-Za-z0-9]{10})$/';

    #[Required(message: 'Missing MFA ticket or verification code.')]
    #[Length(min: 1, max: 1024)]
    public string $mfaTicket = '';

    #[Required(message: 'Missing MFA ticket or verification code.')]
    #[Regex(
        pattern: self::MFA_CODE_REGEX,
        message: 'Invalid MFA verification code.'
    )]
    public string $code = '';

    /**
     * MfaVerifyRequestDto constructor.
     *
     * @param string $mfaTicket Signed temporary authentication ticket.
     * @param string $code Raw verification or recovery code.
     * @param string $ticket Alias ticket parameter.
     */
    public function __construct(
        string $mfaTicket = '',
        string $code = '',
        string $ticket = ''
    ) {
        $resolvedTicket = $mfaTicket !== '' ? $mfaTicket : $ticket;
        $this->mfaTicket = trim($resolvedTicket);
        $this->code = trim($code);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'mfa_ticket' => $this->mfaTicket,
            default      => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'mfa_ticket') {
            $this->mfaTicket = trim((string) $value);
        }
    }

    public function __isset(string $name): bool
    {
        return $name === 'mfa_ticket';
    }
}
