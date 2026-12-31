<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical integer-backed catalog of all 55 system UITypes (`1001..9001`).
 *
 * Centralizes UIType numeric identifiers, canonical snake_case slugs, default SQL column types,
 * and pure domain classification predicates so engine, validator, OpenAPI, AI schema, and module
 * builder layers never scatter raw integer literals or ghost UIType ranges.
 */
enum UiTypeId: int
{
    case StringInput = 1001;
    case TextArea = 1002;
    case EmailInput = 1003;
    case IpAddress = 1004;
    case Autonumber = 1005;
    case PhoneInput = 1006;
    case UrlInput = 1007;
    case PasswordInput = 1008;
    case VirtualComposite = 1010;
    case EditorFullscreen = 1019;
    case QrCode = 1020;
    case EncryptedString = 1030;

    case IntegerNumber = 2001;
    case DecimalNumber = 2002;
    case BigIntNumber = 2003;

    case CurrencyAmount = 3001;

    case DatePicker = 4001;
    case DateTimePicker = 4002;

    case BooleanToggle = 5001;
    case Favorite = 5002;
    case Pin = 5003;
    case SuperuserToggle = 5004;

    case SingleSelect = 6001;
    case IconPicker = 6002;
    case FieldsSelector = 6003;
    case FieldSortSelector = 6004;
    case ColorPicker = 6005;
    case Timezone = 6006;
    case ReminderBuilder = 6007;
    case EventRecurrence = 6008;
    case TreeSelect = 6009;
    case SpecialAccess = 6010;
    case MultiDomain = 6011;
    case AvatarPicker = 6012;
    case Tags = 6013;
    case BusinessHoursSchedule = 6014;
    case MultiSelect = 6015;
    case CountryPicker = 6016;

    case EntityReference = 7001;
    case Autocomplete = 7002;
    case ModuleReference = 7003;
    case UserReference = 7004;
    case Relation1mPicklist = 7005;
    case EventAttendees = 7006;
    case Relation1m = 7007;
    case RelationPolymorphic = 7008;
    case SharedEmails = 7009;
    case RelationMmBadges = 7010;
    case VirtualRelationOmnibox = 7011;
    case CounterpartyRoles = 7012;

    case BadgeStatus = 8001;
    case JsonDisplay = 8002;
    case MultiImage = 8003;
    case SlaCountdownBadge = 8004;

    case StarRating = 9001;

    private const array SLUG_MAP = [
        self::StringInput->value            => 'string_input',
        self::TextArea->value               => 'text_area',
        self::EmailInput->value             => 'email_input',
        self::IpAddress->value              => 'ip_address',
        self::Autonumber->value             => 'autonumber',
        self::PhoneInput->value             => 'phone_input',
        self::UrlInput->value               => 'url_input',
        self::PasswordInput->value          => 'password_input',
        self::VirtualComposite->value       => 'virtual_composite',
        self::EditorFullscreen->value       => 'editor_fullscreen',
        self::QrCode->value                 => 'qrcode',
        self::EncryptedString->value        => 'encrypted_string',
        self::IntegerNumber->value          => 'integer_number',
        self::DecimalNumber->value          => 'decimal_number',
        self::BigIntNumber->value           => 'bigint_number',
        self::CurrencyAmount->value         => 'currency_amount',
        self::DatePicker->value             => 'date_picker',
        self::DateTimePicker->value         => 'datetime_picker',
        self::BooleanToggle->value          => 'boolean_toggle',
        self::Favorite->value               => 'favorite',
        self::Pin->value                    => 'pin',
        self::SuperuserToggle->value        => 'superuser_toggle',
        self::SingleSelect->value           => 'single_select',
        self::IconPicker->value             => 'icon_picker',
        self::FieldsSelector->value         => 'fields_selector',
        self::FieldSortSelector->value      => 'field_sort_selector',
        self::ColorPicker->value            => 'color_picker',
        self::Timezone->value               => 'timezone',
        self::ReminderBuilder->value        => 'reminder_builder',
        self::EventRecurrence->value        => 'event_recurrence',
        self::TreeSelect->value             => 'tree_select',
        self::SpecialAccess->value          => 'special_access',
        self::MultiDomain->value            => 'multi_domain',
        self::AvatarPicker->value           => 'avatar_picker',
        self::Tags->value                   => 'tags',
        self::BusinessHoursSchedule->value  => 'business_hours_schedule',
        self::MultiSelect->value            => 'multi_select',
        self::CountryPicker->value          => 'country_picker',
        self::EntityReference->value        => 'entity_reference',
        self::Autocomplete->value           => 'autocomplete',
        self::ModuleReference->value        => 'module_reference',
        self::UserReference->value          => 'user_reference',
        self::Relation1mPicklist->value     => 'relation_1m_picklist',
        self::EventAttendees->value         => 'event_attendees',
        self::Relation1m->value             => 'relation_1m',
        self::RelationPolymorphic->value    => 'relation_polymorphic',
        self::SharedEmails->value           => 'shared_emails',
        self::RelationMmBadges->value       => 'relation_mm_badges',
        self::VirtualRelationOmnibox->value => 'virtual_relation_omnibox',
        self::CounterpartyRoles->value      => 'counterparty_roles',
        self::BadgeStatus->value            => 'badge_status',
        self::JsonDisplay->value            => 'json_display',
        self::MultiImage->value             => 'multi_image',
        self::SlaCountdownBadge->value      => 'sla_countdown_badge',
        self::StarRating->value             => 'star_rating',
    ];

