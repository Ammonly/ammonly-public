<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for `POST /api/v1/system/telemetry/backfill-geoip`.
 *
 * Bounds batch sizes and restricts optional tier scoping to canonical 4-tier names.
 *
 * @package App\Core\Audit\Application\Dto
 */
final readonly class BackfillGeoIpRequestDto
{
    public const int MIN_BATCH_LIMIT = 1;
    public const int MAX_BATCH_LIMIT = 2000;
    public const array ALLOWED_TIERS = ['all', 'panel', 'helpdesk', 'crm', 'shop'];

    public function __construct(
        #[Number(
            min: self::MIN_BATCH_LIMIT,
            max: self::MAX_BATCH_LIMIT,
            lessThanMinMessage: 'limit must be at least 1.',
            greaterThanMaxMessage: 'limit cannot exceed 2000.'
        )]
        public int $limit = 250,
        #[In(
            self::ALLOWED_TIERS,
            message: 'tier must be one of: all, panel, helpdesk, crm, shop.'
        )]
        public string $tier = 'all',
    ) {
    }
}
