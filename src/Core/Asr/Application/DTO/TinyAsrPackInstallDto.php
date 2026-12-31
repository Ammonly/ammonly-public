<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Each;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated DTO for 1-Click language pack download & activation (`POST /api/v1/integrations/{id}/asr-packs/install`).
 *
 * @package App\Core\Asr\Application\DTO
 */
final readonly class TinyAsrPackInstallDto
{
    /**
     * @param list<string> $languages
     */
    public function __construct(
        #[Each([new Regex(pattern: '/^[a-z]{2,3}$/i')])]
        public array $languages = [],
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(pattern: '/^[a-z0-9._-]+\.(?:tzf|onnx|tpar)\.gz$/i', skipOnEmpty: true)]
        public string $packFile = '',
        public bool $autoActivate = true,
        public bool $syncTiers = true,
    ) {
    }
}
