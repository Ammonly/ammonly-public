<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Domain\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable tier-agnostic sitemap entry DTO supporting standard sitemaps and Google Video Sitemap `<video:video>`.
 */
final readonly class SitemapUrlEntryDto
{
    /**
     * @param list<array{
     *     id?: string, title: string, embed_url: string, thumbnail_url: string,
     *     description?: string, publication_date?: ?string
     * }> $videos
     */
    public function __construct(
        public string $loc,
        public string $changefreq = 'weekly',
        public string $priority = '0.7',
        public ?string $lastmod = null,
        public array $videos = [],
    ) {
    }
}
