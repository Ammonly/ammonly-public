<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Length;

/**
 * Hydrated request payload for CentralEngine single-record and bulk domain actions (`RequestValidationService`).
 *
 * @package App\Core\Engine\Application\Dto
 */
final class EngineActionRequestDto
{
    /** @var array<int, mixed> */
    #[Count(max: 500)]
    public array $ids = [];

    #[Data('target_module')]
    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $targetModule = null;

    #[Length(max: 1000, skipOnEmpty: true)]
    public ?string $reason = null;

    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $status = null;

    #[Length(max: 4000, skipOnEmpty: true)]
    public ?string $notes = null;

    /** @return list<int> */
    public function positiveIds(): array
    {
        return array_values(
            array_filter(array_map('intval', $this->ids), static fn(int $id): bool => $id > 0)
        );
    }

    /** @return array<string, mixed> */
    public function toActionPayload(): array
    {
        $payload = [];
        if ($this->targetModule !== null) {
            $payload['target_module'] = $this->targetModule;
        }
        if ($this->reason !== null) {
            $payload['reason'] = $this->reason;
        }
        if ($this->status !== null) {
            $payload['status'] = $this->status;
        }
        if ($this->notes !== null) {
            $payload['notes'] = $this->notes;
        }

        return $payload;
    }
}
