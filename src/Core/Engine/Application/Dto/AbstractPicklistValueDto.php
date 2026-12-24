<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Abstract Base Data Transfer Object for picklist values.
 *
 * Provides shared fields, Yii3 validation attributes, array hydration,
 * and dual snake_case/camelCase property compatibility.
 *
 * @package App\Core\Engine\Application\Dto
 */
abstract class AbstractPicklistValueDto
{
    public const array ALLOWED_STAGE_CATEGORIES = ['open', 'won', 'lost', 'cancelled', 'on_hold'];

    private const array LOCK_POLICY_PAYLOAD_KEYS = [
        'locksRecordEdit' => true, 'locks_record_edit' => true,
        'isLockIrreversible' => true, 'is_lock_irreversible' => true,
        'requiredTransitionAction' => true, 'required_transition_action' => true,
        'unlockAction' => true, 'unlock_action' => true,
        'lockExemptFields' => true, 'lock_exempt_fields' => true, 'lock_exempt_fields_json' => true,
    ];

    #[Required(message: 'Label is required.')]
    #[Length(min: 1, max: 128)]
    public string $label = '';

    #[Length(max: 128, skipOnEmpty: true)]
    public string $value = '';

    #[Data('short_code')]
    #[Length(max: 32, skipOnEmpty: true)]
    public ?string $shortCode = null;

    #[Length(max: 32, skipOnEmpty: true)]
    public ?string $color = null;

    #[Data('icon_class')]
    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $iconClass = null;

    #[Data('is_default')]
    #[In([0, 1], strict: true)]
    public int $isDefault = 0;

    #[Data('is_editable')]
    #[In([0, 1], strict: true)]
    public int $isEditable = 1;

    #[Data('is_active')]
    #[In([0, 1], strict: true)]
    public int $isActive = 1;

    #[Data('stage_category')]
    #[In(self::ALLOWED_STAGE_CATEGORIES, strict: true, message: 'Invalid stage category.')]
    public string $stageCategory = 'open';

    #[Data('default_probability')]
    #[Integer(min: 0, max: 100, skipOnEmpty: true)]
    public ?int $defaultProbability = null;

    #[Data('sla_max_hours')]
    #[Integer(min: 1, max: 87600, skipOnEmpty: true)]
    public ?int $slaMaxHours = null;

    #[Data('requires_reason_picklist_id')]
    #[Integer(min: 1, skipOnEmpty: true)]
    public ?int $requiresReasonPicklistId = null;

    #[Data('stage_hint')]
    #[Length(max: 500, skipOnEmpty: true)]
    public ?string $stageHint = null;

    #[Data('locks_record_edit')]
    #[In([0, 1], strict: true)]
    public int $locksRecordEdit = 0;

    #[Data('is_lock_irreversible')]
    #[In([0, 1], strict: true)]
    public int $isLockIrreversible = 0;

    #[Data('required_transition_action')]
    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $requiredTransitionAction = null;

    #[Data('unlock_action')]
    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $unlockAction = null;

    /** @var list<string>|null */
    #[Data('lock_exempt_fields')]
    public ?array $lockExemptFields = null;

    #[Data('confirm_lock_policy_change')]
    #[In([0, 1], strict: true)]
    public int $confirmLockPolicyChange = 0;

    public bool $hasLockPolicyInput = false;

    /**
     * Accepts variadic named parameters or array for flexible instantiation.
     *
     * @param mixed ...$params Variadic key-value arguments or single array payload.
     */
    public function __construct(mixed ...$params)
    {
        $payload = count($params) === 1 && isset($params[0]) && is_array($params[0])
            ? $params[0]
            : $params;

        if ($payload !== []) {
            $this->hydratePayload($payload);
        }
    }

    /** @param array<string|int, mixed> $payload */
    protected function hydratePayload(array $payload): void
    {
        if (isset($payload['label']) && is_string($payload['label'])) {
            $this->label = trim($payload['label']);
        }
        if (isset($payload['value']) && is_string($payload['value'])) {
            $this->value = trim($payload['value']);
        }

        $this->hydrateShortCodeAndColor($payload);
        $this->hydrateIconAndFlags($payload);
        $this->hydrateStageMetadata($payload);
    }

