<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for chunked `.zip` archive upload (`POST /api/v1/system/updates/upload-chunk`).
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Dto
 */
final readonly class UploadUpdateChunkRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Regex('/\A[a-fA-F0-9]{32}\z/', message: 'Upload ID must be a 32-character hexadecimal identifier.')]
        public string $uploadId = '',
        #[Number(min: 0, max: 255)]
        public int $chunkIndex = 0,
        #[Number(min: 1, max: 256)]
        public int $totalChunks = 1,
        #[Trim]
        #[Required]
        #[Regex('/\A[\w.-]+\.zip\z/i', message: 'Filename must end with .zip and contain safe characters.')]
        public string $fileName = '',
        #[Trim]
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'], skipOnEmpty: true)]
        public ?string $targetTier = null,
    ) {
    }
}
