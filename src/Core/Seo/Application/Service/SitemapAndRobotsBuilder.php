<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Seo\Domain\DTO\SitemapUrlEntryDto;

/**
 * Tier-agnostic `robots.txt` & XML Sitemap (`sitemap.xml` + Google Video Sitemap `<video:video>`) Builder.
 *
 * Enforces 1:1 parity with canonical URLs, real ISO-8601 `<lastmod>` timestamps,
 * duplicate `<loc>` elimination, and fail-closed `Disallow: /` when tier indexing is disabled.
 */
final readonly class SitemapAndRobotsBuilder
{
    private const string XML_HEADER = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    private const string SITEMAP_NS = 'https://www.sitemaps.org/schemas/sitemap/0.9';
    private const string VIDEO_NS = 'https://www.google.com/schemas/sitemap-video/1.1';
    private const string ATOM_NS = 'http://www.w3.org/2005/Atom';

    /**
     * @param list<string> $allowPaths
     * @param list<string> $disallowPaths
     */
    public function buildRobotsTxt(
        string $baseUrl,
        string $prefix,
        bool $isIndexable = true,
        array $allowPaths = [],
        array $disallowPaths = ['/api/'],
        string $headerLabel = 'Ammonly Tier'
    ): string {
        if (!$isIndexable) {
            return "# {$headerLabel} robots.txt (Search Engine Indexing Disabled)\n"
                . "User-agent: *\n"
                . "Disallow: /\n";
        }

        $lines = ["# {$headerLabel} robots.txt", 'User-agent: *', 'Allow: /'];
        foreach ($allowPaths as $allow) {
            $clean = trim($allow);
            if ($clean !== '') {
                $lines[] = 'Allow: ' . $clean;
            }
        }
        foreach ($disallowPaths as $disallow) {
            $clean = trim($disallow);
            if ($clean !== '') {
                $lines[] = 'Disallow: ' . $clean;
            }
        }
        $lines[] = '';
        $lines[] = 'Sitemap: ' . rtrim($baseUrl, '/') . $prefix . '/sitemap.xml';

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<SitemapUrlEntryDto> $entries
     */
    public function buildSitemapXml(string $baseUrl, array $entries): string
    {
        $today = date('Y-m-d');
        $xmlNodes = [];
        $seenLocs = [];
        $hasVideoEntries = false;

        foreach ($entries as $entry) {
            $qualifiedLoc = $this->qualifyUrl($entry->loc, $baseUrl);
            if ($qualifiedLoc === '' || isset($seenLocs[$qualifiedLoc])) {
                continue;
            }
            $seenLocs[$qualifiedLoc] = true;
            $lastmod = $this->normalizeLastMod($entry->lastmod, $today);
            $videoXml = $this->renderVideoBlocksXml($entry->videos, $baseUrl);
            if ($videoXml !== '') {
                $hasVideoEntries = true;
            }
            $escapedLoc = $this->escXml($qualifiedLoc);
            $xmlNodes[] = "  <url>\n"
                . "    <loc>{$escapedLoc}</loc>\n"
                . "    <lastmod>{$this->escXml($lastmod)}</lastmod>\n"
                . "    <changefreq>{$this->escXml($entry->changefreq)}</changefreq>\n"
                . "    <priority>{$this->escXml($entry->priority)}</priority>\n"
                . $videoXml
                . '  </url>';
        }

        $nsAttr = 'xmlns="' . self::SITEMAP_NS . '"'
            . ($hasVideoEntries ? ' xmlns:video="' . self::VIDEO_NS . '"' : '');

        return self::XML_HEADER
            . "<urlset {$nsAttr}>\n"
            . ($xmlNodes !== [] ? implode("\n", $xmlNodes) . "\n" : '')
            . '</urlset>';
    }

    public static function isNoindexDirective(?string $metaRobots): bool
    {
        return $metaRobots !== null && stripos($metaRobots, 'noindex') !== false;
    }

    /**
     * Builds an editorial RSS 2.0 + Atom self-link XML feed via streaming `XMLWriter`.
     *
     * @param list<array{
     *     title: string,
     *     url: string,
     *     summary: string,
     *     published_at?: ?string,
     *     author?: ?string,
     *     tags?: list<string>
     * }> $items
     */
    public function buildBlogRssXml(
        string $baseUrl,
        string $feedPath,
        string $channelTitle,
        string $channelDescription,
        array $items,
    ): string {
        $selfUrl = $this->qualifyUrl($feedPath, $baseUrl);
        $siteLink = rtrim($baseUrl, '/') . '/';
        $w = new \XMLWriter();
        $w->openMemory();
        $w->startDocument('1.0', 'UTF-8');
        $w->setIndent(true);
        $w->startElement('rss');
        $w->writeAttribute('version', '2.0');
        $w->writeAttribute('xmlns:atom', self::ATOM_NS);
        $w->startElement('channel');
        $w->writeElement('title', $channelTitle);
        $w->writeElement('link', $siteLink);
        $w->writeElement('description', $channelDescription);
        $w->startElement('atom:link');
        $w->writeAttribute('href', $selfUrl);
        $w->writeAttribute('rel', 'self');
        $w->writeAttribute('type', 'application/rss+xml');
        $w->endElement();

        foreach ($items as $item) {
            $itemUrl = $this->qualifyUrl($item['url'], $baseUrl);
            if ($itemUrl === '') {
                continue;
            }
            $w->startElement('item');
            $w->writeElement('title', $item['title']);
            $w->writeElement('link', $itemUrl);
            $w->startElement('guid');
            $w->writeAttribute('isPermaLink', 'true');
            $w->text($itemUrl);
            $w->endElement();
            $w->writeElement('description', $item['summary']);
            $pubRaw = trim((string) ($item['published_at'] ?? ''));
            $pubTs = $pubRaw !== '' ? strtotime($pubRaw) : false;
            if ($pubTs !== false) {
                $w->writeElement('pubDate', date(DATE_RSS, $pubTs));
            }
            foreach ($item['tags'] ?? [] as $tag) {
                if (trim($tag) !== '') {
                    $w->writeElement('category', trim($tag));
                }
            }
            $w->endElement();
        }

        $w->endElement();
        $w->endElement();
        $w->endDocument();

        return $w->outputMemory();
    }

    /**
     * @param list<array{
     *     id?: string, title: string, embed_url: string, thumbnail_url: string,
     *     description?: string, publication_date?: ?string
     * }> $videos
     */
    private function renderVideoBlocksXml(array $videos, string $baseUrl): string
    {
        $blocks = '';
        foreach ($videos as $vid) {
            $thumbRaw = trim($vid['thumbnail_url']);
            if ($thumbRaw === '') {
                continue;
            }
            $thumb = $this->qualifyUrl($thumbRaw, $baseUrl);
            $desc = trim((string) ($vid['description'] ?? $vid['title']));
            $pubIso = $this->normalizeIsoAtom($vid['publication_date'] ?? null);
            $blocks .= "    <video:video>\n"
                . '      <video:thumbnail_loc>' . $this->escXml($thumb) . "</video:thumbnail_loc>\n"
                . '      <video:title>' . $this->escXml($vid['title']) . "</video:title>\n"
                . '      <video:description>' . $this->escXml($desc) . "</video:description>\n"
                . '      <video:player_loc>' . $this->escXml($vid['embed_url']) . "</video:player_loc>\n"
                . ($pubIso !== null ? "      <video:publication_date>{$pubIso}</video:publication_date>\n" : '')
                . "    </video:video>\n";
        }

        return $blocks;
    }

    private function normalizeLastMod(?string $rawDate, string $fallback): string
    {
        $trimmed = trim((string) ($rawDate ?? ''));
        $ts = $trimmed !== '' ? strtotime($trimmed) : false;

        return $ts !== false ? date('Y-m-d', $ts) : $fallback;
    }

    private function normalizeIsoAtom(?string $rawDate): ?string
    {
        $trimmed = trim((string) ($rawDate ?? ''));
        $ts = $trimmed !== '' ? strtotime($trimmed) : false;

        return $ts !== false ? date(DATE_ATOM, $ts) : null;
    }

    private function qualifyUrl(string $url, string $baseUrl): string
    {
        $clean = trim($url);
        if ($clean === '') {
            return '';
        }

        return str_starts_with($clean, 'http') ? $clean : rtrim($baseUrl, '/') . '/' . ltrim($clean, '/');
    }

    private function escXml(string $val): string
    {
        return htmlspecialchars($val, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }
}
