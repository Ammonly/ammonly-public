<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /htmx/engine/{module}/{id}/sync-toggle`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class SyncToggleRequestDto
{
    private const array BOOLEAN_FLAG_VALUES = [0, 1, '0', '1', true, false, ''];

    public function __construct(
        #[Data('target_module')]
        #[Regex('/^[a-z][a-z0-9_.]{0,63}$/', message: 'Invalid target_module identifier.', skipOnEmpty: true)]
        public ?string $targetModule = null,
        #[Data('target_record_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public int|string|null $targetRecordId = null,
        #[In(
            self::BOOLEAN_FLAG_VALUES,
            strict: true,
            message: 'Invalid enable flag value.',
            skipOnEmpty: new WhenNull(),
        )]
        public int|string|bool|null $enable = null,
    ) {
    }

    /** Resolves target module falling back to route module when omitted. */
    public function resolveTargetModule(string $defaultModule): string
    {
        return ($this->targetModule !== null && $this->targetModule !== '')
            ? $this->targetModule
            : $defaultModule;
    }

    /** Resolves target record ID falling back to route record ID when omitted. */
    public function resolveTargetRecordId(int $defaultRecordId): int
    {
        return ($this->targetRecordId !== null && $this->targetRecordId !== '')
            ? (int) $this->targetRecordId
            : $defaultRecordId;
    }

    /** Resolves optional explicit enable state (`true`, `false`, or `null` for toggle). */
    public function resolveEnable(): ?bool
    {
        if ($this->enable === null || $this->enable === '') {
            return null;
        }

        return is_bool($this->enable) ? $this->enable : (int) $this->enable === 1;
    }
}
