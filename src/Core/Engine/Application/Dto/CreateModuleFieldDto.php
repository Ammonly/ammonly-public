<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for creating a module field.
 *
 * Enforces centralized validation on field keys, labels, uitypes, and relational metadata.
 *
 * @package App\Core\Engine\Application\Dto
 */
final class CreateModuleFieldDto
{
    private const string IDENTIFIER_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';
    private const string RELATION_MODULE_PATTERN = '/^(?:[a-z][a-z0-9_]{0,63}(?:,[a-z][a-z0-9_]{0,63})*'
        . '|\["[a-z][a-z0-9_]{0,63}"(?:,"[a-z][a-z0-9_]{0,63}")*\])$/D';

    #[Required(message: 'Label is required.')]
    #[Length(min: 1, max: 128)]
    public string $label = '';

    #[Regex(
        pattern: self::IDENTIFIER_PATTERN,
        message: 'Invalid field key format. Must start with a lowercase letter and match [a-z0-9_].',
        skipOnEmpty: true
    )]
    public ?string $field_key = null;

    #[Required(message: 'Valid UiType is required.')]
    #[Integer(min: 1, lessThanMinMessage: 'Valid UiType is required.')]
    public int $uitype_id = 0;

    public ?int $section_id = null;
    public ?int $picklist_id = null;

    #[Length(max: 255, skipOnEmpty: true)]
    #[Regex(
        pattern: self::RELATION_MODULE_PATTERN,
        message: 'Invalid relation module identifier.',
        skipOnEmpty: true
    )]
    public ?string $relation_module = null;

    #[Regex(
        pattern: self::IDENTIFIER_PATTERN,
        message: 'Invalid relation table identifier.',
        skipOnEmpty: true
    )]
    public ?string $relation_table = null;

    #[Regex(
        pattern: self::IDENTIFIER_PATTERN,
        message: 'Invalid relation key identifier.',
        skipOnEmpty: true
    )]
    public ?string $relation_key = null;

    #[Length(max: 255, skipOnEmpty: true)]
    public ?string $placeholder = null;

    public ?string $default_value = null;
    public mixed $hidden_views = null;
    public int|string|bool|null $is_mandatory = 0;
    public int|string|bool|null $is_unique = 0;
    public int|string|bool|null $is_quick_create = 0;
    public int|string|bool|null $is_global_search = 0;
    public mixed $composite_fields = null;
    public int|string|bool|null $hide_subfields = 0;
    public mixed $new_picklist_values = null;

    #[Length(max: 255, skipOnEmpty: true)]
    public ?string $new_picklist_name = null;

    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $form_display_mode = null;

    public int|string|bool|null $is_sortable = 1;
    public int|string|bool|null $is_filterable = 1;
    public int|string|bool|null $is_readonly = 0;
    public int|string|bool|null $is_summary = 0;
    public ?int $sort_order = null;

    #[In([0, 1, 2, 3], strict: true, skipOnEmpty: true)]
    public ?int $special_access = 1;

    public function __get(string $name): mixed
    {
        return match ($name) {
            'fieldKey'        => $this->field_key,
            'uitypeId'        => $this->uitype_id,
            'sectionId'       => $this->section_id,
            'picklistId'      => $this->picklist_id,
            'relationModule'  => $this->relation_module,
            'relationTable'   => $this->relation_table,
            'relationKey'     => $this->relation_key,
            'defaultValue'    => $this->default_value,
            'hiddenViews'     => $this->hidden_views,
            'isMandatory'     => $this->is_mandatory,
            'isUnique'        => $this->is_unique,
            'isQuickCreate'   => $this->is_quick_create,
            'isGlobalSearch'  => $this->is_global_search,
            'compositeFields' => $this->composite_fields,
            'hideSubfields'   => $this->hide_subfields,
            'isSortable'      => $this->is_sortable,
            'isFilterable'    => $this->is_filterable,
            'isReadonly'      => $this->is_readonly,
            'isSummary'       => $this->is_summary,
            'sortOrder'       => $this->sort_order,
            'specialAccess'   => $this->special_access,
            default           => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'fieldKey'        => $this->field_key = is_string($value) ? $value : null,
            'uitypeId'        => $this->uitype_id = (int) $value,
            'sectionId'       => $this->section_id = $value !== null ? (int) $value : null,
            'picklistId'      => $this->picklist_id = $value !== null ? (int) $value : null,
            'relationModule'  => $this->relation_module = is_string($value) ? $value : null,
            'relationTable'   => $this->relation_table = is_string($value) ? $value : null,
            'relationKey'     => $this->relation_key = is_string($value) ? $value : null,
            'defaultValue'    => $this->default_value = is_string($value) ? $value : null,
            'hiddenViews'     => $this->hidden_views = $value,
            'isMandatory'     => $this->is_mandatory = $value,
            'isUnique'        => $this->is_unique = $value,
            'isQuickCreate'   => $this->is_quick_create = $value,
            'isGlobalSearch'  => $this->is_global_search = $value,
            'compositeFields' => $this->composite_fields = $value,
            'hideSubfields'   => $this->hide_subfields = $value,
            'isSortable'      => $this->is_sortable = $value,
            'isFilterable'    => $this->is_filterable = $value,
            'isReadonly'      => $this->is_readonly = $value,
            'isSummary'       => $this->is_summary = $value,
            'sortOrder'       => $this->sort_order = $value !== null ? (int) $value : null,
            'specialAccess'   => $this->special_access = $value !== null ? (int) $value : null,
            default           => null,
        };
    }

    /**
     * Converts DTO to array payload expected by ModuleFieldCreationService.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $isSecret = \App\Core\Engine\Domain\Policy\SecretUiTypePolicy::isSecretUiTypeId($this->uitype_id);
        $result = [
            'label'            => $this->label,
            'field_key'        => $this->field_key ?? '',
            'uitype_id'        => $this->uitype_id,
            'section_id'       => $this->section_id,
            'picklist_id'      => $this->picklist_id,
            'relation_module'  => $this->relation_module,
            'relation_table'   => $this->relation_table,
            'relation_key'     => $this->relation_key,
            'placeholder'      => $this->placeholder,
            'default_value'    => $this->default_value,
            'hidden_views'     => $this->hidden_views,
            'is_mandatory'     => !empty($this->is_mandatory) ? 1 : 0,
            'is_unique'        => !empty($this->is_unique) ? 1 : 0,
            'is_quick_create'  => !empty($this->is_quick_create) ? 1 : 0,
            'is_global_search' => (!$isSecret && !empty($this->is_global_search)) ? 1 : 0,
            'composite_fields' => $this->composite_fields,
            'hide_subfields'   => !empty($this->hide_subfields) ? 1 : 0,
            'is_sortable'      => (!$isSecret && !empty($this->is_sortable)) ? 1 : 0,
            'is_filterable'    => (!$isSecret && !empty($this->is_filterable)) ? 1 : 0,
            'is_readonly'      => !empty($this->is_readonly) ? 1 : 0,
            'is_summary'       => !empty($this->is_summary) ? 1 : 0,
            'sort_order'       => $this->sort_order,
            'special_access'   => $this->special_access ?? 1,
        ];
        if ($this->new_picklist_values !== null) {
            $result['new_picklist_values'] = $this->new_picklist_values;
        }
        if ($this->new_picklist_name !== null) {
            $result['new_picklist_name'] = $this->new_picklist_name;
        }
        if ($this->form_display_mode !== null) {
            $result['form_display_mode'] = $this->form_display_mode;
        }

        return $result;
    }
}
