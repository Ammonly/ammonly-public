<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CatalogEntityTranslation;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `PUT /api/v1/cms/{products|services}/{id}/translations/{lang}`.
 *
 * Hydrated and validated exclusively via `RequestValidationService` (`yiisoft/hydrator-validator`).
 */
final readonly class CmsCatalogTranslationUpsertDto
{
    public function __construct(
        #[Length(max: 255, skipOnEmpty: true, greaterThanMaxMessage: 'Translated name must not exceed 255 characters.')]
        public string $name = '',
        #[Length(max: 255, skipOnEmpty: true, greaterThanMaxMessage: 'Product name must not exceed 255 characters.')]
        public ?string $productName = null,
        #[Length(max: 255, skipOnEmpty: true, greaterThanMaxMessage: 'Service name must not exceed 255 characters.')]
        public ?string $serviceName = null,
        #[Required(message: 'Localized SEF slug is required.')]
        #[Length(min: 1, max: 255, greaterThanMaxMessage: 'Localized slug must not exceed 255 characters.')]
        #[Regex(
            pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
            message: 'Localized slug must contain only lowercase ASCII letters, digits, and single hyphens.'
        )]
        public string $slug = '',
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $unit = null,
        #[Length(max: 5000, skipOnEmpty: true)]
        public ?string $shortDescription = null,
        #[Length(max: 250000, skipOnEmpty: true)]
        public ?string $fullDescription = null,
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $metaTitle = null,
        #[Length(max: 1000, skipOnEmpty: true)]
        public ?string $metaDescription = null,
        #[Callback(method: 'validateEffectiveName')]
        public bool $hasResolvedName = true,
    ) {
    }

    public function validateEffectiveName(): Result
    {
        $res = new Result();
        if ($this->resolvedName() === '') {
            $res->addError('Translated entity name is required.');
        }

        return $res;
    }

    public function resolvedName(): string
    {
        foreach ([$this->name, $this->productName ?? '', $this->serviceName ?? ''] as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }

    public function toDomainModel(string $entityType, int $entityId, string $languageCode): CatalogEntityTranslation
    {
        return new CatalogEntityTranslation(
            entityType: $entityType,
            entityId: $entityId,
            languageCode: $languageCode,
            name: $this->resolvedName(),
            slug: $this->slug,
            fields: [
                'unit'              => $this->unit,
                'short_description' => $this->shortDescription,
                'full_description'  => $this->fullDescription,
                'meta_title'        => $this->metaTitle,
                'meta_description'  => $this->metaDescription,
            ],
        );
    }
}
