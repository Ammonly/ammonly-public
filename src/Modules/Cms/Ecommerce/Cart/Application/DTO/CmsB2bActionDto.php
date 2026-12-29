<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Hydrated DTO for B2B RFQ (`#66 Quotes`), Shareable Carts, and Cart Approval actions.
 */
final class CmsB2bActionDto
{
    #[Length(max: 2000)]
    public string $notes = '';
    public int $quoteId = 0;
    public int $approvalId = 0;
    #[In(['approve', 'reject', ''])]
    public string $decision = '';
    public bool $lockPrices = false;

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'quote_id'    => $this->quoteId = is_numeric($value) ? (int) $value : 0,
            'approval_id' => $this->approvalId = is_numeric($value) ? (int) $value : 0,
            'lock_prices' => $this->lockPrices = !empty($value),
            default       => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['quote_id', 'approval_id', 'lock_prices'], true);
    }
}
