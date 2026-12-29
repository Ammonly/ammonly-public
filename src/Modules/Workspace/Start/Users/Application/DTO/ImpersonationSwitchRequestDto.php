<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for user impersonation switch context selection.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final readonly class ImpersonationSwitchRequestDto
{
    public function __construct(
        #[MapField('context', 'tier')]
        #[Length(max: 32)]
        #[Callback(callback: [TierInputValidator::class, 'validateImpersonationContext'])]
        public string $context = '',
    ) {
    }
}
