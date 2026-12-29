<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Defines how an incomplete checklist item affects advancing a record to a later stage.
 *
 * @package App\Modules\Panel\Automation\Checklist\Domain\Model
 */
enum ChecklistEnforcementMode: string
{
    case Optional = 'optional';
    case SoftWarning = 'soft_warning';
    case HardBlock = 'hard_block';

    public static function fromString(?string $raw): self
    {
        $normalized = strtolower(trim((string) $raw));

        return self::tryFrom($normalized) ?? self::Optional;
    }

    public function isRequiredForStage(): bool
    {
        return $this === self::HardBlock;
    }

    public function isWarningOnStage(): bool
    {
        return $this === self::SoftWarning;
    }
}
