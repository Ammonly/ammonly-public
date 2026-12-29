<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for importing user-reviewed contacts from the browser extension into `c_mod_contacts_records`.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\DTO
 */
final readonly class BrowserExtensionImportBatchDto
{
    /**
     * @param list<array<string, mixed>> $contacts
     */
    public function __construct(
        #[Required]
        #[Regex(pattern: '/^bext_[a-f\d]{24}$/', message: 'Invalid pairing identifier format.')]
        public string $pairing_id = '',
        #[Required]
        #[Count(
            min: 1,
            max: 50,
            lessThanMinMessage: 'Select at least one contact to import.',
            greaterThanMaxMessage: 'Cannot import more than 50 contacts in a single batch.'
        )]
        public array $contacts = [],
        public bool $purge_after_import = true,
    ) {
    }
}
