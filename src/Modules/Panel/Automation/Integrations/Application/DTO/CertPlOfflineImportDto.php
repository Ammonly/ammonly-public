<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for offline CERT Polska Warning List (`.txt` / `.json`) payload import.
 */
final readonly class CertPlOfflineImportDto
{
    public function __construct(
        #[Length(max: 10485760)]
        public string $payload = '',
    ) {
    }
}
