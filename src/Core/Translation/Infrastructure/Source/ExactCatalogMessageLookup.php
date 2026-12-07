<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Source;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Domain\Contract\ExactMessageLookupInterface;

/**
 * Exact-key lookup over the same catalogues (global, module, override) the translator reads, without the case
 * variants and the shared `app` fallback the translator adds. Catalogues are flattened once per category and locale.
 *
 * @package App\Core\Translation\Infrastructure\Source
 */
final class ExactCatalogMessageLookup implements ExactMessageLookupInterface
{
    private const int MAX_CATALOGS = 32;

    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    public function __construct(private readonly ModularPhpMessageSource $source)
    {
    }

    public function findExactMessage(string $id, string $category, string $locale): ?string
    {
        $normalized = strtolower(trim($category));
        $categories = array_values(array_unique(array_filter(
            [$normalized, ModularPhpMessageSource::CATEGORY_ALIASES[$normalized] ?? ''],
            static fn(string $c): bool => $c !== ''
        )));
        foreach ($this->source->getFallbackChain($locale) as $candidateLocale) {
            foreach ($categories as $cat) {
                $message = $this->catalog($cat, $candidateLocale)[$id] ?? null;
                if ($message !== null && $message !== '') {
                    return $message;
                }
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function catalog(string $category, string $locale): array
    {
        $key = $category . "\x1F" . $locale;
        if (!isset($this->catalogs[$key])) {
            if (count($this->catalogs) >= self::MAX_CATALOGS) {
                $this->catalogs = [];
            }
            $this->catalogs[$key] = array_map(
                static fn(array $entry): string => $entry['message'],
                $this->source->getMessages($category, $locale)
            );
        }

        return $this->catalogs[$key];
    }
}
