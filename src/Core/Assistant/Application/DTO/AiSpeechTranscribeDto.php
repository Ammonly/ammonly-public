<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/ai/speech/transcribe`.
 *
 * Enforces base64 payload ceiling (`<= ~2 MB` decoded audio) and strict audio MIME whitelist.
 *
 * @package App\Core\Assistant\Application\DTO
 */
final readonly class AiSpeechTranscribeDto
{
    public function __construct(
        #[Required]
        #[Length(min: 16, max: 2800000)]
        public string $audioBase64 = '',
        #[Required]
        #[Regex(pattern: '/^audio\/[a-z0-9.+-]{2,40}$/i')]
        public string $mimeType = 'audio/webm',
        public ?int $aiUserId = null,
        #[Length(max: 16, skipOnEmpty: true)]
        public string $locale = 'pl',
    ) {
    }
}
