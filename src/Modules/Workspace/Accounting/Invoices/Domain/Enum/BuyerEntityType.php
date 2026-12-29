<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Discriminates B2B company buyers with NIP (COMP) from B2C named consumer buyers (PERS).
 */
enum BuyerEntityType: string
{
    case Company = 'company';
    case Person = 'person';

    public function seriesShortCode(): string
    {
        return match ($this) {
            self::Company => 'COMP',
            self::Person => 'PERS',
        };
    }

    public function isNamedConsumer(): bool
    {
        return $this === self::Person;
    }
}
