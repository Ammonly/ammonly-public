<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Type\BooleanType;

/**
 * Validated DTO for toggling administrative Offline Mode (`PUT /api/v1/system/updates/offline`).
 *
 * @package App\Modules\Admin\Updates\Presentation\Dto
 */
final readonly class ToggleOfflineModeRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Regex(pattern: '/^(panel|helpdesk|crm|shop|all)$/')]
        public string $tier = 'shop',
        #[Data('is_offline')]
        #[Required(emptyCondition: new WhenNull())]
        #[BooleanType]
        public bool|int|string|null $isOffline = null,
        #[Data('offline_message')]
        #[Trim]
        #[Length(max: 500, skipOnEmpty: true)]
        public string $offlineMessage = '',
        #[Data('retry_after_seconds')]
        #[Number(min: 5, max: 86400, skipOnEmpty: true)]
        public int $retryAfterSeconds = 120,
        #[Data('ttl_seconds')]
        #[Number(min: 5, max: 604800, skipOnEmpty: true)]
        public ?int $ttlSeconds = null,
    ) {
    }

    public function enabled(): bool
    {
        return $this->isOffline === true;
    }
}
