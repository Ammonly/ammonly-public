<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative bootstrap field icon and primary title fallback definitions.
 *
 * Primary source of truth at runtime is `*_core_field_records` (`is_title`, `is_subtitle`,
 * `icon_class`) joined with `*_core_uitype_records` (`icon_class`).
 *
 * @return array<string, mixed>
 */
$iconPalette = 'bi bi-palette';
$iconCardList = 'bi bi-card-list';
$iconActivity = 'bi bi-activity';
$iconTags = 'bi bi-tags';
$iconGlobe = 'bi bi-globe2';
$iconHash = 'bi bi-hash';
$iconToggle = 'bi bi-toggle-on';
$iconCalEvent = 'bi bi-calendar-event';
$iconKeyFill = 'bi bi-key-fill';
$iconTelephone = 'bi bi-telephone';
$iconPersonCircle = 'bi bi-person-circle';
$iconEnvelopeAt = 'bi bi-envelope-at';
$iconPeople = 'bi bi-people';
$iconBuilding = 'bi bi-building';
$iconBookmarkStar = 'bi bi-bookmark-star';
$iconCalendar3 = 'bi bi-calendar3';
$iconLink45 = 'bi bi-link-45deg';
$icon123 = 'bi bi-123';
$iconLayers = 'bi bi-layers';
$iconShieldCheck = 'bi bi-shield-fill-check';
$iconShieldLock = 'bi bi-shield-lock';
$iconGlobeAmericas = 'bi bi-globe-americas';
$iconTranslate = 'bi bi-translate';
$iconHourglass = 'bi bi-hourglass-split';
$iconPersonGear = 'bi bi-person-gear';
$iconCompass = 'bi bi-compass';
$iconImage = 'bi bi-image';
$iconBullseye = 'bi bi-bullseye';

