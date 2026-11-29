<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\ModuleBuilder\Application\Service\PhysicalTableDdlBuilder;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\Tier\Application\Validator\TierInputValidator;
use App\Core\Tier\Domain\Model\AppTier;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for creating and updating module definitions via ModuleBuilderApiController.
 *
 * @package App\Core\ModuleBuilder\Application\Dto
 */
#[Callback(method: 'validateBasicDefinition')]
final readonly class SaveModuleRequestDto
{
    private const array ALLOWED_TYPES = ['crud', 'dynamic', 'log'];

    /**
     * @param int|null                                        $id
     * @param array<string, mixed>|string|int|float|bool|null $basic
     * @param array<string, mixed>|string|int|float|bool|null $basicInfo
     * @param array<string, mixed>|string|int|float|bool|null $module
     * @param array<mixed>|string|int|float|bool|null         $sections
     * @param array<mixed>|string|int|float|bool|null         $fields
     * @param array<mixed>|string|int|float|bool|null         $filters
     * @param array<mixed>|string|int|float|bool|null         $relations
     */
    public function __construct(
        public ?int $id = null,
        public array|string|int|float|bool|null $basic = null,
        public array|string|int|float|bool|null $basicInfo = null,
        public array|string|int|float|bool|null $module = null,
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        public string $name = '',
        #[Trim]
        #[Length(max: 120, skipOnEmpty: true)]
        public string $label = '',
        #[In(self::ALLOWED_TYPES, strict: true, skipOnEmpty: true, message: 'Invalid module type.')]
        public string $type = '',
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'], skipOnEmpty: true)]
        public string $tier = '',
        #[Count(max: 50, greaterThanMaxMessage: 'Too many sections defined.', skipOnEmpty: true)]
        #[Callback(method: 'validateItemList')]
        public array|string|int|float|bool|null $sections = [],
        #[Count(max: 250, greaterThanMaxMessage: 'Too many fields defined.', skipOnEmpty: true)]
        #[Callback(method: 'validateItemList')]
        public array|string|int|float|bool|null $fields = [],
        #[Count(max: 50, greaterThanMaxMessage: 'Too many filters defined.', skipOnEmpty: true)]
        #[Callback(method: 'validateItemList')]
        public array|string|int|float|bool|null $filters = [],
        #[Count(max: 50, greaterThanMaxMessage: 'Too many relations defined.', skipOnEmpty: true)]
        #[Callback(method: 'validateItemList')]
        public array|string|int|float|bool|null $relations = [],
    ) {
    }

    /**
     * Validates basic module metadata container and scalar constraints.
     */
    public function validateBasicDefinition(): Result
    {
        $result = new Result();
        foreach (['basic' => $this->basic, 'basic_info' => $this->basicInfo, 'module' => $this->module] as $k => $v) {
            if ($v !== null && !is_array($v)) {
                $result->addError('Must be an object/associative array.', valuePath: [$k]);
            }
        }
        if (!$result->isValid()) {
            return $result;
        }

        $basicData = $this->resolveBasicArray();
        if ($basicData === []) {
            $result->addError('Module definition payload is required.', valuePath: ['basic']);
            return $result;
        }

        $this->validateNameAndLabel($basicData, $result);
        $this->validateBasicMetadataFields($basicData, $result);

        return $result;
    }

    /**
     * Validates that nested collections (sections/fields/filters/relations) are arrays of item arrays.
     */
    public function validateItemList(mixed $value): Result
    {
        $result = new Result();
        if ($value === null) {
            return $result;
        }
        if (!is_array($value)) {
            $result->addError('Collection must be an array.');
            return $result;
        }

        foreach ($value as $idx => $item) {
            if (!is_array($item)) {
                $result->addError('Collection item must be an object/array.', valuePath: [(string) $idx]);
            }
        }

        return $result;
    }

    /**
     * Converts the validated request DTO into the domain ModuleDefinitionDto.
     */
    public function toModuleDefinitionDto(): ModuleDefinitionDto
    {
        return ModuleDefinitionDto::fromArray([
            'id'        => $this->id,
            'basic'     => $this->resolveBasicArray(),
            'sections'  => is_array($this->sections) ? $this->sections : [],
            'fields'    => is_array($this->fields) ? $this->fields : [],
            'filters'   => is_array($this->filters) ? $this->filters : [],
            'relations' => is_array($this->relations) ? $this->relations : [],
        ]);
    }

    /** @param array<string, mixed> $basicData */
    private function validateNameAndLabel(array $basicData, Result $result): void
    {
        $rawName = trim((string) ($basicData['name'] ?? ''));
        $rawLabel = trim((string) ($basicData['label'] ?? ''));
        if ($rawName === '' && $rawLabel === '') {
            $result->addError('Module name and label are required.', valuePath: ['basic', 'name']);
            return;
        }
        if ($rawLabel === '' || strlen($rawLabel) > 120) {
            $result->addError('Module label is required (max 120 characters).', valuePath: ['basic', 'label']);
        }
        $effectiveName = $rawName !== '' ? $rawName : $rawLabel;
        $slug = ModuleBasicInfoDto::sanitizeSlug($effectiveName);
        if (strlen($effectiveName) > 64 || $slug === '' || !SqlIdentifierValidator::isValid($slug)) {
            $result->addError('Valid module machine name is required.', valuePath: ['basic', 'name']);
        }
    }

    /** @param array<string, mixed> $basicData */
    private function validateBasicMetadataFields(array $basicData, Result $result): void
    {
        $type = strtolower(trim((string) ($basicData['type'] ?? '')));
        if ($type !== '' && !in_array($type, self::ALLOWED_TYPES, true)) {
            $result->addError('Invalid module type.', valuePath: ['basic', 'type']);
        }

        $tier = strtolower(trim((string) ($basicData['tier'] ?? '')));
        if ($tier !== '' && AppTier::tryFrom($tier) === null) {
            $result->addError('Invalid target tier.', valuePath: ['basic', 'tier']);
        }

        $table = trim((string) ($basicData['table_name'] ?? $basicData['tableName'] ?? ''));
        if (
            $table !== ''
            && (
                !SqlIdentifierValidator::isValid($table)
                || strlen($table) > PhysicalTableDdlBuilder::MAX_BASE_TABLE_NAME_LENGTH
            )
        ) {
            $result->addError('Invalid or overly long table_name.', valuePath: ['basic', 'table_name']);
        }

        $route = trim((string) ($basicData['route_url'] ?? $basicData['routeUrl'] ?? ''));
        if ($route !== '' && (strlen($route) > 128 || !str_starts_with($route, '/') || str_starts_with($route, '//'))) {
            $result->addError('Invalid module route_url.', valuePath: ['basic', 'route_url']);
        }
    }

    /** @return array<string, mixed> */
    private function resolveBasicArray(): array
    {
        foreach ([$this->basicInfo, $this->basic, $this->module] as $candidate) {
            if (is_array($candidate) && $candidate !== []) {
                return $candidate;
            }
        }

        return array_filter([
            'name'  => $this->name,
            'label' => $this->label,
            'type'  => $this->type,
            'tier'  => $this->tier,
        ], static fn (string $v): bool => $v !== '');
    }
}
