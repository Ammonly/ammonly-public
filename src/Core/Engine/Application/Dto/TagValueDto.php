<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\SpecialAccess;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for creating and updating tag values.
 *
 * @package App\Core\Engine\Application\Dto
 */
final class TagValueDto
{
    #[Required(message: 'Tag label is required.')]
    #[Length(max: 128)]
    public string $label = '';

    #[Length(max: 64)]
    public string $value = '';

    #[Length(max: 32)]
    public string $color = 'blue';

    #[Data('special_access')]
    #[In(
        [SpecialAccess::HIDDEN, SpecialAccess::AVAILABLE, SpecialAccess::ARCHIVED, SpecialAccess::DELETED],
        strict: true,
        message: 'Invalid special access lifecycle value.'
    )]
    public int $specialAccess = SpecialAccess::AVAILABLE;

    #[Data('record_id')]
    #[Integer(min: 0)]
    public int $recordId = 0;

    /** @param mixed ...$params */
    public function __construct(mixed ...$params)
    {
        $payload = count($params) === 1 && isset($params[0]) && is_array($params[0])
            ? $params[0]
            : $params;

        if (isset($payload['label']) && is_string($payload['label'])) {
            $this->label = trim($payload['label']);
        }
        if (isset($payload['value']) && is_string($payload['value'])) {
            $this->value = trim($payload['value']);
        }
        if (isset($payload['color']) && is_string($payload['color']) && trim($payload['color']) !== '') {
            $this->color = trim($payload['color']);
        }
        if (isset($payload['specialAccess']) || isset($payload['special_access'])) {
            $this->specialAccess = (int) ($payload['specialAccess'] ?? $payload['special_access']);
        }
        if (isset($payload['recordId']) || isset($payload['record_id'])) {
            $this->recordId = (int) ($payload['recordId'] ?? $payload['record_id']);
        }
    }
}
