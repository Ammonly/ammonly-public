<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Type\BooleanType;

/**
 * Validated DTO for toggling administrative Offline Mode (`PUT /api/v1/system/updates/offline`).
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Dto
 */
final readonly class ToggleOfflineModeRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Callback(callback: [self::class, 'validateTierOrAll'])]
        public string $tier = 'cms',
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

    public static function validateTierOrAll(mixed $value): Result
    {
        $result = new Result();
        $allowed = ['all', ...TierRegistry::names()];
        if (!is_string($value) || !in_array(trim($value), $allowed, true)) {
            $result->addError('Invalid target tier.');
        }

        return $result;
    }
}
