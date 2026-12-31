<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;

/**
 * Raw metadata catalog definitions for all 55 canonical system UiTypes (`1001..9001`).
 *
 * @package App\Core\ModuleBuilder\Domain\Service
 */
final class UiTypeCatalogDefinitions
{
    private const string V500 = 'VARCHAR(500)';
    private const string V255 = 'VARCHAR(255)';
    private const string V128 = 'VARCHAR(128)';
    private const string V64 = 'VARCHAR(64)';
    private const string V32 = 'VARCHAR(32)';
    private const string INT_U = 'INT UNSIGNED';
    private const string TINY1 = 'TINYINT(1)';
    private const string ICON_SHIELD = 'bi bi-shield-lock';
    private const string PH_SELECT = 'Select...';

    private const array CATEGORY_LABELS = [
        'textual'    => 'Textual',
        'numeric'    => 'Numbers & Currencies',
        'date_time'  => 'Date & Time',
        'boolean'    => 'Boolean',
        'security'   => 'Security',
        'selection'  => 'Picklists & Selections',
        'relational' => 'Module Relations',
        'display'    => 'Display & Media',
        'composite'  => 'Composite Fields',
    ];

    /**
     * Returns full catalog definitions array covering all 55 canonical UiTypes.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getCatalog(): array
    {
        return array_merge(
            self::getTextualAndCompositeDefinitions(),
            self::getNumericAndDateDefinitions(),
            self::getBooleanAndSecurityDefinitions(),
            self::getSelectionDefinitions(),
            self::getRelationalAndDisplayDefinitions()
        );
    }

    /**
     * @param array{id: int, cat: string, icon: string, sql?: string} $meta
     * @return array<string, mixed>
     */
    private static function entry(
        array $meta,
        string $name,
        string $label,
        string $desc,
        ?string $placeholder = null
    ): array {
        $uiType = UiTypeId::from($meta['id']);

        return [
            'id'                   => $uiType->value,
            'category'             => $meta['cat'],
            'category_label'       => self::CATEGORY_LABELS[$meta['cat']] ?? $meta['cat'],
            'name'                 => $name,
            'label'                => $label,
            'icon'                 => $meta['icon'],
            'sql_type'             => $meta['sql'] ?? $uiType->defaultSqlType(),
            'description'          => $desc,
            'default_placeholder'  => $placeholder,
            'supports_placeholder' => $placeholder !== null,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function getTextualAndCompositeDefinitions(): array
    {
        return [
            'string_input' => self::entry(
                ['id' => 1001, 'cat' => 'textual', 'icon' => 'bi bi-fonts', 'sql' => self::V255],
                'string_input', 'Short Text', 'Single-line text input up to 255 characters', 'Enter text...'
            ),
            'text_area' => self::entry(
                ['id' => 1002, 'cat' => 'textual', 'icon' => 'bi bi-textarea-resize', 'sql' => 'TEXT'],
                'text_area', 'Multi-line Text / Notes', 'Longer description or notes', 'Enter description...'
            ),
            'email_input' => self::entry(
                ['id' => 1003, 'cat' => 'textual', 'icon' => 'bi bi-envelope', 'sql' => self::V128],
                'email_input', 'Email Address', 'Email address with format validation', 'user@example.com'
            ),
            'ip_address' => self::entry(
                ['id' => 1004, 'cat' => 'textual', 'icon' => 'bi bi-hdd-network', 'sql' => 'VARCHAR(45)'],
                'ip_address', 'IP Address', 'IPv4 or IPv6 network address field', '192.0.2.1'
            ),
            'autonumber' => self::entry(
                ['id' => 1005, 'cat' => 'textual', 'icon' => 'bi bi-hash', 'sql' => self::V64],
                'autonumber', 'Auto-numbering', 'Automatic identifier with prefix', 'PREFIX-{YYYY}-{0000}'
            ),
            'phone_input' => self::entry(
                ['id' => 1006, 'cat' => 'textual', 'icon' => 'bi bi-telephone', 'sql' => self::V64],
                'phone_input', 'Phone Number', 'Phone number with international prefix', '+1 555 010 9999'
            ),
            'url_input' => self::entry(
                ['id' => 1007, 'cat' => 'textual', 'icon' => 'bi bi-link-45deg', 'sql' => self::V255],
                'url_input', 'Website URL / Link', 'Website URL with automatic https://', 'https://example.com'
            ),
            'password_input' => self::entry(
                ['id' => 1008, 'cat' => 'textual', 'icon' => 'bi bi-key-fill', 'sql' => self::V255],
                'password_input', 'Password / Secret Input', 'Encrypted password and secret field', 'Enter secret...'
            ),
            'virtual_composite' => self::entry(
                ['id' => 1010, 'cat' => 'composite', 'icon' => 'bi bi-layers', 'sql' => self::V500],
                'virtual_composite', 'Virtual Composite Field', 'Virtual composite field concatenating subfields'
            ),
            'editor_fullscreen' => self::entry(
                ['id' => 1019, 'cat' => 'textual', 'icon' => 'bi bi-file-earmark-richtext', 'sql' => 'MEDIUMTEXT'],
                'editor_fullscreen', 'Rich Text Editor (WYSIWYG)', 'Rich text WYSIWYG editor', 'Enter content...'
            ),
            'qrcode' => self::entry(
                ['id' => 1020, 'cat' => 'display', 'icon' => 'bi bi-qr-code', 'sql' => self::V500],
                'qrcode', 'QR Code Generator', 'Visual QR Code vector generator', 'https://example.com'
            ),
            'encrypted_string' => self::entry(
                ['id' => 1030, 'cat' => 'security', 'icon' => self::ICON_SHIELD, 'sql' => 'TEXT'],
                'encrypted_string', 'Encrypted Text (AES-256-GCM)', 'AES-256-GCM encrypted string', 'Enter secret...'
            ),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function getNumericAndDateDefinitions(): array
    {
        return [
            'integer_number' => self::entry(
                ['id' => 2001, 'cat' => 'numeric', 'icon' => 'bi bi-123', 'sql' => 'INT'],
                'integer_number', 'Integer Number', 'Whole integer value (quantity, units, years)', '0'
            ),
            'decimal_number' => self::entry(
                ['id' => 2002, 'cat' => 'numeric', 'icon' => 'bi bi-percent', 'sql' => 'DECIMAL(12,4)'],
                'decimal_number', 'Decimal Number', 'Fractional value, measures, or percentage rates', '0.00'
            ),
            'bigint_number' => self::entry(
                ['id' => 2003, 'cat' => 'numeric', 'icon' => 'bi bi-hash', 'sql' => 'BIGINT UNSIGNED'],
                'bigint_number', 'Big Integer (BIGINT)', 'Large 64-bit integer for high-capacity counters', '0'
            ),
            'currency_amount' => self::entry(
                ['id' => 3001, 'cat' => 'numeric', 'icon' => 'bi bi-cash-coin', 'sql' => 'DECIMAL(15,2)'],
                'currency_amount', 'Currency Amount', 'Financial monetary amount with 2 decimal places', '0.00'
            ),
            'date_picker' => self::entry(
                ['id' => 4001, 'cat' => 'date_time', 'icon' => 'bi bi-calendar-event', 'sql' => 'DATE'],
                'date_picker', 'Date Picker (Calendar)', 'Date in YYYY-MM-DD format', 'YYYY-MM-DD'
            ),
            'datetime_picker' => self::entry(
                ['id' => 4002, 'cat' => 'date_time', 'icon' => 'bi bi-calendar2-week', 'sql' => 'DATETIME'],
                'datetime_picker', 'Date & Time', 'Timestamp (YYYY-MM-DD HH:MM:SS)', 'YYYY-MM-DD HH:MM:SS'
            ),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function getBooleanAndSecurityDefinitions(): array
    {
        return [
            'boolean_toggle' => self::entry(
                ['id' => 5001, 'cat' => 'boolean', 'icon' => 'bi bi-toggle-on', 'sql' => self::TINY1],
                'boolean_toggle', 'Yes / No Toggle', 'Two-state boolean toggle (1 = Yes, 0 = No)'
            ),
            'favorite' => self::entry(
                ['id' => 5002, 'cat' => 'boolean', 'icon' => 'bi bi-star', 'sql' => self::TINY1],
                'favorite', 'Favorite (Star)', 'Per-user interactive favorite star toggle'
            ),
            'pin' => self::entry(
                ['id' => 5003, 'cat' => 'boolean', 'icon' => 'bi bi-pin-angle', 'sql' => self::TINY1],
                'pin', 'Pinned (Record Pin)', 'Shared interactive record pin toggle'
            ),
            'superuser_toggle' => self::entry(
                ['id' => 5004, 'cat' => 'security', 'icon' => self::ICON_SHIELD, 'sql' => self::TINY1],
                'superuser_toggle', 'Superuser', 'Superuser privilege with self-revocation protection'
            ),
            'special_access' => self::entry(
                ['id' => 6010, 'cat' => 'security', 'icon' => self::ICON_SHIELD, 'sql' => 'TINYINT UNSIGNED'],
                'special_access', 'Special Access', 'Unified record lifecycle state (1=Available..3=Deleted)'
            ),
            'star_rating' => self::entry(
                ['id' => 9001, 'cat' => 'boolean', 'icon' => 'bi bi-star-fill', 'sql' => 'TINYINT UNSIGNED'],
                'star_rating', 'Star Rating (1-5)', 'Interactive rating scale from 1 to 5 stars'
            ),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function getSelectionDefinitions(): array
    {
        return [
            'single_select' => self::entry(
                ['id' => 6001, 'cat' => 'selection', 'icon' => 'bi bi-ui-radios', 'sql' => self::V64],
                'single_select', 'Dropdown Select', 'Single-choice dropdown menu from picklist'
            ),
            'icon_picker' => self::entry(
                ['id' => 6002, 'cat' => 'selection', 'icon' => 'bi bi-palette', 'sql' => self::V64],
                'icon_picker', 'Icon Picker', 'Visual Bootstrap Icons selector with live preview'
            ),
            'fields_selector' => self::entry(
                ['id' => 6003, 'cat' => 'selection', 'icon' => 'bi bi-list-columns', 'sql' => 'JSON'],
                'fields_selector', 'Field Columns Selector', 'Visual field and column ordering widget'
            ),
            'field_sort_selector' => self::entry(
                ['id' => 6004, 'cat' => 'selection', 'icon' => 'bi bi-sort-alpha-down', 'sql' => self::V64],
                'field_sort_selector', 'Field Sort Selector', 'Dynamic single field selector from module schema'
            ),
            'color_picker' => self::entry(
                ['id' => 6005, 'cat' => 'selection', 'icon' => 'bi bi-palette', 'sql' => self::V32],
                'color_picker', 'Color Picker', 'Color or theme token selector'
            ),
            'timezone' => self::entry(
                ['id' => 6006, 'cat' => 'selection', 'icon' => 'bi bi-globe-americas', 'sql' => self::V64],
                'timezone', 'Timezone Selector', 'Standard IANA timezone dropdown selector', 'UTC'
            ),
            'reminder_builder' => self::entry(
                ['id' => 6007, 'cat' => 'selection', 'icon' => 'bi bi-bell', 'sql' => 'JSON'],
                'reminder_builder', 'Reminder Builder', 'Dynamic multi-rule notification reminder builder'
            ),
            'event_recurrence' => self::entry(
                ['id' => 6008, 'cat' => 'selection', 'icon' => 'bi bi-arrow-repeat', 'sql' => self::V255],
                'event_recurrence', 'Event Recurrence Rule', 'RFC 5545 iCalendar recurrence rule', 'FREQ=WEEKLY'
            ),
            'tree_select' => self::entry(
                ['id' => 6009, 'cat' => 'selection', 'icon' => 'bi bi-diagram-2', 'sql' => 'JSON'],
                'tree_select', 'Hierarchical Tree Select', 'Hierarchical category multi-select tree'
            ),
            'multi_domain' => self::entry(
                ['id' => 6011, 'cat' => 'selection', 'icon' => 'bi bi-globe2', 'sql' => 'TEXT'],
                'multi_domain', 'Internet Domains', 'Multi-domain selector with FQDN validation', 'example.com'
            ),
            'avatar_picker' => self::entry(
                ['id' => 6012, 'cat' => 'selection', 'icon' => 'bi bi-person-circle', 'sql' => self::V255],
                'avatar_picker', 'Avatar / Photo Picker', 'Choose an avatar from SVG library or upload a photo'
            ),
            'tags' => self::entry(
                ['id' => 6013, 'cat' => 'selection', 'icon' => 'bi bi-tags', 'sql' => 'TEXT'],
                'tags', 'Tags', 'User-extensible tags with inline creation', 'Add tag (e.g. VIP)...'
            ),
            'business_hours_schedule' => self::entry(
                ['id' => 6014, 'cat' => 'selection', 'icon' => 'bi bi-clock-history', 'sql' => 'TEXT'],
                'business_hours_schedule', 'Business Hours & SLA Schedule', 'Interactive working hours matrix'
            ),
            'multi_select' => self::entry(
                ['id' => 6015, 'cat' => 'selection', 'icon' => 'bi bi-ui-checks', 'sql' => 'JSON'],
                'multi_select', 'Multi-Select Picklist', 'Multi-choice dropdown menu bound to a picklist'
            ),
            'country_picker' => self::entry(
                ['id' => 6016, 'cat' => 'selection', 'icon' => 'bi bi-flag', 'sql' => self::V64],
                'country_picker',
                'Country Selector (ISO + Flag)',
                'ISO 3166-1 alpha-2 country dictionary selector with SVG flag preview'
            ),
            'badge_status' => self::entry(
                ['id' => 8001, 'cat' => 'selection', 'icon' => 'bi bi-patch-check', 'sql' => self::V32],
                'badge_status', 'Color Badge Status', 'Colored record status badge with visual mapping'
            ),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function getRelationalAndDisplayDefinitions(): array
    {
        return [
            'entity_reference' => self::entry(
                ['id' => 7001, 'cat' => 'relational', 'icon' => 'bi bi-link-45deg', 'sql' => self::INT_U],
                'entity_reference', 'Entity Reference (FK)', 'Foreign key reference to another module', self::PH_SELECT
            ),
            'autocomplete' => self::entry(
                ['id' => 7002, 'cat' => 'relational', 'icon' => 'bi bi-search', 'sql' => self::INT_U],
                'autocomplete', 'Autocomplete Entity Search', 'Asynchronous live-search FK reference', 'Search...'
            ),
            'module_reference' => self::entry(
                ['id' => 7003, 'cat' => 'relational', 'icon' => 'bi bi-boxes', 'sql' => self::INT_U],
                'module_reference', 'Module Reference', 'Relational selector referencing modules', self::PH_SELECT
            ),
            'user_reference' => self::entry(
                ['id' => 7004, 'cat' => 'relational', 'icon' => 'bi bi-person-badge', 'sql' => self::INT_U],
                'user_reference', 'User / Owner', 'Assign an owner or responsible user account', 'Select user...'
            ),
            'relation_1m_picklist' => self::entry(
                ['id' => 7005, 'cat' => 'relational', 'icon' => 'bi bi-bookmark-star', 'sql' => self::INT_U],
                'relation_1m_picklist', '1:M Picklist Relation', '1:M relational selector linking to picklists'
            ),
            'event_attendees' => self::entry(
                ['id' => 7006, 'cat' => 'relational', 'icon' => 'bi bi-people', 'sql' => 'JSON'],
                'event_attendees', 'Event Attendees & Guests', 'Event participants and guest invitations manager'
            ),
            'relation_1m' => self::entry(
                ['id' => 7007, 'cat' => 'relational', 'icon' => 'bi bi-diagram-3', 'sql' => self::INT_U],
                'relation_1m', 'Module Relation (1:M)', 'Direct 1:M relation bound to a target module', self::PH_SELECT
            ),
            'relation_polymorphic' => self::entry(
                ['id' => 7008, 'cat' => 'relational', 'icon' => 'bi bi-shuffle', 'sql' => self::V128],
                'relation_polymorphic', 'Polymorphic Relation', 'Multi-target polymorphic relation', self::PH_SELECT
            ),
            'shared_emails' => self::entry(
                ['id' => 7009, 'cat' => 'relational', 'icon' => 'bi bi-person-lines-fill', 'sql' => 'JSON'],
                'shared_emails',
                'Shared Emails (External Access)',
                'External person email access list (first name, last name, email)',
                'user@example.com'
            ),
            'relation_mm_badges' => self::entry(
                ['id' => 7010, 'cat' => 'relational', 'icon' => 'bi bi-collection', 'sql' => self::V255],
                'relation_mm_badges',
                'M:M Related Entities (Read-Only & Filter)',
                'Read-only multi-entity badges derived from M:M relations with DataGrid multi-select filter'
            ),
            'virtual_relation_omnibox' => self::entry(
                ['id' => 7011, 'cat' => 'relational', 'icon' => 'bi bi-diagram-3-fill', 'sql' => self::V500],
                'virtual_relation_omnibox',
                'Virtual Multi-Module Relations Omnibox',
                'Unified multi-module relation search & pills backed by UIType 7008 relation slots'
            ),
            'counterparty_roles' => self::entry(
                ['id' => 7012, 'cat' => 'relational', 'icon' => 'bi bi-buildings', 'sql' => self::INT_U],
                'counterparty_roles',
                'Document Counterparty Roles (Buyer / Recipient / Payer)',
                'Single-fill Buyer selector with optional Recipient/Payer toggles and immutable copied party snapshots',
                self::PH_SELECT
            ),
            'json_display' => self::entry(
                ['id' => 8002, 'cat' => 'display', 'icon' => 'bi bi-filetype-json', 'sql' => 'JSON'],
                'json_display', 'JSON Viewer', 'Read-only formatted JSON content viewer'
            ),
            'multi_image' => self::entry(
                ['id' => 8003, 'cat' => 'display', 'icon' => 'bi bi-images', 'sql' => 'JSON'],
                'multi_image', 'Multi Image Gallery', 'Multiple image gallery with thumbnail preview'
            ),
            'sla_countdown_badge' => self::entry(
                ['id' => 8004, 'cat' => 'display', 'icon' => 'bi bi-hourglass-split', 'sql' => 'DATETIME'],
                'sla_countdown_badge', 'SLA Live Countdown Badge', 'Real-time SLA deadline countdown badge'
            ),
        ];
    }
}
