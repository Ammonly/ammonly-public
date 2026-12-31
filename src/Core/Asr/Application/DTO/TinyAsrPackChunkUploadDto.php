<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for chunked offline upload of `.tzf.gz` / `.onnx.gz` / `.tpar.gz` files
 * (`POST /api/v1/integrations/{id}/asr-packs/upload-chunk`, <= 1 MiB raw per chunk).
 *
 * @package App\Core\Asr\Application\DTO
 */
final readonly class TinyAsrPackChunkUploadDto
{
    public function __construct(
        #[Required]
        #[Regex(pattern: '/^[a-z0-9._-]+\.(?:tzf|onnx|tpar)\.gz$/i')]
        public string $fileName = '',
        #[Number(min: 0, max: 64)]
        public int $chunkIndex = 0,
        #[Number(min: 1, max: 65)]
        public int $totalChunks = 1,
        #[Required]
        #[Length(min: 4, max: 1600000)]
        public string $chunkBase64 = '',
        public bool $autoActivate = true,
        public bool $syncTiers = true,
    ) {
    }
}
