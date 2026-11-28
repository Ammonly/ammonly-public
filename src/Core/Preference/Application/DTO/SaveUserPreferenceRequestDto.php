<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/user/preferences`.
 *
 * @package App\Core\Preference\Application\DTO
 */
final readonly class SaveUserPreferenceRequestDto
{
    /**
     * @param string|int|float|bool|array<int|string, mixed>|null $preferenceValue
     * @param string|int|float|bool|array<int|string, mixed>|null $value
     */
    public function __construct(
        #[Data('preference_key')]
        #[Callback(method: 'validatePreferenceKey')]
        public string $preferenceKey = '',
        #[Data('key')]
        public string $key = '',
        #[Data('preference_value')]
        public string|int|float|bool|array|null $preferenceValue = null,
        #[Data('value')]
        public string|int|float|bool|array|null $value = null,
        #[Data('user_id')]
        #[Callback(method: 'validateTargetUserId')]
        public int|string|null $userId = null,
        #[Data('device_fingerprint')]
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $deviceFingerprint = null,
        #[Data('module_name')]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.-]{1,64}$/', skipOnEmpty: true, message: 'Invalid module name.')]
        public ?string $moduleName = null,
        #[Data('entity_type')]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex('/^[a-zA-Z0-9_.-]{1,64}$/', skipOnEmpty: true, message: 'Invalid entity type.')]
        public ?string $entityType = null,
        #[Data('entity_id')]
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $entityId = null,
    ) {
    }

    public function resolvedKey(): string
    {
        $primary = trim($this->preferenceKey);

        return $primary !== '' ? $primary : trim($this->key);
    }

    public function resolvedValue(): mixed
    {
        return $this->preferenceValue ?? $this->value;
    }

    public function resolvedTargetUserId(): ?int
    {
        if ($this->userId === null || $this->userId === '') {
            return null;
        }
        if (is_int($this->userId)) {
            return $this->userId > 0 ? $this->userId : 0;
        }
        $trimmed = trim($this->userId);

        return ctype_digit($trimmed) && (int) $trimmed > 0 ? (int) $trimmed : 0;
    }

    public function toUserPreferenceDto(int $targetUserId): UserPreferenceDTO
    {
        return new UserPreferenceDTO(
            userId: $targetUserId,
            key: $this->resolvedKey(),
            value: $this->resolvedValue(),
            deviceFingerprint: $this->normalizeOptionalString($this->deviceFingerprint),
            moduleName: $this->normalizeOptionalString($this->moduleName),
            entityType: $this->normalizeOptionalString($this->entityType),
            entityId: $this->entityId,
        );
    }

    public function validatePreferenceKey(): Result
    {
        $result = new Result();
        $resolved = $this->resolvedKey();
        if ($resolved === '') {
            $result->addError('Preference key is required.');
        } elseif (preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/', $resolved) !== 1) {
            $result->addError('Preference key contains invalid characters or exceeds 128 characters.');
        }

        return $result;
    }

    public function validateTargetUserId(): Result
    {
        $result = new Result();
        $resolved = $this->resolvedTargetUserId();
        if ($resolved !== null && $resolved <= 0) {
            $result->addError('Invalid target user ID.');
        }

        return $result;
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
