<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated DTO for unidirectional Control-Plane S2S pack & config distribution
 * (`POST /api/v1/system/asr/sync-pack`, strictly `Panel -> Tier`).
 *
 * @package App\Core\Asr\Application\DTO
 */
final readonly class TinyAsrSystemSyncPackDto
{
    /**
     * @param array<string, mixed> $integrationRecord
     */
    public function __construct(
        #[In(['probe', 'chunk', 'config', 'delete'])]
        public string $operation = 'config',
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(pattern: '/^[a-z0-9._-]+\.(?:tzf|onnx|tpar)\.gz$/i', skipOnEmpty: true)]
        public string $fileName = '',
        #[Regex(pattern: '/^[a-f0-9]{64}$/i', skipOnEmpty: true)]
        public string $sha256 = '',
        #[Number(min: 0, max: 64)]
        public int $chunkIndex = 0,
        #[Number(min: 1, max: 65)]
        public int $totalChunks = 1,
        #[Length(max: 1600000, skipOnEmpty: true)]
        public string $chunkBase64 = '',
        public array $integrationRecord = [],
    ) {
    }
}
