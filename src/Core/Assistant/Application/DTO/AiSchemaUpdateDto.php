<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `PUT /api/v1/integrations/{id}/ai-schema`.
 *
 * @package App\Core\Assistant\Application\DTO
 */
final readonly class AiSchemaUpdateDto
{
    public function __construct(
        #[Length(max: 131072, skipOnEmpty: true)]
        public string $schemaJson = '',
        #[Length(max: 32768, skipOnEmpty: true)]
        public string $hardPolicyJson = '',
        public bool $resetToDefault = false,
    ) {
    }
}
