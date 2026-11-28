<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for in-process translation and active languages source providers.
 *
 * @package App\Core\Translation\Domain\Contract
 */
interface TranslationSourceProviderInterface
{
    /**
     * Fetches translation messages for a category and locale.
     *
     * @param string $category Message category.
     * @param string $locale   Language code.
     * @return array<string, array{message: string, comment: string}> Messages map.
     */
    public function fetchMessagesFromDb(string $category, string $locale): array;

    /**
     * Returns response containing active languages.
     *
     * @return object PSR-7 JSON API response containing active languages.
     */
    public function activeLanguages(): object;
}
