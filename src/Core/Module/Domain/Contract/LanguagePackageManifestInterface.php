<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for language pack manifests installed strictly as CRUD records in `system_languages` (#17).
 */
interface LanguagePackageManifestInterface extends ExtensionManifestInterface
{
    /**
     * ISO 639-1 language code (e.g. 'pl', 'en').
     */
    public function getLanguageCode(): string;

    /**
     * Full locale string (e.g. 'pl_PL', 'en_US').
     */
    public function getLocale(): string;

    /**
     * Native language name (e.g. 'Polski', 'English (US)').
     */
    public function getNativeName(): string;

    /**
     * Text direction: 'ltr' (left-to-right) or 'rtl' (right-to-left).
     */
    public function getDirection(): string;

    /**
     * Icon class representing the language flag/globe.
     */
    public function getFlagIcon(): string;

    /**
     * Relative path to translation catalogs (e.g. 'resources/translations/pl').
     */
    public function getTranslationsPath(): string;

    /**
     * Whether the language record is active upon installation.
     */
    public function isActive(): bool;

    /**
     * Whether the language record is marked as system default.
     */
    public function isDefault(): bool;

    /**
     * Display sort order inside the `system_languages` CRUD module.
     */
    public function getSortOrder(): int;

    /**
     * Optional deterministic primary key ID for baseline language records.
     */
    public function getRecordId(): ?int;

    /**
     * Baseline multilingual entity associations bundled with this language pack.
     *
     * @return list<array{context: string, entity_id: int, language_code: string, association_key: string}>
     */
    public function getAssociations(): array;
}
