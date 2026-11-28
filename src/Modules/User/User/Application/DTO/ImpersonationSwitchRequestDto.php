<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for user impersonation switch context selection.
 *
 * @package App\Modules\User\Application\DTO
 */
final readonly class ImpersonationSwitchRequestDto
{
    public function __construct(
        #[MapField('context', 'tier')]
        #[Length(max: 32)]
        #[Regex(
            pattern: '/^(?:|panel|helpdesk|crm|shop|admin|user|local)$/i',
            message: 'Invalid impersonation target context.'
        )]
        public string $context = '',
    ) {
    }
}
