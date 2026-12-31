<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Each;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated DTO for updating TinyASR enabled languages, default language, UI surfaces, and status
 * (`PUT /api/v1/integrations/{id}/asr-config`).
 *
 * @package App\Core\Asr\Application\DTO
 */
final readonly class TinyAsrConfigUpdateDto
{
    /**
     * @param list<string> $enabledLanguages
     */
    public function __construct(
        #[Each([new Regex(pattern: '/^[a-z]{2,3}$/i')])]
        public array $enabledLanguages = [],
        #[Regex(pattern: '/^[a-z]{2,3}$/i', skipOnEmpty: true)]
        public string $defaultLanguage = 'en',
        #[In(['active', 'inactive'])]
        public string $status = 'active',
        #[Length(max: 120, skipOnEmpty: true)]
        #[Regex(pattern: '/^[a-z0-9,_-]+$/i', skipOnEmpty: true)]
        public string $targetTiers = 'panel,workspace,cms',
        public bool $cmsGuestForms = false,
        public bool $formInputs = true,
        public bool $textareasAndNotes = true,
        public bool $richEditorsAndMail = true,
        public bool $chatAndInquiries = true,
        public bool $syncTiers = true,
    ) {
    }
}
