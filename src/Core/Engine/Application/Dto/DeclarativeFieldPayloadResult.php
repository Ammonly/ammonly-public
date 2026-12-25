<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable result of normalizing and validating a non-CRUD / plugin payload through
 * the central `UIType` + `SmartPatternEngine` pipeline (`#622`).
 *
 * @package App\Core\Engine\Application\Dto
 */
final readonly class DeclarativeFieldPayloadResult
{
    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $errors
     */
    public function __construct(
        public bool $isValid,
        public array $data,
        public array $errors = [],
    ) {
    }
}
