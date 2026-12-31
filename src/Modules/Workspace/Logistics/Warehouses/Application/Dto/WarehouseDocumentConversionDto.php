<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenEmpty;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request body DTO for `POST /api/v1/logistics/conversions/{sourceModule}/{id}[/{targetModule}]`.
 */
final readonly class WarehouseDocumentConversionDto
{
    public function __construct(
        #[Data('warehouse_id')]
        #[Integer(min: 1, max: 2_147_483_647, skipOnEmpty: new WhenEmpty())]
        public int|string|null $warehouseId = null,
        #[Data('operation_date')]
        #[Regex('/^\d{4}-\d{2}-\d{2}$/', skipOnEmpty: new WhenEmpty())]
        public ?string $operationDate = null,
        #[Data('target_module')]
        #[Regex('/^[a-zA-Z0-9_-]{2,64}$/', skipOnEmpty: new WhenEmpty())]
        public ?string $targetModule = null,
    ) {
    }

    public function resolvedWarehouseId(): ?int
    {
        return is_numeric($this->warehouseId) && (int) $this->warehouseId > 0
            ? (int) $this->warehouseId
            : null;
    }

    public function resolvedOperationDate(): string
    {
        $raw = trim((string) ($this->operationDate ?? ''));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1 ? $raw : date('Y-m-d');
    }

    public function resolvedTargetModule(?string $routeTarget = null): ?string
    {
        $candidate = trim((string) ($routeTarget ?? $this->targetModule ?? ''));
        if ($candidate === '') {
            return null;
        }

        return str_replace('-', '_', strtolower($candidate));
    }
}
