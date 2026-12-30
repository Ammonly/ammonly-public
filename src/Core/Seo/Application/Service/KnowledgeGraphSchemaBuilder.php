<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\PageNodeInterface;

/**
 * Tier-agnostic Schema.org JSON-LD `@graph` Builder for CMS & Knowledge Base Pages (`TechArticle` / `Article`,
 * `BreadcrumbList`, `VideoObject`, and `CollectionPage`).
 */
final readonly class KnowledgeGraphSchemaBuilder
{
    private const int JSON_SAFE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    private const array ALLOWED_ARTICLE_TYPES = ['Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'WebPage'];

    private string $normalizedContextUrl;

    public function __construct(
        string $schemaContextUrl = '',
        private string $defaultLanguage = 'en',
        private string $defaultPublisherName = 'Ammonly',
        private string $defaultPublisherLogoUrl = '',
    ) {
        $this->normalizedContextUrl = rtrim(trim($schemaContextUrl), '/');
    }

    public function hasActiveContextUrl(): bool
    {
        return $this->normalizedContextUrl !== '';
    }

    public function defaultPublisherName(): string
    {
        return $this->defaultPublisherName;
    }

    public function defaultPublisherLogoUrl(): string
    {
        return $this->defaultPublisherLogoUrl;
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     * @param list<array{
     *     id: string, title: string, embed_url: string, thumbnail_url: string,
     *     start?: int, upload_date?: ?string
     * }> $embeddedVideos
     */
    public function buildArticleGraphJsonLd(
        PageNodeInterface $page,
        string $canonicalUrl,
        array $breadcrumbs = [],
        array $embeddedVideos = [],
        ?string $articleSection = null,
        string $publisherName = '',
        string $baseUrl = '',
    ): string {
        if ($this->normalizedContextUrl === '') {
            return '';
        }
        $effPublisher = $this->resolveEffectivePublisher($publisherName);
        $effLogo = trim($this->defaultPublisherLogoUrl);
        $qualifiedCanonical = $this->qualifyUrl($canonicalUrl, $baseUrl);
        $articleNode = $this->buildArticleNode(
            $page,
            $qualifiedCanonical,
            $effPublisher,
            $articleSection,
            $effLogo !== '' ? $this->qualifyUrl($effLogo, $baseUrl) : '',
            $baseUrl
        );
        $videoNodes = $this->buildVideoNodes(
            $embeddedVideos,
            $page,
            $this->formatIso8601($page->pagePublishUp() ?? $page->pageCreatedAt())
        );
        if ($videoNodes !== []) {
            $articleNode['video'] = $videoNodes;
        }
        $graph = [$articleNode];
        if ($breadcrumbs !== []) {
            $graph[] = $this->buildBreadcrumbNode($breadcrumbs, $baseUrl);
        }
        if ($page->pageSchemaType() !== 'FAQPage') {
            $inlineFaq = InlineFaqSchemaExtractor::extractFaqNode(
                $page->pageContent(),
                $page->pageTitle(),
                $qualifiedCanonical,
                (string) $articleNode['inLanguage']
            );
            if ($inlineFaq !== null) {
                $graph[] = $inlineFaq;
            }
        }

        return (string) json_encode(
            ['@context' => $this->normalizedContextUrl, '@graph' => $graph],
            self::JSON_SAFE_FLAGS
        );
    }

    /** @param list<array{label: string, url: string}> $breadcrumbs */
    public function buildCollectionPageJsonLd(
        string $title, ?string $description, string $canonicalUrl, array $breadcrumbs = [], string $baseUrl = ''
    ): string {
        if ($this->normalizedContextUrl === '') {
            return '';
        }
        $node = [
            '@type' => 'CollectionPage', 'name' => $title, 'description' => trim((string) ($description ?? '')),
            'url' => $this->qualifyUrl($canonicalUrl, $baseUrl), 'inLanguage' => $this->defaultLanguage,
        ];
        if ($breadcrumbs !== []) {
            return (string) json_encode([
                '@context' => $this->normalizedContextUrl,
                '@graph'   => [$node, $this->buildBreadcrumbNode($breadcrumbs, $baseUrl)],
            ], self::JSON_SAFE_FLAGS);
        }

        return (string) json_encode(
            array_merge(['@context' => $this->normalizedContextUrl], $node), self::JSON_SAFE_FLAGS
        );
    }

    /**
     * @param list<PageNodeInterface>                 $qaArticles
     * @param list<array{label: string, url: string}> $breadcrumbs
     */
    public function buildFaqPageJsonLd(
        string $title, array $qaArticles, string $canonicalUrl, array $breadcrumbs = [], string $baseUrl = ''
    ): string {
        if ($this->normalizedContextUrl === '') {
            return '';
        }
        $entities = [];
        foreach ($qaArticles as $item) {
            $question = trim($item->pageTitle());
            $answer = trim((string) preg_replace('/\s+/u', ' ', strip_tags($item->pageContent())));
            if ($question !== '' && $answer !== '') {
                $entities[] = [
                    '@type' => 'Question', 'name' => $question,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
                ];
            }
        }
        $faqNode = [
            '@type' => 'FAQPage', 'name' => $title, 'url' => $this->qualifyUrl($canonicalUrl, $baseUrl),
            'inLanguage' => $this->defaultLanguage, 'mainEntity' => $entities,
        ];
        $graph = $breadcrumbs !== [] ? [$faqNode, $this->buildBreadcrumbNode($breadcrumbs, $baseUrl)] : [$faqNode];

        return (string) json_encode(
            ['@context' => $this->normalizedContextUrl, '@graph' => $graph], self::JSON_SAFE_FLAGS
        );
    }

    /**
     * @param array<string, mixed>                    $contactMeta
     * @param list<array{label: string, url: string}> $breadcrumbs
     */
    public function buildContactPageJsonLd(
        string $title, ?string $description, string $canonicalUrl,
        array $contactMeta = [], array $breadcrumbs = [], string $baseUrl = ''
    ): string {
        if ($this->normalizedContextUrl === '') {
            return '';
        }
        $contactPoint = ['@type' => 'ContactPoint', 'contactType' => 'customer support'];
        if (!empty($contactMeta['contact_phone']) && is_string($contactMeta['contact_phone'])) {
            $contactPoint['telephone'] = $contactMeta['contact_phone'];
        }
        if (!empty($contactMeta['contact_email']) && is_string($contactMeta['contact_email'])) {
            $contactPoint['email'] = $contactMeta['contact_email'];
        }
        $node = [
            '@type' => 'ContactPage', 'name' => $title, 'description' => trim((string) ($description ?? '')),
            'url' => $this->qualifyUrl($canonicalUrl, $baseUrl), 'inLanguage' => $this->defaultLanguage,
            'mainEntity' => array_merge(
                ['@type' => 'Organization', 'name' => $title, 'contactPoint' => [$contactPoint]],
                !empty($contactMeta['contact_address']) && is_string($contactMeta['contact_address'])
                    ? ['address' => $contactMeta['contact_address']] : []
            ),
        ];
        $graph = $breadcrumbs !== [] ? [$node, $this->buildBreadcrumbNode($breadcrumbs, $baseUrl)] : [$node];

        return (string) json_encode(
            ['@context' => $this->normalizedContextUrl, '@graph' => $graph], self::JSON_SAFE_FLAGS
        );
    }

    private function resolveEffectivePublisher(string $publisherName): string
    {
        $explicit = trim($publisherName);
        if ($explicit !== '') {
            return $explicit;
        }

        return $this->defaultPublisherName !== '' ? $this->defaultPublisherName : 'Ammonly';
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, mixed>}
     */
    private function buildAuthorAndPublisherNodes(
        PageNodeInterface $page,
        string $publisherName,
        string $qualifiedLogoUrl,
    ): array {
        $rawAuthor = trim((string) ($page->pageAuthorName() ?? ''));
        $isPerson = $rawAuthor !== '' && strcasecmp($rawAuthor, $publisherName) !== 0;
        $authorNode = [
            '@type' => $isPerson ? 'Person' : 'Organization',
            'name'  => $isPerson ? $rawAuthor : $publisherName,
        ];
        $publisherNode = ['@type' => 'Organization', 'name' => $publisherName];
        if ($qualifiedLogoUrl !== '') {
            $publisherNode['logo'] = ['@type' => 'ImageObject', 'url' => $qualifiedLogoUrl];
        }

        return [$authorNode, $publisherNode];
    }

    /** @return array<string, mixed> */
    private function buildArticleNode(
        PageNodeInterface $page,
        string $canonicalUrl,
        string $publisherName,
        ?string $articleSection,
        string $qualifiedLogoUrl = '',
        string $baseUrl = '',
    ): array {
        $rawType = $page->pageSchemaType();
        $schemaType = in_array($rawType, self::ALLOWED_ARTICLE_TYPES, true) ? $rawType : 'Article';
        $plainWords = preg_split('/\s+/u', trim(strip_tags($page->pageContent())), -1, PREG_SPLIT_NO_EMPTY);
        $wordCount = is_array($plainWords) ? count($plainWords) : 0;
        [$authorNode, $publisherNode] = $this->buildAuthorAndPublisherNodes($page, $publisherName, $qualifiedLogoUrl);

        $langCode = $page->pageLanguageCode();
        $excerpt = trim((string) ($page->pageExcerpt() ?? ''));
        $payload = [
            '@type'            => $schemaType,
            'headline'         => $page->pageMetaTitle() ?: $page->pageTitle(),
            'description'      => $page->pageMetaDescription() ?: $excerpt,
            'url'              => $canonicalUrl,
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonicalUrl],
            'inLanguage'       => $langCode !== '*' ? $langCode : $this->defaultLanguage,
            'author'           => $authorNode,
            'publisher'        => $publisherNode,
        ];

        return $this->enrichOptionalArticleFields($payload, $page, $excerpt, $wordCount, $articleSection, $baseUrl);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function enrichOptionalArticleFields(
        array $payload,
        PageNodeInterface $page,
        string $excerpt,
        int $wordCount,
        ?string $articleSection,
        string $baseUrl,
    ): array {
        if ($excerpt !== '') {
            $payload['abstract'] = $excerpt;
        }
        $tags = $page->pageTags();
        if ($tags !== []) {
            $payload['keywords'] = $tags;
        }
        if ($wordCount > 0) {
            $payload['wordCount'] = $wordCount;
        }
        if ($articleSection !== null && trim($articleSection) !== '') {
            $payload['articleSection'] = trim($articleSection);
        }
        $imageUrl = $page->pageImageUrl();
        if ($imageUrl !== null && $imageUrl !== '') {
            $payload['image'] = [$this->qualifyUrl($imageUrl, $baseUrl)];
        }
        $pubDate = $this->formatIso8601($page->pagePublishUp() ?? $page->pageCreatedAt());
        if ($pubDate !== null) {
            $payload['datePublished'] = $pubDate;
        }
        $modDate = $this->formatIso8601($page->pageUpdatedAt());
        if ($modDate !== null) {
            $payload['dateModified'] = $modDate;
        }

        return $payload;
    }

    /**
     * @param list<array{
     *     id: string, title: string, embed_url: string, thumbnail_url: string,
     *     start?: int, upload_date?: ?string
     * }> $videos
     * @return list<array<string, mixed>>
     */
    private function buildVideoNodes(array $videos, PageNodeInterface $page, ?string $fallbackUploadDate): array
    {
        $nodes = [];
        $desc = $page->pageMetaDescription() ?: ($page->pageExcerpt() ?: $page->pageTitle());
        foreach ($videos as $vid) {
            $node = [
                '@type'       => 'VideoObject',
                'name'        => $vid['title'] !== '' ? $vid['title'] : $page->pageTitle(),
                'description' => $desc,
                'embedUrl'    => $vid['embed_url'],
            ];
            if ($vid['thumbnail_url'] !== '') {
                $node['thumbnailUrl'] = [$vid['thumbnail_url']];
            }
            $uploadIso = $this->formatIso8601($vid['upload_date'] ?? null) ?? $fallbackUploadDate;
            if ($uploadIso !== null) {
                $node['uploadDate'] = $uploadIso;
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     * @return array<string, mixed>
     */
    private function buildBreadcrumbNode(array $breadcrumbs, string $baseUrl): array
    {
        $elements = [];
        foreach (array_values($breadcrumbs) as $idx => $crumb) {
            $elements[] = [
                '@type'    => 'ListItem',
                'position' => $idx + 1,
                'name'     => (string) ($crumb['label'] ?? ''),
                'item'     => $this->qualifyUrl((string) ($crumb['url'] ?? ''), $baseUrl),
            ];
        }

        return ['@type' => 'BreadcrumbList', 'itemListElement' => $elements];
    }

    private function qualifyUrl(string $url, string $baseUrl): string
    {
        $cleanBase = rtrim(trim($baseUrl), '/');
        return ($cleanBase !== '' && str_starts_with($url, '/')) ? $cleanBase . $url : $url;
    }

    private function formatIso8601(?string $rawDate): ?string
    {
        $trimmed = trim((string) ($rawDate ?? ''));
        if ($trimmed === '') {
            return null;
        }
        $ts = strtotime($trimmed);

        return $ts !== false ? date(DATE_ATOM, $ts) : $trimmed;
    }
}
