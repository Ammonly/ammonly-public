<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\SyncProfiles\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for adding a synchronized module pair in Sync Studio.
 *
 * @package App\Modules\Panel\Automation\SyncProfiles\Application\DTO
 */
final readonly class AddSyncModulePairRequestDto
{
    public function __construct(
        #[Length(min: 1, max: 64)]
        #[Regex('/^[a-z0-9_]+$/')]
        public string $sourceModule = 'tickets',
        #[Length(min: 0, max: 64)]
        #[Regex('/^[a-z0-9_]*$/')]
        public string $targetModule = '',
        #[In(['bidirectional', 'source_to_target', 'target_to_source', 'workspace_to_cms', 'cms_to_workspace'])]
        public string $direction = 'bidirectional',
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'])]
        public string $sourceTier = 'workspace',
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'])]
        public string $targetTier = 'cms',
    ) {
    }
}
