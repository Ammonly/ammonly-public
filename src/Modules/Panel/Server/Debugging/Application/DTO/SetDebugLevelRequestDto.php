<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\Debugging\Domain\Model\TierDebugLevel;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for updating per-tier debugging level and TTL duration.
 *
 * @package App\Modules\Panel\Server\Debugging\Application\DTO
 */
final readonly class SetDebugLevelRequestDto
{
    public const int MIN_DURATION_SECONDS = 60;
    public const int MAX_DURATION_SECONDS = 86400;

    public function __construct(
        #[Required]
        #[In(['off', 'error', 'warning', 'info', 'debug'])]
        public string $level = TierDebugLevel::OFF->value,
        public bool $enabled = true,
        #[Number(min: self::MIN_DURATION_SECONDS, max: self::MAX_DURATION_SECONDS, skipOnEmpty: true)]
        public ?int $durationSeconds = null,
    ) {
    }
}
