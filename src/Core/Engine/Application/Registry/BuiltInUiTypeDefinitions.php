<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Transformer\UiTypeTransformerInterface;
use App\Core\Engine\Application\Validator\Type\{
    DateTimeUiTypeValidator,
    NumericUiTypeValidator,
    SecurityUiTypeValidator,
    SelectionUiTypeValidator,
    StructuredUiTypeValidator,
    TextualUiTypeValidator,
};
use App\Core\Engine\Domain\Contract\{
    UiTypeDefinitionInterface,
    UiTypeImportValueValidatorInterface,
    UiTypeValueValidatorInterface,
};
use App\Core\Engine\Domain\Model\{FieldMetadata, PermissionContext};
use App\Core\Format\Application\Service\UserNumberFormatService;
use Yiisoft\Validator\{Validator, ValidatorInterface};

/**
 * Authoritative factory registering all 54 canonical system UiTypes into `UiTypeRegistry`.
 *
 * Unifies SQL column defaults, transformers, CRUD validators, and standalone Twig templates
 * under the exact same `UiTypeDefinitionInterface` contract used by extension modules.
 *
 * @package App\Core\Engine\Application\Registry
 */
final readonly class BuiltInUiTypeDefinitions
{
    private const string SQL_VARCHAR_255 = 'VARCHAR(255)';
    private const string SQL_VARCHAR_64 = 'VARCHAR(64)';
    private const string SQL_VARCHAR_500 = 'VARCHAR(500)';
    private const string SQL_VARCHAR_32 = 'VARCHAR(32)';
    private const string SQL_TEXT = 'TEXT';
    private const string SQL_JSON = 'JSON';
    private const string SQL_TINYINT_1 = 'TINYINT(1)';
    private const string SQL_TINYINT_UNSIGNED = 'TINYINT UNSIGNED';
    private const string SQL_INT_UNSIGNED = 'INT UNSIGNED';
    private const string SQL_DATETIME = 'DATETIME';

    /**
     * Canonical 54 built-in UiType specifications: `name => [sqlType, formTemplate, searchTemplate]`.
     *
     * @var array<string, array{0: string, 1: string|null, 2: string|null}>
     */
    private const array SPECS = [
        'string_input'              => [self::SQL_VARCHAR_255, null, null],
        'text_area'                 => [self::SQL_TEXT, null, null],
        'email_input'               => ['VARCHAR(128)', null, null],
        'ip_address'                => ['VARCHAR(45)', null, null],
        'autonumber'                => [self::SQL_VARCHAR_64, null, null],
        'phone_input'               => [self::SQL_VARCHAR_64, null, null],
        'url_input'                 => [self::SQL_VARCHAR_255, null, null],
        'password_input'            => [self::SQL_VARCHAR_255, null, null],
        'virtual_composite'         => [self::SQL_VARCHAR_500, 'uitypes/form/virtual_composite.twig', null],
        'editor_fullscreen'         => ['MEDIUMTEXT', null, null],
        'qrcode'                    => [self::SQL_VARCHAR_500, null, null],
        'encrypted_string'          => [self::SQL_TEXT, null, null],
        'integer_number'            => ['INT', null, null],
        'decimal_number'            => ['DECIMAL(12,4)', null, null],
        'bigint_number'             => ['BIGINT UNSIGNED', null, null],
        'currency_amount'           => ['DECIMAL(15,2)', null, null],
        'date_picker'               => ['DATE', null, null],
        'datetime_picker'           => [self::SQL_DATETIME, null, null],
        'boolean_toggle'            => [self::SQL_TINYINT_1, null, null],
        'favorite'                  => [self::SQL_TINYINT_1, null, null],
        'pin'                       => [self::SQL_TINYINT_1, null, null],
        'superuser_toggle'          => [self::SQL_TINYINT_1, null, null],
        'single_select'             => [self::SQL_VARCHAR_64, null, null],
        'icon_picker'               => [self::SQL_VARCHAR_64, null, null],
        'fields_selector'           => [self::SQL_JSON, null, null],
        'field_sort_selector'       => [self::SQL_VARCHAR_64, null, null],
        'color_picker'              => [self::SQL_VARCHAR_32, 'uitypes/form/color_picker.twig', null],
        'timezone'                  => [self::SQL_VARCHAR_64, null, null],
        'reminder_builder'          => [self::SQL_JSON, null, null],
        'event_recurrence'          => [self::SQL_VARCHAR_255, null, null],
        'tree_select'               => [self::SQL_JSON, null, null],
        'special_access'            => [self::SQL_TINYINT_UNSIGNED, 'uitypes/form/special_access.twig', null],
        'multi_domain'              => [self::SQL_TEXT, null, null],
        'avatar_picker'             => [self::SQL_VARCHAR_255, null, null],
        'tags'                      => [self::SQL_TEXT, null, null],
        'business_hours_schedule'   => [self::SQL_TEXT, null, null],
        'multi_select'              => [self::SQL_JSON, null, null],
        'entity_reference'          => [self::SQL_INT_UNSIGNED, null, null],
        'autocomplete'              => [self::SQL_INT_UNSIGNED, null, null],
        'module_reference'          => [self::SQL_INT_UNSIGNED, null, null],
        'user_reference'            => [self::SQL_INT_UNSIGNED, null, null],
        'relation_1m_picklist'      => [self::SQL_INT_UNSIGNED, null, null],
        'event_attendees'           => [self::SQL_JSON, null, null],
        'relation_1m'               => [self::SQL_INT_UNSIGNED, null, null],
        'relation_polymorphic'      => ['VARCHAR(128)', null, null],
        'shared_emails'             => [self::SQL_JSON, null, null],
        'relation_mm_badges'        => [self::SQL_VARCHAR_255, 'uitypes/form/relation_mm_badges.twig', null],
        'virtual_relation_omnibox'  => [self::SQL_VARCHAR_500, 'uitypes/form/virtual_relation_omnibox.twig', null],
        'counterparty_roles'        => [self::SQL_INT_UNSIGNED, 'uitypes/form/counterparty_roles.twig', null],
        'badge_status'              => [self::SQL_VARCHAR_32, null, null],
        'json_display'              => [self::SQL_JSON, null, null],
        'multi_image'               => [self::SQL_JSON, null, null],
        'sla_countdown_badge'       => [self::SQL_DATETIME, null, null],
        'star_rating'               => [self::SQL_TINYINT_UNSIGNED, null, 'uitypes/search/star_rating.twig'],
    ];

    /**
     * Built-in legacy short aliases and numeric codes recognized by the composite core validator.
     *
     * @var list<string>
     */
    private const array LEGACY_VALIDATOR_ALIASES = [
        'date', '4001', 'datetime', '4002', 'int', 'integer', 'id', 'bigint', 'decimal', 'currency', '3001',
        'rating', '9001', 'encrypted', '1030', 'qr_code', '1020', 'zen_editor', 'wysiwyg', '1019', '7011', '7012',
        'boolean', 'toggle', 'checkbox', '5001', '5002', '5003', '5004', 'pinned', 'picklist', 'select',
        'field_select', 'multi_field_select', 'color', '6006', '6008', '6010', 'record_status', 'domains_input',
        '6011', 'avatar_photo_picker', '6012', '6015', '8001', '8004', 'json', 'json_editor', 'json_array',
        '6007', '7006', '7009', 'images_gallery', '8003', '7008', '7007', 'string', 'text', 'string_text',
        'textarea', 'textarea_editor', 'email', 'url', 'website', 'phone', 'tel', 'prefix_number', 'password',
        'module_relation', 'entity_relation', 'lookup', 'reference', 'relation', 'relation_select',
        'relation_user', 'user', 'owner',
        '1001', '1002', '1003', '1004', '1005', '1006', '1007', '1008', '1009', '1010', '1011', '1012', '1013',
        '1014', '1015', '1016', '1017', '1018', '2001', '2002', '2003', '3002', '3003', '6001', '6002', '6003',
        '6004', '6005', '6009', '6013', '6014', '7001', '7002', '7003', '7004', '7005', '7010', '8002',
    ];

    public static function isKnownBuiltInOrAlias(string $name): bool
    {
        $clean = strtolower(trim($name));

        return $clean !== '' && (isset(self::SPECS[$clean]) || in_array($clean, self::LEGACY_VALIDATOR_ALIASES, true));
    }

    /**
     * Builds definitions for all 54 canonical system UiTypes.
     *
     * @return list<UiTypeDefinitionInterface>
     */
    public static function createAll(
        ?UserNumberFormatService $formatService = null,
        ?PermissionGuard $guard = null,
        ?ValidatorInterface $yiiValidator = null,
    ): array {
        $transformers = DefaultTransformersFactory::createDefaultTransformers($formatService);
        $coreValidator = self::createCoreValueValidator($yiiValidator, $guard);
        $definitions = [];

        foreach (self::SPECS as $name => [$sqlType, $formTpl, $searchTpl]) {
            $transformer = self::matchTransformer($transformers, $name);
            $definitions[] = self::buildDefinition($name, $sqlType, $transformer, $coreValidator, $formTpl, $searchTpl);
        }

        return $definitions;
    }

    /**
     * Creates the shared composite CRUD validator covering all built-in UiType families.
     */
    public static function createCoreValueValidator(
        ?ValidatorInterface $validator = null,
        ?PermissionGuard $guard = null,
    ): UiTypeValueValidatorInterface {
        $v = $validator ?? new Validator();
        $security = new SecurityUiTypeValidator($guard);
        $numeric = new NumericUiTypeValidator($v);
        $textual = new TextualUiTypeValidator($v);
        $dateTime = new DateTimeUiTypeValidator();
        $selection = new SelectionUiTypeValidator($v);
        $structured = new StructuredUiTypeValidator($v);

        return new readonly class (
            $security, $numeric, $textual, $dateTime, $selection, $structured
        ) implements UiTypeValueValidatorInterface {
            public function __construct(
                private SecurityUiTypeValidator $security,
                private NumericUiTypeValidator $numeric,
                private TextualUiTypeValidator $textual,
                private DateTimeUiTypeValidator $dateTime,
                private SelectionUiTypeValidator $selection,
                private StructuredUiTypeValidator $structured,
            ) {
            }

            public function validate(
                FieldMetadata $field,
                mixed $value,
                ?int $recordId = null,
                ?PermissionContext $context = null,
            ): ?string {
                return $this->security->validate($field, $value, $recordId, $context)
                    ?? $this->numeric->validate($field, $value)
                    ?? $this->textual->validate($field, $value)
                    ?? $this->dateTime->validate($field, $value)
                    ?? $this->selection->validate($field, $value)
                    ?? $this->structured->validate($field, $value);
            }
        };
    }

    /**
     * @param array<int, UiTypeTransformerInterface> $transformers
     */
    private static function matchTransformer(array $transformers, string $name): ?UiTypeTransformerInterface
    {
        foreach ($transformers as $transformer) {
            if ($transformer->supports($name)) {
                return $transformer;
            }
        }

        return null;
    }

    private static function buildDefinition(
        string $name,
        string $sqlType,
        ?UiTypeTransformerInterface $transformer,
        UiTypeValueValidatorInterface $validator,
        ?string $formTemplate,
        ?string $searchTemplate,
    ): UiTypeDefinitionInterface {
        return new readonly class (
            $name, $sqlType, $transformer, $validator, $formTemplate, $searchTemplate
        ) implements UiTypeDefinitionInterface {
            public function __construct(
                private string $name,
                private string $sqlType,
                private ?UiTypeTransformerInterface $transformer,
                private UiTypeValueValidatorInterface $validator,
                private ?string $formTemplate,
                private ?string $searchTemplate,
            ) {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function defaultSqlType(): string
            {
                return $this->sqlType;
            }

            public function transformer(): ?object
            {
                return $this->transformer;
            }

            public function validator(): UiTypeValueValidatorInterface
            {
                return $this->validator;
            }

            public function importValidator(): ?UiTypeImportValueValidatorInterface
            {
                return null;
            }

            public function formTemplate(): ?string
            {
                return $this->formTemplate;
            }

            public function searchTemplate(): ?string
            {
                return $this->searchTemplate;
            }

            public function gridRendererKey(): ?string
            {
                return null;
            }
        };
    }
}