    private const array ALIAS_TO_ID = [
        'string' => 1001, 'text' => 1001, 'string_text' => 1001,
        'textarea' => 1002, 'textarea_editor' => 1002,
        'email' => 1003,
        'prefix_number' => 1005,
        'phone' => 1006, 'tel' => 1006,
        'url' => 1007, 'website' => 1007,
        'password' => 1008, 'secret_input' => 1008,
        'composite_field' => 1010,
        'zen_editor' => 1019, 'wysiwyg' => 1019,
        'qr_code' => 1020,
        'encrypted' => 1030, 'encrypted_text' => 1030,
        'int' => 2001, 'integer' => 2001, 'id' => 2001,
        'decimal' => 2002, 'percentage' => 2002, 'percent' => 2002,
        'bigint' => 2003,
        'currency' => 3001, 'currency_input' => 3001,
        'date' => 4001,
        'datetime' => 4002,
        'boolean' => 5001, 'toggle' => 5001, 'checkbox' => 5001,
        'pinned' => 5003,
        'picklist' => 6001, 'select' => 6001,
        'multi_field_select' => 6003,
        'field_select' => 6004,
        'color' => 6005,
        'tree_categories' => 6009, 'hierarchical_tree' => 6009,
        'record_status' => 6010,
        'domains_input' => 6011,
        'avatar_photo_picker' => 6012,
        'country' => 6016, 'iso_country' => 6016,
        'entity_relation' => 7001, 'reference' => 7001, 'relation' => 7001, 'relation_select' => 7001,
        'lookup' => 7002,
        'module_relation' => 7003,
        'relation_user' => 7004, 'user' => 7004, 'owner' => 7004,
        'json' => 8002, 'json_editor' => 8002, 'json_array' => 8002,
        'images_gallery' => 8003,
        'rating' => 9001,
    ];

    public function slug(): string
    {
        return self::SLUG_MAP[$this->value];
    }

    public static function tryFromSlugOrCode(int|string|null $raw): ?self
    {
        if (is_int($raw)) {
            return self::tryFrom($raw);
        }
        $clean = is_string($raw) ? strtolower(trim($raw)) : '';
        if ($clean === '') {
            return null;
        }
        if (ctype_digit($clean)) {
            $id = (int) $clean;
        } else {
            $slugId = array_search($clean, self::SLUG_MAP, true);
            $id = is_int($slugId) ? $slugId : (self::ALIAS_TO_ID[$clean] ?? 0);
        }

        return $id > 0 ? self::tryFrom($id) : null;
    }

