<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

/**
 * Factory and extensible registry for UiType transformers across HTTP, CLI, Seeder, and Queue runtimes.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class DefaultTransformersFactory implements ResettableCacheInterface
{
    /**
     * Custom extension transformers keyed by logical registration name, evaluated before built-ins.
     *
     * @var array<string, UiTypeTransformerInterface|callable(?UserNumberFormatService): UiTypeTransformerInterface>
     */
    private static array $customTransformers = [];

    /**
     * Registers a custom or overriding UiType transformer (or factory closure) evaluated ahead of built-ins.
     *
     * @param UiTypeTransformerInterface|callable(?UserNumberFormatService): UiTypeTransformerInterface $transformer
     */
    public static function registerCustomTransformer(
        string $registrationKey,
        UiTypeTransformerInterface|callable $transformer
    ): void {
        self::$customTransformers[$registrationKey] = $transformer;
    }

    public static function resetCustomTransformers(): void
    {
        self::$customTransformers = [];
    }

    public static function resetMemoryState(): void
    {
        self::resetCustomTransformers();
    }

    /**
     * Builds a unified `UiTypeTransformerPipeline` including registered custom and DI-provided transformers.
     *
     * @param iterable<int, UiTypeTransformerInterface> $extraTransformers
     */
    public static function createPipeline(
        ?UserNumberFormatService $formatService = null,
        iterable $extraTransformers = []
    ): UiTypeTransformerPipeline {
        $prepend = [];
        foreach ($extraTransformers as $transformer) {
            if ($transformer instanceof UiTypeTransformerInterface) {
                $prepend[] = $transformer;
            }
        }

        return new UiTypeTransformerPipeline(array_merge(
            $prepend,
            self::createDefaultTransformers($formatService)
        ));
    }

    /**
     * Returns an array containing registered custom UiType transformers followed by all built-in defaults.
     *
     * @param UserNumberFormatService|null $formatService Optional number format service.
     * @return array<int, UiTypeTransformerInterface> Transformers collection.
     */
    public static function createDefaultTransformers(?UserNumberFormatService $formatService = null): array
    {
        $custom = [];
        foreach (self::$customTransformers as $entry) {
            $resolved = $entry instanceof UiTypeTransformerInterface ? $entry : $entry($formatService);
            if ($resolved instanceof UiTypeTransformerInterface) {
                $custom[] = $resolved;
            }
        }

        return array_merge($custom, [
            new StringInputTransformer(),
            new PasswordInputTransformer(),
            new EmailInputTransformer(),
            new PhoneInputTransformer(),
            new UrlInputTransformer(),
            new TextAreaTransformer(),
            new IntegerTransformer($formatService),
            new BigIntTransformer($formatService),
            new DecimalTransformer($formatService),
            new CurrencyTransformer($formatService),
            new DateTransformer(),
            new DateTimeTransformer(),
            new BooleanTransformer(),
            new SelectTransformer(),
            new MultiSelectTransformer(),
            new EntityReferenceTransformer(),
            new AutocompleteTransformer(),
            new BadgeStatusTransformer(),
            new JsonDisplayTransformer(),
            new IpAddressTransformer(),
            new ModuleReferenceTransformer(),
            new UserReferenceTransformer(),
            new MultiUserReferenceTransformer(),
            new PicklistReferenceTransformer(),
            new AutonumberTransformer(),
            new StarRatingTransformer(),
            new FieldsSelectorTransformer(),
            new ColorPickerTransformer(),
            new TimezoneTransformer(),
            new ReminderBuilderTransformer(),
            new EventAttendeesTransformer(),
            new SharedEmailsTransformer(),
            new EventRecurrenceTransformer(),
            new Relation1mTransformer(),
            new RelationMmBadgesTransformer(),
            new PolymorphicRelationTransformer(),
            new MultiImageTransformer(),
            new TreeSelectTransformer(),
            new SpecialAccessTransformer(),
            new MultiDomainTransformer(),
            new TagsTransformer(),
            new SuperuserTransformer(),
            new VirtualCompositeTransformer(),
            new VirtualRelationOmniboxTransformer(),
            new EncryptedStringTransformer(),
            new QrCodeTransformer(),
            new EditorTransformer(),
        ]);
    }
}

