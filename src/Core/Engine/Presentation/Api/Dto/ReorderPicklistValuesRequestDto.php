<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\RulesProviderInterface;

/**
 * Validated request DTO for `POST /api/v1/engine/picklists/{id}/values/reorder`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class ReorderPicklistValuesRequestDto implements RulesProviderInterface
{
    /**
     * @param list<mixed> $order
     */
    public function __construct(
        public array $order = [],
    ) {
    }

    /**
     * @return array<string, list<object>>
     */
    public function getRules(): array
    {
        return [
            'order' => [
                new Callback(function (): Result {
                    if ($this->order === []) {
                        return (new Result())->addError('Order array is required.');
                    }

                    return new Result();
                }),
            ],
        ];
    }
}