    public function defaultSqlType(): string
    {
        return match ($this) {
            self::TextArea, self::EncryptedString, self::MultiDomain, self::Tags, self::BusinessHoursSchedule => 'TEXT',
            self::EmailInput, self::RelationPolymorphic => 'VARCHAR(128)',
            self::IpAddress => 'VARCHAR(45)',
            self::Autonumber, self::PhoneInput, self::SingleSelect,
            self::IconPicker, self::FieldSortSelector, self::Timezone, self::CountryPicker => 'VARCHAR(64)',
            self::VirtualComposite, self::QrCode, self::VirtualRelationOmnibox => 'VARCHAR(500)',
            self::EditorFullscreen => 'MEDIUMTEXT',
            self::IntegerNumber => 'INT',
            self::DecimalNumber => 'DECIMAL(12,4)',
            self::BigIntNumber => 'BIGINT UNSIGNED',
            self::CurrencyAmount => 'DECIMAL(15,2)',
            self::DatePicker => 'DATE',
            self::DateTimePicker, self::SlaCountdownBadge => 'DATETIME',
            self::BooleanToggle, self::Favorite, self::Pin, self::SuperuserToggle => 'TINYINT(1)',
            self::SpecialAccess, self::StarRating => 'TINYINT UNSIGNED',
            self::ColorPicker, self::BadgeStatus => 'VARCHAR(32)',
            self::FieldsSelector, self::ReminderBuilder, self::TreeSelect, self::MultiSelect,
            self::EventAttendees, self::SharedEmails, self::JsonDisplay, self::MultiImage => 'JSON',
            self::EntityReference, self::Autocomplete, self::ModuleReference, self::UserReference,
            self::Relation1mPicklist, self::Relation1m, self::CounterpartyRoles => 'INT UNSIGNED',
            default => 'VARCHAR(255)',
        };
    }

    public function isPhysicalColumn(): bool
    {
        return !in_array($this, [
            self::VirtualComposite,
            self::Favorite,
            self::RelationMmBadges,
            self::VirtualRelationOmnibox,
        ], true);
    }

    public function isTemporal(): bool
    {
        return in_array($this, [self::DatePicker, self::DateTimePicker, self::SlaCountdownBadge], true);
    }

    public function isPicklist(): bool
    {
        return in_array($this, [
            self::SingleSelect,
            self::SpecialAccess,
            self::MultiSelect,
            self::Relation1mPicklist,
            self::BadgeStatus,
        ], true);
    }

    public function isMultiSelect(): bool
    {
        return in_array($this, [
            self::FieldsSelector,
            self::TreeSelect,
            self::MultiDomain,
            self::Tags,
            self::MultiSelect,
            self::RelationMmBadges,
        ], true);
    }

    public function isRelational(): bool
    {
        return $this->value >= self::EntityReference->value && $this->value <= self::CounterpartyRoles->value;
    }

    public function isForeignKeyRelation(): bool
    {
        return in_array($this, [
            self::EntityReference,
            self::Autocomplete,
            self::ModuleReference,
            self::UserReference,
            self::Relation1mPicklist,
            self::Relation1m,
            self::CounterpartyRoles,
        ], true);
    }

    public function isNumeric(): bool
    {
        return in_array($this, [
            self::IntegerNumber,
            self::DecimalNumber,
            self::BigIntNumber,
            self::CurrencyAmount,
            self::StarRating,
        ], true);
    }

    public function isBoolean(): bool
    {
        return in_array($this, [
            self::BooleanToggle,
            self::Favorite,
            self::Pin,
            self::SuperuserToggle,
        ], true);
    }

    public function isSecret(): bool
    {
        return $this === self::PasswordInput || $this === self::EncryptedString;
    }

    public function isStructuredJson(): bool
    {
        return in_array($this, [
            self::FieldsSelector,
            self::ReminderBuilder,
            self::TreeSelect,
            self::MultiSelect,
            self::EventAttendees,
            self::SharedEmails,
            self::JsonDisplay,
            self::MultiImage,
        ], true);
    }
}
