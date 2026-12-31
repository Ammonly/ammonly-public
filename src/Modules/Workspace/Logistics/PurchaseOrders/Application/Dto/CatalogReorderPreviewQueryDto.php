<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\PurchaseOrders\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated query parameters DTO for `GET /api/v1/logistics/purchase-orders/reorder-preview`.
 */
final readonly class CatalogReorderPreviewQueryDto
{
    public function __construct(
        #[Data('catalog_module')]
        #[Required]
        #[In(['products', 'services', 'digitals'])]
        public string $catalogModule = 'products',
        #[Data('ids')]
        #[Required]
        #[Regex('/^\d+(?:,\d+){0,199}$/')]
        public string $ids = '',
    ) {
    }

    /**
     * @return list<int>
     */
    public function resolvedIds(): array
    {
        $parsed = [];
        foreach (explode(',', $this->ids) as $token) {
            $id = (int) trim($token);
            if ($id > 0) {
                $parsed[$id] = $id;
            }
        }

        return array_slice(array_values($parsed), 0, 200);
    }
}
