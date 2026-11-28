<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Access rule classification type.
 *
 * @package App\Core\Access\Domain\Model
 */
enum AccessRuleType: string
{
    case MODULE_ACTION = 'module_action';
    case RECORD_SHARING = 'record_sharing';

    /**
     * Returns human-readable label.
     *
     * @return string English label.
     */
    public function label(): string
    {
        return match ($this) {
            self::MODULE_ACTION => 'Module Action / Lock',
            self::RECORD_SHARING => 'Record Sharing',
        };
    }
}
