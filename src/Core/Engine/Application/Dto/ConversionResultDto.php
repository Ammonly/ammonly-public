<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Result DTO produced after a successful CRM record conversion.
 */
final readonly class ConversionResultDto
{
    public function __construct(
        public string $sourceModule,
        public int $sourceRecordId,
        public string $targetModule,
        public int $targetRecordId,
        public string $redirectUrl,
        public int $copiedItemsCount = 0,
        public bool $pricesRecalculated = false,
    ) {
    }

    /**
     * Converts result DTO into an HTTP JSON response payload.
     *
     * @return array{
     *     status: bool,
     *     success: bool,
     *     source_module: string,
     *     source_id: int,
     *     target_module: string,
     *     target_id: int,
     *     redirect_url: string,
     *     copied_items_count: int,
     *     prices_recalculated: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => true,
            'success' => true,
            'source_module' => $this->sourceModule,
            'source_id' => $this->sourceRecordId,
            'target_module' => $this->targetModule,
            'target_id' => $this->targetRecordId,
            'redirect_url' => $this->redirectUrl,
            'copied_items_count' => $this->copiedItemsCount,
            'prices_recalculated' => $this->pricesRecalculated,
        ];
    }
}
