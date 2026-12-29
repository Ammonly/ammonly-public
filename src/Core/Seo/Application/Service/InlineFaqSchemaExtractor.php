<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;

/**
 * Safe deterministic extractor of inline `FAQPage` Schema.org `@graph` nodes from sanitized article HTML.
 *
 * Strictly scopes extraction to explicitly labeled `<h2>` FAQ sections (`id="faq*"` / `data-faq` or localized
 * `faq_section_headings` from `resources/translations/<locale>/cms.php`) and requires at least 2 valid Q&A pairs
 * so code spoilers or prose `<details>` never trigger false-positive `FAQPage` markup.
 */
final class InlineFaqSchemaExtractor implements ResettableCacheInterface
{
    public const string APCU_EPOCH_KEY = 'ammonly_inline_faq_headings_epoch';
    private const int MAX_HEADINGS_CACHE_ENTRIES = 8;
    private const int APCU_TTL_SECONDS = 300;
    private const array DEFAULT_FAQ_HEADINGS = [
        'faq',
        'frequently asked questions',
        'questions and answers',
        'questions & answers',
        'q&a',
    ];

    /** @var array<string, list<string>> */
    private static array $headingsCache = [];

    public static function resetMemoryState(): void
    {
        self::$headingsCache = [];
        self::bumpApcuEpoch();
    }

