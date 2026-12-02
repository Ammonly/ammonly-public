<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/access/module-level`.
 *
 * @package App\Core\Access\Application\Dto
 */
final readonly class UpdateModuleAccessLevelDto
{
    public const array ALLOWED_LEVELS = ['public_read', 'public_edit', 'public_delete', 'private'];
    public const array ALLOWED_SCOPES = ['panel', 'helpdesk', 'crm', 'shop', 'admin', 'user', '1', '2', '3', '4'];

    public function __construct(
        #[Data('module_name')]
        #[Trim]
        #[Required(message: 'Field module_name is required.')]
        #[Regex(pattern: '/^[\w.-]{1,64}$/', message: 'Field module_name must be a valid module identifier.')]
        public string $moduleName = '',
        #[Data('access_level')]
        #[Trim]
        #[Required(message: 'Field access_level is required.')]
        #[In(self::ALLOWED_LEVELS, message: 'Field access_level must be a valid access level.')]
        public string $accessLevel = '',
        #[Trim]
        #[Callback([self::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $scope = null,
        #[Trim]
        #[Callback([self::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $tier = null,
        #[Trim]
        #[Callback([self::class, 'validateScope'], skipOnEmpty: true)]
        public ?string $level = null,
    ) {
    }

    /** @return list<string> */
    public static function allowedScopes(): array
    {
        $ids = [1, ...array_values(TierRegistry::workloadPrefixIdMap())];

        return array_values(array_unique([...TierRegistry::names(), 'admin', 'user', ...array_map('strval', $ids)]));
    }

    public static function validateScope(mixed $value): Result
    {
        $result = new Result();
        if (!is_string($value) || !in_array(trim($value), self::allowedScopes(), true)) {
            $result->addError('Invalid tier scope.');
        }

        return $result;
    }

    public function resolveRequestedScope(): ?string
    {
        foreach ([$this->tier, $this->level, $this->scope] as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }
}
