<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Application\Service\UserNumberFormatService;

/**
 * Factory for instantiating the default set of UiType transformers.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class DefaultTransformersFactory
{
    /**
     * Returns an array containing all default UiType transformers.
     *
     * @param UserNumberFormatService|null $formatService Optional number format service.
     * @return array<int, UiTypeTransformerInterface> Transformers collection.
     */
    public static function createDefaultTransformers(?UserNumberFormatService $formatService = null): array
    {
        return [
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
            new EncryptedStringTransformer(),
            new QrCodeTransformer(),
            new EditorTransformer(),
        ];
    }
}

