<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for Central Engine record lifecycle state transitions
 * (`PATCH /api/v1/engine/{module}/{id}/state` and `PUT /api/v1/engine/{module}/{id}/status`).
 *
 * Accepts canonical `special_access` (or legacy `status`) integer in `0..3`
 * (`0=Blocked`, `1=Available`, `2=Archived`, `3=Deleted`).
 *
 * @package App\Core\Api\Application\DTO
 */
final readonly class RecordStateTransitionDto
{
    private const string ERR_STATE = 'Invalid special_access state (expected integer 0..3).';

    public function __construct(
        #[Data('special_access')]
        #[Integer(
            min: 0,
            max: 3,
            skipOnEmpty: new WhenNull(),
            incorrectInputMessage: self::ERR_STATE,
            notNumberMessage: self::ERR_STATE,
            lessThanMinMessage: self::ERR_STATE,
            greaterThanMaxMessage: self::ERR_STATE,
        )]
        public int|string|null $specialAccess = null,
        #[Data('status')]
        #[Integer(
            min: 0,
            max: 3,
            skipOnEmpty: new WhenNull(),
            incorrectInputMessage: self::ERR_STATE,
            notNumberMessage: self::ERR_STATE,
            lessThanMinMessage: self::ERR_STATE,
            greaterThanMaxMessage: self::ERR_STATE,
        )]
        public int|string|null $status = null,
    ) {
    }

    /**
     * Resolves validated integer lifecycle state (`0..3`), or `null` when absent/invalid.
     */
    public function resolveState(): ?int
    {
        $raw = $this->specialAccess ?? $this->status;
        if (is_int($raw)) {
            return ($raw >= 0 && $raw <= 3) ? $raw : null;
        }
        if (is_string($raw) && preg_match('/^[0-3]$/', trim($raw)) === 1) {
            return (int) trim($raw);
        }

        return null;
    }
}
