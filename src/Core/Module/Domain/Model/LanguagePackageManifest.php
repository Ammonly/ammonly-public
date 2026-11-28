<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\LanguagePackageManifestInterface;

/**
 * Immutable value object representing a language record package for `system_languages` (#17).
 */
final readonly class LanguagePackageManifest implements LanguagePackageManifestInterface
{
    private string $resolvedNativeName;

    /**
     * @param string $name Unique package key (e.g. 'language_pl').
     * @param string $label English language name (e.g. 'Polish').
     * @param string $languageCode ISO 639-1 code (e.g. 'pl').
     * @param string $locale Full locale code (e.g. 'pl_PL').
     * @param string|null $nativeName Native language label (defaults to $label).
     * @param string $direction Text direction ('ltr' or 'rtl').
     * @param string $flagIcon Bootstrap icon class.
     * @param string $translationsPath Relative path to translation catalogs.
     * @param string $version Semantic version.
     * @param bool $isActive Whether active on installation.
     * @param bool $isDefault Whether default language.
     * @param int $sortOrder Display sort order.
     * @param int|null $recordId Optional deterministic record ID.
     * @param list<array{context: string, entity_id: int, language_code: string, association_key: string}> $associations
     * @param list<string> $dependencies Required extensions.
     * @param list<string> $allowedProfiles Allowed profiles.
     */
    public function __construct(
        private string $name,
        private string $label,
        private string $languageCode,
        private string $locale,
        ?string $nativeName = null,
        private string $direction = 'ltr',
        private string $flagIcon = 'bi bi-flag',
        private string $translationsPath = 'resources/translations',
        private string $version = '1.0.0',
        private bool $isActive = true,
        private bool $isDefault = false,
        private int $sortOrder = 50,
        private ?int $recordId = null,
        private array $associations = [],
        private array $dependencies = [],
        private array $allowedProfiles = [],
    ) {
        $this->resolvedNativeName = ($nativeName !== null && $nativeName !== '') ? $nativeName : $label;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return 'language';
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getDependencies(): array
    {
        return $this->dependencies;
    }

    public function getAllowedProfiles(): array
    {
        return $this->allowedProfiles;
    }

    public function getLanguageCode(): string
    {
        return $this->languageCode;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getNativeName(): string
    {
        return $this->resolvedNativeName;
    }

    public function getDirection(): string
    {
        return $this->direction;
    }

    public function getFlagIcon(): string
    {
        return $this->flagIcon;
    }

    public function getTranslationsPath(): string
    {
        return $this->translationsPath;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function getRecordId(): ?int
    {
        return $this->recordId;
    }

    public function getAssociations(): array
    {
        return $this->associations;
    }

    public function withActive(bool $active): self
    {
        return new self(
            name: $this->name,
            label: $this->label,
            languageCode: $this->languageCode,
            locale: $this->locale,
            nativeName: $this->resolvedNativeName,
            direction: $this->direction,
            flagIcon: $this->flagIcon,
            translationsPath: $this->translationsPath,
            version: $this->version,
            isActive: $active,
            isDefault: $this->isDefault,
            sortOrder: $this->sortOrder,
            recordId: $this->recordId,
            associations: $this->associations,
            dependencies: $this->dependencies,
            allowedProfiles: $this->allowedProfiles,
        );
    }
}
