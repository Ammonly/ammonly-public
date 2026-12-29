<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO requesting a server-signed `EXT_PURGE` command to wipe imported or all queued items
 * from the paired browser extension's encrypted storage.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\DTO
 */
final readonly class BrowserExtensionPurgeRequestDto
{
    /**
     * @param list<string> $client_item_ids
     */
    public function __construct(
        #[Required]
        #[Regex(pattern: '/^bext_[a-f\d]{24}$/', message: 'Invalid pairing identifier format.')]
        public string $pairing_id = '',
        #[Required]
        #[In(['all', 'selected'], message: 'Purge mode must be either "all" or "selected".')]
        public string $mode = 'all',
        #[Count(max: 200, greaterThanMaxMessage: 'Too many item identifiers in purge request.')]
        public array $client_item_ids = [],
    ) {
    }
}
