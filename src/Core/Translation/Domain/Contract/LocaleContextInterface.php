<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Locale Context Domain Interface.
 *
 * Contract for managing active system languages and request locale.
 *
 * @package App\Core\Translation\Domain\Contract
 */
interface LocaleContextInterface
{
    /**
     * Gets current active locale code.
     *
     * @return string Current locale code (e.g. 'en', 'pl').
     */
    public function getLocale(): string;

    /**
     * Sets current active locale code if valid.
     *
     * @param string $locale Locale code to set.
     */
    public function setLocale(string $locale): void;

    /**
     * Checks if a locale code is valid and active in the system.
     *
     * @param string $locale Locale code to check.
     * @return bool True if locale exists and is active.
     */
    public function isValidLocale(string $locale): bool;

    /**
     * Returns list of active system languages indexed by code.
     *
     * @return array<string, array<string, mixed>> Active languages map.
     */
    public function getActiveLanguages(): array;

    /**
     * Resets internal languages cache.
     */
    public function resetCache(): void;
}