return [
    'uitype_icons' => [
        'string_input'            => 'bi bi-type',
        'text_area'               => 'bi bi-text-paragraph',
        'email_input'             => $iconEnvelopeAt,
        'ip_address'              => 'bi bi-hdd-network',
        'integer_number'          => $iconHash,
        'bigint_number'           => $iconHash,
        'decimal_number'          => 'bi bi-cash-stack',
        'currency_amount'         => 'bi bi-currency-dollar',
        'select'                  => $iconCardList,
        'single_select'           => $iconCardList,
        'multi_select'            => 'bi bi-ui-checks',
        'picklist'                => $iconCardList,
        'boolean'                 => $iconToggle,
        'toggle'                  => $iconToggle,
        'boolean_toggle'          => $iconToggle,
        'superuser_toggle'        => $iconShieldCheck,
        'date'                    => $iconCalendar3,
        'date_picker'             => $iconCalendar3,
        'datetime'                => $iconCalEvent,
        'datetime_picker'         => $iconCalEvent,
        'user_reference'          => 'bi bi-person-badge',
        'module_reference'        => 'bi bi-boxes',
        'entity_reference'        => $iconLink45,
        'autocomplete'            => 'bi bi-search',
        'relation_1m'             => 'bi bi-diagram-3',
        'relation_polymorphic'    => 'bi bi-shuffle',
        'relation_1m_picklist'    => $iconBookmarkStar,
        '1M_picklist'             => $iconBookmarkStar,
        'event_attendees'         => $iconPeople,
        'password'                => $iconKeyFill,
        'password_input'          => $iconKeyFill,
        'encrypted_string'        => $iconShieldLock,
        'color'                   => $iconPalette,
        'color_picker'            => $iconPalette,
        'icon_picker'             => $iconPalette,
        'fields_selector'         => 'bi bi-list-columns',
        'field_sort_selector'     => 'bi bi-sort-alpha-down',
        'reminder_builder'        => 'bi bi-bell',
        'event_recurrence'        => 'bi bi-arrow-repeat',
        'tree_select'             => 'bi bi-diagram-2',
        'business_hours_schedule' => 'bi bi-clock-history',
        'url'                     => $iconLink45,
        'url_input'               => $iconLink45,
        'phone'                   => $iconTelephone,
        'phone_input'             => $iconTelephone,
        'autonumber'              => $icon123,
        'prefix_number'           => $icon123,
        'favorite'                => 'bi bi-star',
        'pin'                     => 'bi bi-pin-angle',
        'multi_domain'            => $iconGlobe,
        'domains_input'           => $iconGlobe,
        'tags'                    => $iconTags,
        'timezone'                => $iconGlobeAmericas,
        'special_access'          => $iconShieldLock,
        'multi_image'             => 'bi bi-images',
        'avatar_picker'           => $iconPersonCircle,
        'star_rating'             => 'bi bi-star-fill',
        'badge_status'            => 'bi bi-patch-check',
        'json_display'            => 'bi bi-filetype-json',
        'qrcode'                  => 'bi bi-qr-code',
        'sla_countdown_badge'     => $iconHourglass,
        'editor_fullscreen'       => 'bi bi-file-earmark-richtext',
        'virtual_composite'         => $iconLayers,
        'composite_field'           => $iconLayers,
        'virtual_relation_omnibox'  => 'bi bi-diagram-3',
    ],
    'field_key_icons' => [
        'id'                       => $iconHash,
        'username'                 => 'bi bi-person-badge',
        'first_name'               => 'bi bi-person',
        'last_name'                => 'bi bi-person-vcard',
        'c_cn'                     => 'bi bi-person-lines-fill',
        'email'                    => $iconEnvelopeAt,
        'password'                 => $iconKeyFill,
        'password_hash'            => $iconKeyFill,
        'phone'                    => $iconTelephone,
        'job_title'                => 'bi bi-briefcase',
        'avatar'                   => $iconPersonCircle,
        'avatar_url'               => $iconPersonCircle,
        'profile'                  => $iconPersonGear,
        'profile_id'               => $iconPersonGear,
        'is_superuser'             => $iconShieldCheck,
        'special_access'           => $iconShieldLock,
        'dav_account'              => 'bi bi-cloud-arrow-down',
        'has_dav_account'          => 'bi bi-cloud-check',
        'locale'                   => $iconTranslate,
        'language'                 => $iconTranslate,
        'timezone'                 => $iconGlobeAmericas,
        'working_hours_start'      => 'bi bi-sunrise',
        'working_hours_end'        => 'bi bi-sunset',
        'default_meeting_duration' => $iconHourglass,
        'default_time_precision'   => $iconBullseye,
        'default_all_day_hours'    => 'bi bi-sun',
        'created_by'               => 'bi bi-person-plus',
        'owner'                    => 'bi bi-person-check',
        'co_owners'                => $iconPeople,
        'created_at'               => 'bi bi-calendar-plus',
        'updated_at'               => 'bi bi-calendar-check',
        'structures'               => 'bi bi-diagram-3',
        'domains'                  => $iconGlobe,
        'subject'                  => 'bi bi-chat-left-text',
        'event_type'               => 'bi bi-grid',
        'status'                   => $iconActivity,
        'item_type'                => $iconTags,
        'catalog_item_ref'         => 'bi bi-box-seam',
        'sold_item_id'             => 'bi bi-box-arrow-up-right',
        'category'                 => $iconTags,
        'priority'                 => 'bi bi-exclamation-triangle',
        'color'                    => $iconPalette,
        'body_html'                => $iconPalette,
        'start_date'               => $iconCalEvent,
        'end_date'                 => 'bi bi-calendar-check',
        'is_all_day'               => 'bi bi-sun',
        'c_isopaque'               => 'bi bi-slash-circle',
        'reminder_minutes'         => 'bi bi-bell',
        'location'                 => 'bi bi-geo-alt',
        'meeting_url'              => 'bi bi-camera-video',
        'description'              => 'bi bi-text-paragraph',
        'parent_id'                => 'bi bi-diagram-2',
        'related_party_ref'        => $iconBuilding,
        'process_ref'              => 'bi bi-folder2-open',
        'subprocess_ref'           => 'bi bi-check2-square',
        'attendees'                => $iconPeople,
        'recurrence_rule'          => 'bi bi-arrow-repeat',
        'c_uid'                    => 'bi bi-fingerprint',
        'c_etag'                   => 'bi bi-shield-check',
        'sequence'                 => 'bi bi-sort-numeric-down',
        'website'                  => $iconGlobe,
        'secondary_phone'          => $iconTelephone,
        'secondary_email'          => $iconEnvelopeAt,
        'tax_identifier'           => 'bi bi-receipt',
        'address_street'           => 'bi bi-signpost-2',
        'address_building_number'  => $iconBuilding,
        'address_apartment_number' => 'bi bi-door-closed',
        'address_postal_code'      => 'bi bi-mailbox',
        'address_city'             => 'bi bi-buildings',
        'address_country'          => 'bi bi-globe',
        'address_latitude'         => $iconCompass,
        'address_longitude'        => $iconCompass,
        'bank_name'                => 'bi bi-bank',
        'bank_account'             => 'bi bi-credit-card',
        'is_favorite'              => 'bi bi-star',
        'is_pinned'                => 'bi bi-pin-angle',
        'birthday'                 => 'bi bi-cake2',
        'gender'                   => 'bi bi-gender-ambiguous',
        'logo'                     => $iconImage,
        'logo_url'                 => $iconImage,
        'company_id'               => $iconBuilding,
        'partner_id'               => $iconPeople,
        'contract_id'              => 'bi bi-file-earmark-check',
        'opportunity_id'           => $iconBullseye,
        'quote_id'                 => 'bi bi-file-earmark-text',
        'order_id'                 => 'bi bi-bag-check',
        'ticket_id'                => 'bi bi-ticket-detailed',
        'project_id'               => 'bi bi-kanban',
        'login_identifier'         => 'bi bi-person-lock',
        'lockout_type'             => 'bi bi-shield-exclamation',
        'failed_attempts_count'    => 'bi bi-exclamation-octagon',
        'locked_at'                => 'bi bi-lock-fill',
        'locked_until'             => $iconHourglass,
        'unlocked_at'              => 'bi bi-unlock-fill',
        'source_ips'               => 'bi bi-hdd-network',
    ],
    'title_field_keys' => [
        'subject', 'contract_name', 'name', 'accountname', 'vendorname', 'company_name',
        'username', 'title', 'ticket_title', 'notes_title', 'field_key', 'login_identifier',
        'message_key', 'heading', 'invoice_number', 'invoice_no', 'order_number', 'salesorder_no',
        'quote_number', 'quote_no', 'ticket_no', 'contract_no',
        'project_name', 'projectname', 'potentialname', 'campaignname',
        'product_name', 'productname', 'service_name', 'servicename', 'digital_name', 'sold_item_name',
        'stage_name', 'projectmilestonename', 'task_name', 'projecttaskname',
        'mailbox_name', 'identifier', 'number', 'last_name', 'lastname',
    ],
];