    public static function bumpApcuEpoch(): void
    {
        if (!self::isApcuEnabled() || !function_exists('apcu_store')) {
            return;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
        apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
    }

    /**
     * Extracts a `FAQPage` `@graph` node when `>= 2` valid Q&A pairs exist inside an explicit FAQ `<h2>` section.
     *
     * @return array<string, mixed>|null
     */
    public static function extractFaqNode(
        string $sanitizedHtml,
        string $pageTitle,
        string $qualifiedCanonicalUrl,
        string $languageCode,
    ): ?array {
        if ($sanitizedHtml === '' || stripos($sanitizedHtml, '<h2') === false) {
            return null;
        }

        $pairs = self::collectFaqPairs($sanitizedHtml);
        if (count($pairs) < 2) {
            return null;
        }

        $entities = [];
        foreach ($pairs as $pair) {
            $entities[] = [
                '@type'          => 'Question',
                'name'           => $pair['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $pair['answer']],
            ];
        }

        return [
            '@type'      => 'FAQPage',
            '@id'        => $qualifiedCanonicalUrl . '#faq',
            'name'       => $pageTitle,
            'url'        => $qualifiedCanonicalUrl,
            'inLanguage' => $languageCode,
            'mainEntity' => $entities,
        ];
    }

    /**
     * @return list<array{question: string, answer: string}>
     */
    public static function collectFaqPairs(string $html): array
    {
        $chunks = preg_split('/(?=<h2\b)/iu', $html, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chunks)) {
            return [];
        }

        $pairs = [];
        $seen = [];
        foreach ($chunks as $chunk) {
            $body = self::extractFaqSectionBody($chunk);
            if ($body === null) {
                continue;
            }
            foreach (self::extractPairsFromSectionBody($body) as $pair) {
                $dedupKey = mb_strtolower($pair['question'], 'UTF-8');
                if (!isset($seen[$dedupKey])) {
                    $seen[$dedupKey] = true;
                    $pairs[] = $pair;
                }
            }
        }

        return $pairs;
    }

    private static function extractFaqSectionBody(string $chunk): ?string
    {
        if (preg_match('/^<h2\b([^>]*)>(.*?)<\/h2>(.*)$/isu', $chunk, $m) !== 1) {
            return null;
        }

        $attrs = strtolower($m[1]);
        $hasFaqAttr = str_contains($attrs, 'data-faq')
            || preg_match('/\bid\s*=\s*["\']?(?:faq|frequently-asked-questions)\b/', $attrs) === 1;
        $lowerHeading = mb_strtolower(self::normalizePlainText($m[2]), 'UTF-8');
        $hasFaqHeading = in_array($lowerHeading, self::resolveAllowedFaqHeadings(), true)
            || str_starts_with($lowerHeading, 'faq:')
            || str_starts_with($lowerHeading, 'faq -')
            || str_starts_with($lowerHeading, 'faq –');

        return ($hasFaqAttr || $hasFaqHeading) ? $m[3] : null;
    }

    /**
     * @return list<string>
     */
    private static function resolveAllowedFaqHeadings(): array
    {
        $transRoot = dirname(__DIR__, 5) . '/resources/translations';
        $cached = BoundedLruMap::get(self::$headingsCache, $transRoot);
        if (is_array($cached)) {
            return $cached;
        }

        $apcuKey = self::resolveApcuKey($transRoot);
        $apcuCached = self::readApcuHeadings($apcuKey);
        if ($apcuCached !== null) {
            RuntimeMemoryRegistry::register(self::class);
            BoundedLruMap::put(
                self::$headingsCache,
                $transRoot,
                $apcuCached,
                self::MAX_HEADINGS_CACHE_ENTRIES,
                self::class
            );

            return $apcuCached;
        }

        $headings = self::loadLocalizedFaqHeadings($transRoot);
        self::writeApcuHeadings($apcuKey, $headings);
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(
            self::$headingsCache,
            $transRoot,
            $headings,
            self::MAX_HEADINGS_CACHE_ENTRIES,
            self::class
        );

        return $headings;
    }

    /**
     * @return list<string>
     */
    private static function loadLocalizedFaqHeadings(string $transRoot): array
    {
        $headings = self::DEFAULT_FAQ_HEADINGS;
        foreach (glob($transRoot . '/*/cms.php') ?: [] as $file) {
            $catalog = include $file;
            if (!is_array($catalog) || !isset($catalog['faq_section_headings'])) {
                continue;
            }
            foreach (explode('|', (string) $catalog['faq_section_headings']) as $item) {
                $norm = mb_strtolower(trim($item), 'UTF-8');
                if ($norm !== '' && !in_array($norm, $headings, true)) {
                    $headings[] = $norm;
                }
            }
        }

        return $headings;
    }

    private static function isApcuEnabled(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('apcu_enabled') && apcu_enabled();
    }

    private static function resolveApcuKey(string $transRoot): ?string
    {
        if (!self::isApcuEnabled()) {
            return null;
        }
        $rawEpoch = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($rawEpoch) && (int) $rawEpoch > 0 ? (int) $rawEpoch : 1;

        return 'ammonly_inline_faq_headings_v1:' . $epoch . ':' . substr(hash('sha256', $transRoot), 0, 12);
    }

    /** @return list<string>|null */
    private static function readApcuHeadings(?string $apcuKey): ?array
    {
        if ($apcuKey === null || !function_exists('apcu_fetch')) {
            return null;
        }
        $hit = false;
        $val = apcu_fetch($apcuKey, $hit);

        return ($hit && is_array($val)) ? array_values(array_map('strval', $val)) : null;
    }

    /** @param list<string> $headings */
    private static function writeApcuHeadings(?string $apcuKey, array $headings): void
    {
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $headings, self::APCU_TTL_SECONDS);
        }
    }

    /**
     * @return list<array{question: string, answer: string}>
     */
    private static function extractPairsFromSectionBody(string $sectionHtml): array
    {
        $pairs = [];
        $detailsPattern = '/<details\b[^>]*>\s*<summary\b[^>]*>(.*?)<\/summary>(.*?)<\/details>/isu';
        if (preg_match_all($detailsPattern, $sectionHtml, $dm, PREG_SET_ORDER) > 0) {
            foreach ($dm as $match) {
                $pair = self::buildValidatedPair($match[1], $match[2]);
                if ($pair !== null) {
                    $pairs[] = $pair;
                }
            }
        }

        $withoutDetails = (string) preg_replace('/<details\b[^>]*>.*?<\/details>/isu', '', $sectionHtml);
        foreach (preg_split('/(?=<h3\b)/iu', $withoutDetails, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $h3Chunk) {
            if (preg_match('/^<h3\b[^>]*>(.*?)<\/h3>(.*)$/isu', $h3Chunk, $hm) === 1) {
                $pair = self::buildValidatedPair($hm[1], $hm[2]);
                if ($pair !== null) {
                    $pairs[] = $pair;
                }
            }
        }

        return $pairs;
    }

    /**
     * @return array{question: string, answer: string}|null
     */
    private static function buildValidatedPair(string $rawQuestionHtml, string $rawAnswerHtml): ?array
    {
        $question = self::normalizePlainText($rawQuestionHtml);
        $answer = self::normalizePlainText($rawAnswerHtml);
        if ($question === '' || !str_contains($question, '?') || mb_strlen($answer, 'UTF-8') < 10) {
            return null;
        }

        return ['question' => $question, 'answer' => $answer];
    }

    private static function normalizePlainText(string $rawHtml): string
    {
        $decoded = html_entity_decode(strip_tags($rawHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $decoded));
    }
}
