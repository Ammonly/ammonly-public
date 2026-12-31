<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Transformer\UiTypeTransformerInterface;
use App\Core\Engine\Application\Validator\Type\DateTimeUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\NumericUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\SecurityUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\SelectionUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\StructuredUiTypeValidator;
use App\Core\Engine\Application\Validator\Type\TextualUiTypeValidator;
use App\Core\Engine\Domain\Contract\UiTypeDefinitionInterface;
use App\Core\Engine\Domain\Contract\UiTypeImportValueValidatorInterface;
use App\Core\Engine\Domain\Contract\UiTypeValueValidatorInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Format\Application\Service\UserNumberFormatService;
use Yiisoft\Validator\{Validator, ValidatorInterface};

/**
 * Authoritative factory registering all 55 canonical system UiTypes into `UiTypeRegistry`.
 *
 * Unifies SQL column defaults, transformers, CRUD validators, and standalone Twig templates
 * under the exact same `UiTypeDefinitionInterface` contract used by extension modules.
 *
 * @package App\Core\Engine\Application\Registry
 */
final readonly class BuiltInUiTypeDefinitions
{
    /** @var array<int, string> */
    private const array FORM_TEMPLATES = [
        UiTypeId::VirtualComposite->value       => 'uitypes/form/virtual_composite.twig',
        UiTypeId::ColorPicker->value            => 'uitypes/form/color_picker.twig',
        UiTypeId::SpecialAccess->value          => 'uitypes/form/special_access.twig',
        UiTypeId::CountryPicker->value          => 'uitypes/form/country_picker.twig',
        UiTypeId::RelationMmBadges->value       => 'uitypes/form/relation_mm_badges.twig',
        UiTypeId::VirtualRelationOmnibox->value => 'uitypes/form/virtual_relation_omnibox.twig',
        UiTypeId::CounterpartyRoles->value      => 'uitypes/form/counterparty_roles.twig',
    ];

    /** @var array<int, string> */
    private const array SEARCH_TEMPLATES = [
        UiTypeId::StarRating->value => 'uitypes/search/star_rating.twig',
    ];

    public static function isKnownBuiltInOrAlias(string $name): bool
    {
        return UiTypeId::tryFromSlugOrCode($name) !== null;
    }

    /**
     * Builds definitions for all 55 canonical system UiTypes.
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

        foreach (UiTypeId::cases() as $uiType) {
            $name = $uiType->slug();
            $definitions[] = self::buildDefinition(
                $name,
                $uiType->defaultSqlType(),
                self::matchTransformer($transformers, $name),
                $coreValidator,
                self::FORM_TEMPLATES[$uiType->value] ?? null,
                self::SEARCH_TEMPLATES[$uiType->value] ?? null,
            );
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
