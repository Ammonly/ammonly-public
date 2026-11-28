<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Utils\JsonArrayHelper;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;

/**
 * Validated request DTO for `POST /api/v1/user/preferences/bulk-reset`.
 *
 * @package App\Core\Preference\Application\DTO
 */
final readonly class BulkResetUserPreferencesRequestDto
{
    public const int MAX_USER_IDS = 500;

    /**
     * @param array<int|string, mixed> $userIds
     */
    public function __construct(
        #[Data('user_ids')]
        #[Count(min: 1, max: self::MAX_USER_IDS)]
        #[Callback(method: 'validateUserIds')]
        public array $userIds = [],
    ) {
    }

    /**
     * @return list<int>
     */
    public function resolvedUserIds(): array
    {
        return array_values(array_unique(array_filter(
            JsonArrayHelper::toIntList($this->userIds),
            static fn(int $id): bool => $id > 0
        )));
    }

    public function validateUserIds(): Result
    {
        $result = new Result();
        $ids = $this->resolvedUserIds();
        if ($ids === []) {
            $result->addError('At least one valid positive user ID is required.');
        } elseif (count($ids) > self::MAX_USER_IDS) {
            $result->addError(sprintf('Cannot bulk-reset more than %d users at once.', self::MAX_USER_IDS));
        }

        return $result;
    }
}
