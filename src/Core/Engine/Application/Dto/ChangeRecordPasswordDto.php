<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for changing record passwords.
 *
 * Encapsulates raw password input and applies Yii3 required validation rules.
 *
 * @package App\Core\Engine\Application\Dto
 */
final class ChangeRecordPasswordDto
{
    #[Required(message: 'All password fields are required.')]
    public string $newPassword;

    #[Required(message: 'All password fields are required.')]
    public string $confirmPassword;

    public string $currentPassword;

    public string $password;

    public string $mfaCode;

    /**
     * ChangeRecordPasswordDto constructor.
     *
     * The Data attributes map the snake_case API payload keys onto the constructor
     * parameters when the DTO is created by the Yii3 Hydrator.
     *
     * @param string $newPassword     New secret password candidate.
     * @param string $confirmPassword Confirmation password string.
     * @param string $currentPassword Optional current password for self or operator step-up verification.
     * @param string $password        Candidate password for breach verification requests.
     * @param string $mfaCode         Optional MFA code for operator step-up verification.
     */
    public function __construct(
        #[Data('new_password')] string $newPassword = '',
        #[Data('confirm_password')] string $confirmPassword = '',
        #[Data('current_password')] string $currentPassword = '',
        #[Data('password')] string $password = '',
        #[Data('mfa_code')] string $mfaCode = '',
    ) {
        $this->newPassword = $newPassword;
        $this->confirmPassword = $confirmPassword;
        $this->currentPassword = $currentPassword;
        $this->password = $password;
        $this->mfaCode = $mfaCode;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'new_password' => $this->newPassword,
            'confirm_password' => $this->confirmPassword,
            'current_password' => $this->currentPassword,
            'password' => $this->password,
            'mfa_code' => $this->mfaCode,
            default => null,
        };
    }
}
