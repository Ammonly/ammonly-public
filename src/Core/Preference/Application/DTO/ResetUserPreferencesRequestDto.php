<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `DELETE /api/v1/user/preferences`.
 *
 * @package App\Core\Preference\Application\DTO
 */
final readonly class ResetUserPreferencesRequestDto
{
    public function __construct(
        #[Data('device')]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $device = null,
        #[Data('module')]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.-]{1,64}$/', skipOnEmpty: true, message: 'Invalid module name.')]
        public ?string $module = null,
        #[Data('entity_type')]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.-]{1,64}$/', skipOnEmpty: true, message: 'Invalid entity type.')]
        public ?string $entityType = null,
        #[Data('entity_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $entityId = null,
        #[Data('key')]
        #[Length(max: 128, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.:-]{1,128}$/', skipOnEmpty: true, message: 'Invalid preference key.')]
        public ?string $key = null,
    ) {
    }

    public function toScope(int $userId): PreferenceScope
    {
        return new PreferenceScope(
            userId: $userId,
            deviceFingerprint: $this->normalizeOptionalString($this->device),
            moduleName: $this->normalizeOptionalString($this->module),
            entityType: $this->normalizeOptionalString($this->entityType),
            entityId: $this->entityId,
        );
    }

    public function resolvedKey(): ?string
    {
        return $this->normalizeOptionalString($this->key);
    }

    private function normalizeOptionalString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
