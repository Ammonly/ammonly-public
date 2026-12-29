<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated Request DTO for Webmail Mailbox Password Update, Queued Server Password Change, and Auto-Rotation.
 */
final readonly class WebmailPasswordChangeRequestDto
{
    public const string MODE_LOCAL_REAUTH = 'local_reauth';
    public const string MODE_REMOTE_CHANGE = 'remote_change';
    public const string MODE_AUTO_ROTATE = 'auto_rotate';

    public const array ALLOWED_MODES = [
        self::MODE_LOCAL_REAUTH,
        self::MODE_REMOTE_CHANGE,
        self::MODE_AUTO_ROTATE,
    ];

    public function __construct(
        #[Required]
        #[In(self::ALLOWED_MODES, message: 'Unsupported password operation mode.')]
        public string $mode = self::MODE_LOCAL_REAUTH,
        public int $mailboxId = 0,
        #[Length(max: 256)]
        public string $currentPassword = '',
        #[Length(max: 256)]
        public string $newPassword = '',
        #[Length(max: 256)]
        public string $newPasswordConfirm = '',
        #[Length(max: 256)]
        public string $password = '',
        public bool $rememberCredentials = true,
    ) {
    }

    /**
     * Resolves the effective target password (`newPassword` or `password` alias for `/reauth`).
     */
    public function resolvedNewPassword(): string
    {
        return $this->newPassword !== '' ? $this->newPassword : $this->password;
    }
}