    public function isValidStageCategory(): bool
    {
        return in_array($this->stageCategory, self::ALLOWED_STAGE_CATEGORIES, true);
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateStageMetadata(array $payload): void
    {
        $rawCat = $payload['stageCategory'] ?? $payload['stage_category'] ?? null;
        if (is_string($rawCat) && trim($rawCat) !== '') {
            $this->stageCategory = strtolower(trim($rawCat));
        }

        $this->defaultProbability = self::parseProbability(
            $payload['defaultProbability'] ?? $payload['default_probability'] ?? null
        );
        $this->slaMaxHours = self::parsePositiveInt($payload['slaMaxHours'] ?? $payload['sla_max_hours'] ?? null);
        $this->requiresReasonPicklistId = self::parsePositiveInt(
            $payload['requiresReasonPicklistId'] ?? $payload['requires_reason_picklist_id'] ?? null
        );
        $this->stageHint = self::parseStageHint($payload['stageHint'] ?? $payload['stage_hint'] ?? null);
        $this->hydrateLockPolicyMetadata($payload);
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateLockPolicyMetadata(array $payload): void
    {
        $hasLocks = array_key_exists('locksRecordEdit', $payload) || array_key_exists('locks_record_edit', $payload);
        $hasIrrev = array_key_exists('isLockIrreversible', $payload)
            || array_key_exists('is_lock_irreversible', $payload);
        $this->hasLockPolicyInput = array_intersect_key($payload, self::LOCK_POLICY_PAYLOAD_KEYS) !== [];
        if ($hasLocks) {
            $this->locksRecordEdit = !empty($payload['locksRecordEdit'] ?? $payload['locks_record_edit']) ? 1 : 0;
        }
        if ($hasIrrev) {
            $this->isLockIrreversible = !empty(
                $payload['isLockIrreversible'] ?? $payload['is_lock_irreversible']
            ) ? 1 : 0;
        }
        if ($this->isLockIrreversible === 1) {
            $this->locksRecordEdit = 1;
        }
        $this->hydrateLockActionsAndExemptions($payload);
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateLockActionsAndExemptions(array $payload): void
    {
        $rawConfirm = $payload['confirmLockPolicyChange'] ?? $payload['confirm_lock_policy_change'] ?? null;
        if ($rawConfirm !== null) {
            $this->confirmLockPolicyChange = !empty($rawConfirm) ? 1 : 0;
        }
        $this->requiredTransitionAction = self::parseActionCapability(
            $payload['requiredTransitionAction'] ?? $payload['required_transition_action'] ?? null
        );
        $this->unlockAction = self::parseActionCapability(
            $payload['unlockAction'] ?? $payload['unlock_action'] ?? null
        );
        $rawExempt = $payload['lockExemptFields']
            ?? $payload['lock_exempt_fields'] ?? $payload['lock_exempt_fields_json'] ?? null;
        if ($rawExempt !== null) {
            $this->lockExemptFields = self::parseLockExemptFields($rawExempt);
        }
    }

    private static function parseActionCapability(mixed $val): ?string
    {
        if (!is_string($val)) {
            return null;
        }
        $clean = trim($val);

        return ($clean !== '' && preg_match('/^[a-z0-9_.-]{1,64}$/i', $clean) === 1) ? $clean : null;
    }

    /** @return list<string>|null */
    public static function parseLockExemptFields(mixed $val): ?array
    {
        $items = self::extractRawLockExemptTokens($val);
        $valid = [];
        foreach ($items as $item) {
            $key = is_scalar($item) ? trim((string) $item) : '';
            if ($key !== '' && preg_match('/^[a-z][a-z0-9_]{0,63}$/i', $key) === 1) {
                $valid[$key] = $key;
            }
        }

        return $valid !== [] ? array_values($valid) : null;
    }

    /** @return list<mixed> */
    private static function extractRawLockExemptTokens(mixed $val): array
    {
        if (is_array($val)) {
            return array_values($val);
        }
        $trimmed = is_string($val) ? trim($val) : '';
        if ($trimmed === '') {
            return [];
        }
        $decoded = str_starts_with($trimmed, '[') ? json_decode($trimmed, true) : null;
        $split = is_array($decoded) ? array_values($decoded) : preg_split('/[\s,;]+/', $trimmed);

        return is_array($split) ? $split : [];
    }

    public function encodeLockExemptFieldsJson(): ?string
    {
        $normalized = self::parseLockExemptFields($this->lockExemptFields);
        if ($normalized === null || $normalized === []) {
            return null;
        }
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : null;
    }

    private static function parseProbability(mixed $val): ?int
    {
        if ($val === null || $val === '' || !is_numeric($val)) {
            return null;
        }

        return max(0, min(100, (int) $val));
    }

    private static function parsePositiveInt(mixed $val): ?int
    {
        if ($val === null || $val === '' || !is_numeric($val) || (int) $val <= 0) {
            return null;
        }

        return (int) $val;
    }

    private static function parseStageHint(mixed $val): ?string
    {
        if (!is_string($val) || trim($val) === '') {
            return null;
        }

        return mb_substr(trim($val), 0, 500);
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateShortCodeAndColor(array $payload): void
    {
        $rawCode = $payload['shortCode'] ?? $payload['short_code'] ?? null;
        if ($rawCode !== null && is_string($rawCode) && trim($rawCode) !== '') {
            $this->shortCode = trim($rawCode);
        }

        $rawColor = $payload['color'] ?? null;
        if ($rawColor !== null && is_string($rawColor) && trim($rawColor) !== '') {
            $this->color = trim($rawColor);
        }
    }

    /** @param array<string|int, mixed> $payload */
    private function hydrateIconAndFlags(array $payload): void
    {
        $rawIcon = $payload['iconClass'] ?? $payload['icon_class'] ?? null;
        if ($rawIcon !== null && is_string($rawIcon) && trim($rawIcon) !== '') {
            $this->iconClass = trim($rawIcon);
        }

        if (isset($payload['isDefault']) || isset($payload['is_default'])) {
            $this->isDefault = !empty($payload['isDefault'] ?? $payload['is_default']) ? 1 : 0;
        }
        if (isset($payload['isEditable']) || isset($payload['is_editable'])) {
            $this->isEditable = !empty($payload['isEditable'] ?? $payload['is_editable']) ? 1 : 0;
        }
        if (isset($payload['isActive']) || isset($payload['is_active'])) {
            $this->isActive = !empty($payload['isActive'] ?? $payload['is_active']) ? 1 : 0;
        }
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'short_code'                  => $this->shortCode,
            'icon_class'                  => $this->iconClass,
            'is_default'                  => $this->isDefault,
            'is_editable'                 => $this->isEditable,
            'is_active'                   => $this->isActive,
            'stage_category'              => $this->stageCategory,
            'default_probability'         => $this->defaultProbability,
            'sla_max_hours'               => $this->slaMaxHours,
            'requires_reason_picklist_id' => $this->requiresReasonPicklistId,
            'stage_hint'                  => $this->stageHint,
            'locks_record_edit'           => $this->locksRecordEdit,
            'is_lock_irreversible'        => $this->isLockIrreversible,
            'required_transition_action'  => $this->requiredTransitionAction,
            'unlock_action'               => $this->unlockAction,
            'lock_exempt_fields'          => $this->lockExemptFields,
            'lock_exempt_fields_json'     => $this->encodeLockExemptFieldsJson(),
            'confirm_lock_policy_change'  => $this->confirmLockPolicyChange,
            default                       => null,
        };
    }

    public function __set(string $name, mixed $val): void
    {
        if ($name === 'stage_category') {
            $trimmed = is_string($val) ? trim($val) : '';
            $this->stageCategory = $trimmed !== '' ? strtolower($trimmed) : 'open';
            return;
        }
        match ($name) {
            'short_code'                  => $this->shortCode = self::parseTrimmedNullable($val),
            'icon_class'                  => $this->iconClass = self::parseTrimmedNullable($val),
            'is_default'                  => $this->isDefault = !empty($val) ? 1 : 0,
            'is_editable'                 => $this->isEditable = !empty($val) ? 1 : 0,
            'is_active'                   => $this->isActive = !empty($val) ? 1 : 0,
            'default_probability'         => $this->defaultProbability = self::parseProbability($val),
            'sla_max_hours'               => $this->slaMaxHours = self::parsePositiveInt($val),
            'requires_reason_picklist_id' => $this->requiresReasonPicklistId = self::parsePositiveInt($val),
            'stage_hint'                  => $this->stageHint = self::parseStageHint($val),
            'locks_record_edit'           => $this->locksRecordEdit = !empty($val) ? 1 : 0,
            'is_lock_irreversible'        => $this->isLockIrreversible = !empty($val) ? 1 : 0,
            'required_transition_action'  => $this->requiredTransitionAction = self::parseActionCapability($val),
            'unlock_action'               => $this->unlockAction = self::parseActionCapability($val),
            'lock_exempt_fields',
            'lock_exempt_fields_json'     => $this->lockExemptFields = self::parseLockExemptFields($val),
            'confirm_lock_policy_change'  => $this->confirmLockPolicyChange = !empty($val) ? 1 : 0,
            default                       => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, [
            'short_code', 'icon_class', 'is_default', 'is_editable', 'is_active',
            'stage_category', 'default_probability', 'sla_max_hours', 'requires_reason_picklist_id', 'stage_hint',
            'locks_record_edit', 'is_lock_irreversible', 'required_transition_action', 'unlock_action',
            'lock_exempt_fields', 'lock_exempt_fields_json', 'confirm_lock_policy_change',
            'shortCode', 'iconClass', 'isDefault', 'isEditable', 'isActive',
            'stageCategory', 'defaultProbability', 'slaMaxHours', 'requiresReasonPicklistId', 'stageHint',
            'locksRecordEdit', 'isLockIrreversible', 'requiredTransitionAction', 'unlockAction', 'lockExemptFields',
            'confirmLockPolicyChange',
        ], true);
    }

    private static function parseTrimmedNullable(mixed $val): ?string
    {
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }
}
