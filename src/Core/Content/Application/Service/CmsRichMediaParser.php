<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\RichMediaIntegrationProviderInterface;
use App\Core\Security\Http\IpAddressClassifier;
use App\Core\Security\Http\SsrfGuard;
use App\Shared\Http\SafeUriParser;

/**
 * Tier-agnostic Rich Media & Code Shield Parser for CMS & Knowledge Base Articles.
 *
 * - Protects `<pre>` and `<code>` blocks from inline shortcode/token expansion (`{{ ... }}`).
 * - Renders `{{ video:youtube id="11_CHAR_ID" title="..." start=0 poster="/..." }}` as a
 *   zero-network GDPR/CWV Lite Video Facade driven strictly by `#80 Integrations` (`youtube_embed`).
 * - Extracts structured video metadata for Schema.org `VideoObject`, Google Video Sitemaps, and CSP `frame-src`.
 */
final readonly class CmsRichMediaParser
{
    private const string PRE_BLOCK_REGEX = '#<pre\b[^>]*>.*?</pre>#is';
    private const string CODE_BLOCK_REGEX = '#<code\b[^>]*>.*?</code>#is';
    private const string VIDEO_TAG_REGEX = '/\{\{\s*video:([a-z0-9_-]+)((?:\s+[^}]*)?)\s*\}\}/i';
    private const string VIDEO_ID_REGEX = '/^[A-Za-z0-9_-]{11}$/';
    private const string ATTR_REGEX = '/([a-z0-9_]+)=(?:"([^"]*)"|\'([^\']*)\'|(\S+))/i';

    public function __construct(
        private ?RichMediaIntegrationProviderInterface $integrationProvider = null,
    ) {
    }

    /**
     * Replaces `<pre>...</pre>` and `<code>...</code>` segments with opaque placeholders.
     *
     * @return array{html: string, placeholders: array<string, string>}
     */
    public function shieldCodeBlocks(string $html): array
    {
        if (!str_contains($html, '<pre') && !str_contains($html, '<code')) {
            return ['html' => $html, 'placeholders' => []];
        }
        $placeholders = [];
        $seq = 0;
        $replace = static function (array $m) use (&$placeholders, &$seq): string {
            $token = "\x02AMMONLY_CODE_SHIELD_" . (++$seq) . "\x03";
            $placeholders[$token] = $m[0];
            return $token;
        };
        $step1 = (string) preg_replace_callback(self::PRE_BLOCK_REGEX, $replace, $html);
        $step2 = (string) preg_replace_callback(self::CODE_BLOCK_REGEX, $replace, $step1);

        return ['html' => $step2, 'placeholders' => $placeholders];
    }

    /** @param array<string, string> $placeholders */
    public function restoreCodeBlocks(string $html, array $placeholders): string
    {
        return $placeholders === [] ? $html : strtr($html, $placeholders);
    }

    public function stripCodeBlocks(string $html): string
    {
        $withoutPre = (string) preg_replace(self::PRE_BLOCK_REGEX, ' ', $html);
        return (string) preg_replace(self::CODE_BLOCK_REGEX, ' ', $withoutPre);
    }

    public function renderVideoShortcodes(string $shieldedHtml): string
    {
        if (!str_contains($shieldedHtml, 'video:')) {
            return $shieldedHtml;
        }
        $cfg = $this->resolveActiveYoutubeConfig();

        return (string) preg_replace_callback(
            self::VIDEO_TAG_REGEX,
            fn(array $m): string => $this->renderSingleVideoTag(strtolower($m[1]), $m[2], $cfg),
            $shieldedHtml
        );
    }

    /**
     * @return list<array{
     *     id: string, title: string, embed_url: string, thumbnail_url: string,
     *     start: int, upload_date: ?string
     * }>
     */
    public function extractEmbeddedVideos(
        string $rawHtml,
        string $fallbackTitle = 'Video',
        ?string $uploadDate = null
    ): array {
        $clean = $this->stripCodeBlocks($rawHtml);
        if (!str_contains($clean, 'video:')) {
            return [];
        }
        $cfg = $this->resolveActiveYoutubeConfig();
        if ($cfg === null || preg_match_all(self::VIDEO_TAG_REGEX, $clean, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }

        $videos = [];
        foreach ($matches as $m) {
            $provider = strtolower($m[1]);
            if ($provider !== 'youtube' && $provider !== 'youtube_embed') {
                continue;
            }
            $attrs = $this->parseAttributes($m[2]);
            $videoId = trim((string) ($attrs['id'] ?? ''));
            if (preg_match(self::VIDEO_ID_REGEX, $videoId) !== 1) {
                continue;
            }
            $start = max(0, min(86400, (int) ($attrs['start'] ?? 0)));
            $title = trim((string) ($attrs['title'] ?? ''));
            $poster = $this->resolvePosterUrl($videoId, (string) ($attrs['poster'] ?? ''), $cfg['thumbnail_base']);
            $videos[] = [
                'id'            => $videoId,
                'title'         => $title !== '' ? $title : $fallbackTitle,
                'embed_url'     => $this->buildEmbedUrl($cfg['embed_base'], $videoId, $start, false),
                'thumbnail_url' => $poster,
                'start'         => $start,
                'upload_date'   => $uploadDate,
            ];
        }

        return $videos;
    }

    /** @return list<string> */
    public function collectAllowedFrameOrigins(string $rawHtml): array
    {
        if ($this->extractEmbeddedVideos($rawHtml) === []) {
            return [];
        }
        $cfg = $this->resolveActiveYoutubeConfig();

        return $cfg !== null ? [$cfg['origin']] : [];
    }

    /**
     * @param array{embed_base: string, origin: string, thumbnail_base: string, autoplay: bool}|null $cfg
     */
    private function renderSingleVideoTag(string $provider, string $rawAttrs, ?array $cfg): string
    {
        $attrs = $this->parseAttributes($rawAttrs);
        $videoId = trim((string) ($attrs['id'] ?? ''));
        $isSupported = ($provider === 'youtube' || $provider === 'youtube_embed')
            && preg_match(self::VIDEO_ID_REGEX, $videoId) === 1;
        if (!$isSupported) {
            return '';
        }
        $rawTitle = trim((string) ($attrs['title'] ?? ''));
        $safeTitle = htmlspecialchars($rawTitle !== '' ? $rawTitle : 'Video tutorial', ENT_QUOTES, 'UTF-8');
        if ($cfg === null) {
            return '<figure class="cms-video-embed cms-video-embed--inactive my-4 p-4 rounded-4 border '
                . 'text-center" data-cms-video-inactive="1">'
                . '<div class="small text-body-secondary"><i class="bi bi-play-btn me-1" aria-hidden="true"></i>'
                . $safeTitle . '</div></figure>';
        }

        $start = max(0, min(86400, (int) ($attrs['start'] ?? 0)));
        $embedUrl = htmlspecialchars(
            $this->buildEmbedUrl($cfg['embed_base'], $videoId, $start, $cfg['autoplay']),
            ENT_QUOTES,
            'UTF-8'
        );
        $poster = $this->resolvePosterUrl($videoId, (string) ($attrs['poster'] ?? ''), $cfg['thumbnail_base']);
        $posterImg = $poster !== ''
            ? '<img src="' . htmlspecialchars($poster, ENT_QUOTES, 'UTF-8') . '" alt="' . $safeTitle
                . '" class="cms-video-poster w-100 h-100 object-fit-cover" loading="lazy" decoding="async">'
            : '';

        return '<figure class="cms-video-embed my-4" data-cms-video="1" data-embed-src="' . $embedUrl
            . '" data-video-title="' . $safeTitle . '">'
            . '<div class="cms-video-facade ratio ratio-16x9 rounded-4 overflow-hidden position-relative bg-dark">'
            . $posterImg
            . '<button type="button" class="cms-video-play-btn border-0 bg-transparent d-flex flex-column '
            . 'align-items-center justify-content-center w-100 h-100 text-white" aria-label="Play video: '
            . $safeTitle . '">'
            . '<span class="cms-video-play-icon rounded-circle d-inline-flex align-items-center '
            . 'justify-content-center mb-2" aria-hidden="true"><i class="bi bi-play-fill fs-2"></i></span>'
            . '<span class="cms-video-caption small fw-semibold px-3 text-center">' . $safeTitle . '</span>'
            . '</button></div></figure>';
    }

    /** @return array{embed_base: string, origin: string, thumbnail_base: string, autoplay: bool}|null */
    private function resolveActiveYoutubeConfig(): ?array
    {
        $row = $this->integrationProvider?->findActiveIntegration('youtube_embed');
        $validated = $row !== null ? $this->validatePublicHttpsBaseUrl($row['api_url']) : null;
        if ($row === null || $validated === null) {
            return null;
        }
        $cfg = $row['config'];
        $rawThumb = isset($cfg['thumbnail_base_url']) && is_string($cfg['thumbnail_base_url'])
            ? $this->validatePublicHttpsBaseUrl($cfg['thumbnail_base_url'])
            : null;
        $autoplay = !isset($cfg['autoplay_on_click']) || (bool) $cfg['autoplay_on_click'];

        return [
            'embed_base'     => $validated['base'],
            'origin'         => $validated['origin'],
            'thumbnail_base' => $rawThumb !== null ? $rawThumb['base'] : '',
            'autoplay'       => $autoplay,
        ];
    }

    /** @return array{base: string, origin: string}|null */
    private function validatePublicHttpsBaseUrl(string $rawUrl): ?array
    {
        $trimmed = rtrim(trim($rawUrl), '/');
        $parsed = $trimmed !== '' ? SafeUriParser::parse($trimmed) : null;
        $scheme = $parsed !== null ? strtolower((string) ($parsed->scheme ?? '')) : '';
        $host = $parsed !== null ? strtolower((string) ($parsed->host ?? '')) : '';
        if (
            $parsed === null
            || $scheme !== 'https'
            || $host === ''
            || $parsed->hasCredentials()
            || $parsed->query !== null
            || $parsed->fragment !== null
            || IpAddressClassifier::isLocalHostname($host)
            || IpAddressClassifier::isCloudMetadataTarget($host)
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && !SsrfGuard::isPublicIp($host))
            || preg_match('/^[a-z0-9.-]+$/', $host) !== 1
        ) {
            return null;
        }
        $path = rtrim((string) ($parsed->path ?? ''), '/');
        if ($path !== '' && preg_match('#^/[A-Za-z0-9/_-]+$#', $path) !== 1) {
            return null;
        }

        return ['base' => 'https://' . $host . $path, 'origin' => 'https://' . $host];
    }

    private function buildEmbedUrl(string $embedBase, string $videoId, int $start, bool $autoplay): string
    {
        $query = ['rel' => '0', 'modestbranding' => '1'];
        if ($autoplay) {
            $query['autoplay'] = '1';
        }
        if ($start > 0) {
            $query['start'] = (string) $start;
        }

        return $embedBase . '/' . $videoId . '?' . http_build_query($query);
    }

    private function resolvePosterUrl(string $videoId, string $customPoster, string $thumbnailBase): string
    {
        $cleanPoster = trim($customPoster);
        if (
            $cleanPoster !== ''
            && str_starts_with($cleanPoster, '/')
            && !str_starts_with($cleanPoster, '//')
            && !str_contains($cleanPoster, '..')
            && preg_match('#^/[A-Za-z0-9._/-]+$#', $cleanPoster) === 1
        ) {
            return $cleanPoster;
        }

        return $thumbnailBase !== '' ? ($thumbnailBase . '/' . $videoId . '/hqdefault.jpg') : '';
    }

    /** @return array<string, string> */
    private function parseAttributes(string $rawAttrs): array
    {
        $out = [];
        $decoded = html_entity_decode($rawAttrs, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($decoded) !== '' && preg_match_all(self::ATTR_REGEX, $decoded, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $out[strtolower($m[1])] = $this->firstNonEmptyAttrValue([
                    $m[2] ?? '',
                    $m[3] ?? '',
                    $m[4] ?? '',
                ]);
            }
        }

        return $out;
    }

    /** @param list<string> $candidates */
    private function firstNonEmptyAttrValue(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }
}
