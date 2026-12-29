<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Special VAT margin taxation procedures mapped to FA(3) Adnotacje/PMarzy.
 */
enum MarginProcedure: string
{
    case None = 'none';
    case Tourism = 'tourism';
    case UsedGoods = 'used_goods';
    case ArtWorks = 'art_works';
    case Antiques = 'antiques';

    public function isMarginActive(): bool
    {
        return $this !== self::None;
    }

    public function schemaMapNodeKey(): ?string
    {
        return match ($this) {
            self::None => null,
            self::Tourism => 'margin_tourism',
            self::UsedGoods => 'margin_used_goods',
            self::ArtWorks => 'margin_art_works',
            self::Antiques => 'margin_antiques',
        };
    }
}
