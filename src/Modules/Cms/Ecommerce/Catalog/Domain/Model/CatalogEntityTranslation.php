<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use InvalidArgumentException;

/**
 * Immutable `1:M` localized marketing and SEO overlay for a `Product` or `CmsService` SKU.
 */
final readonly class CatalogEntityTranslation
{
    public string $entityType;
    public string $languageCode;
    public string $name;
    public string $slug;
    public ?string $unit;
    public ?string $shortDescription;
    public ?string $fullDescription;
    public ?string $metaTitle;
    public ?string $metaDescription;

    /**
     * @param array{
     *     unit?: ?string, short_description?: ?string, full_description?: ?string,
     *     meta_title?: ?string, meta_description?: ?string
     * } $fields
     */
    public function __construct(
        string $entityType,
        public int $entityId,
        string $languageCode,
        string $name,
        string $slug,
        array $fields = [],
    ) {
        $normType = strtolower(trim($entityType));
        if (!in_array($normType, ['product', 'service'], true)) {
            throw new InvalidArgumentException("Unsupported catalog translation entity type: {$entityType}");
        }
        $normLang = strtolower(trim($languageCode));
        if (preg_match('/^[a-z]{2,5}(?:-[a-z]{2,4})?$/', $normLang) !== 1) {
            throw new InvalidArgumentException('Invalid translation language code.');
        }
        $cleanName = trim($name);
        $cleanSlug = strtolower(trim($slug, " \t\n\r\0\x0B/"));
        if ($entityId <= 0 || $cleanName === '' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $cleanSlug) !== 1) {
            throw new InvalidArgumentException('Catalog translation requires positive entityId, name, and SEF slug.');
        }

        $this->entityType = $normType;
        $this->languageCode = $normLang;
        $this->name = $cleanName;
        $this->slug = $cleanSlug;
        $this->unit = self::cleanOptional($fields['unit'] ?? null);
        $this->shortDescription = self::cleanOptional($fields['short_description'] ?? null);
        $cleanFull = self::cleanOptional($fields['full_description'] ?? null);
        $this->fullDescription = $cleanFull !== null ? HtmlSanitizerService::sanitizeRichText($cleanFull) : null;
        $this->metaTitle = self::cleanOptional($fields['meta_title'] ?? null);
        $this->metaDescription = self::cleanOptional($fields['meta_description'] ?? null);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'entity_type'       => $this->entityType,
            'entity_id'         => $this->entityId,
            'language_code'     => $this->languageCode,
            'name'              => $this->name,
            'slug'              => $this->slug,
            'unit'              => $this->unit,
            'short_description' => $this->shortDescription,
            'full_description'  => $this->fullDescription,
            'meta_title'        => $this->metaTitle,
            'meta_description'  => $this->metaDescription,
        ];
    }

    private static function cleanOptional(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        return $trimmed !== '' ? $trimmed : null;
    }
}
