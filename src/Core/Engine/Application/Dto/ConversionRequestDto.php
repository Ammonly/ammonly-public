<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated request DTO describing a CRM record conversion action.
 */
final readonly class ConversionRequestDto
{
    public function __construct(
        public string $sourceModule,
        public int $sourceRecordId,
        public string $targetModule,
        public bool $recalculateCatalogPrices = true,
        public bool $markSourceConverted = true,
    ) {
    }

    /**
     * Hydrates conversion options from sanitized parsed request body.
     *
     * @param array<string, mixed> $body
     */
    public static function fromParsedBody(
        string $sourceModule,
        int $sourceRecordId,
        string $targetModule,
        array $body = [],
    ): self {
        $rawRecalc = $body['recalculate_catalog_prices'] ?? true;
        $recalculate = is_bool($rawRecalc)
            ? $rawRecalc
            : !in_array(strtolower(trim((string) $rawRecalc)), ['0', 'false', 'no', 'off'], true);

        $rawMark = $body['mark_source_converted'] ?? true;
        $markConverted = is_bool($rawMark)
            ? $rawMark
            : !in_array(strtolower(trim((string) $rawMark)), ['0', 'false', 'no', 'off'], true);

        return new self(
            sourceModule: strtolower(trim($sourceModule)),
            sourceRecordId: $sourceRecordId,
            targetModule: strtolower(trim($targetModule)),
            recalculateCatalogPrices: $recalculate,
            markSourceConverted: $markConverted,
        );
    }
}
