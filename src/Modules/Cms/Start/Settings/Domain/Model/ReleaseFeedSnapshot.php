<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Domain\Security\SafeCmsUrlSanitizer;

/**
 * Immutable sanitized snapshot of an external software release version and its downloadable artifacts.
 *
 * @package App\Modules\Cms\Start\Settings\Domain\Model
 */
final readonly class ReleaseFeedSnapshot
{
    private const string VERSION_TAG_PATTERN = '/^[vV]?[0-9A-Za-z._+-]{1,48}$/';
    private const array ALLOWED_ASSET_SLOTS = ['zip', 'tar_gz', 'sig', 'sha256', 'sbom'];

    public string $versionTag;
    public string $releaseTitle;
    public string $publishedDate;
    public string $releaseUrl;
    /** @var array<string, string> */
    public array $assets;

    /**
     * @param array<string, mixed> $assets
     */
    public function __construct(
        string $versionTag,
        string $releaseTitle = '',
        string $publishedDate = '',
        string $releaseUrl = '',
        array $assets = [],
        public bool $isPrerelease = false,
    ) {
        $this->versionTag = self::sanitizeVersionTag($versionTag);
        $cleanTitle = trim(strip_tags($releaseTitle));
        $this->releaseTitle = mb_substr($cleanTitle !== '' ? $cleanTitle : $this->versionTag, 0, 120, 'UTF-8');
        $this->publishedDate = self::normalizeDate($publishedDate);
        $this->releaseUrl = self::sanitizeHttpsUrl($releaseUrl);
        $this->assets = self::sanitizeAssetMap($assets);
    }

    public function isValid(): bool
    {
        return $this->versionTag !== '';
    }

    public static function sanitizeVersionTag(string $rawTag): string
    {
        $trimmed = trim($rawTag);

        return preg_match(self::VERSION_TAG_PATTERN, $trimmed) === 1 ? $trimmed : '';
    }

    public static function sanitizeHttpsUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        if (!str_starts_with(strtolower($trimmed), 'https://')) {
            return '';
        }

        return SafeCmsUrlSanitizer::sanitize($trimmed, '');
    }

    /**
     * @return array{
     *     version_tag: string,
     *     release_title: string,
     *     published_date: string,
     *     release_url: string,
     *     assets: array<string, string>,
     *     is_prerelease: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'version_tag'    => $this->versionTag,
            'release_title'  => $this->releaseTitle,
            'published_date' => $this->publishedDate,
            'release_url'    => $this->releaseUrl,
            'assets'         => $this->assets,
            'is_prerelease'  => $this->isPrerelease,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $snapshot = new self(
            versionTag: (string) ($data['version_tag'] ?? ''),
            releaseTitle: (string) ($data['release_title'] ?? ''),
            publishedDate: (string) ($data['published_date'] ?? ''),
            releaseUrl: (string) ($data['release_url'] ?? ''),
            assets: is_array($data['assets'] ?? null) ? $data['assets'] : [],
            isPrerelease: !empty($data['is_prerelease']),
        );

        return $snapshot->isValid() ? $snapshot : null;
    }

    private static function normalizeDate(string $rawDate): string
    {
        $clean = trim($rawDate);
        if ($clean === '') {
            return '';
        }
        $ts = strtotime($clean);

        return $ts !== false ? gmdate('Y-m-d', $ts) : '';
    }

    /**
     * @param array<string, mixed> $rawAssets
     * @return array<string, string>
     */
    private static function sanitizeAssetMap(array $rawAssets): array
    {
        $sanitized = [];
        foreach (self::ALLOWED_ASSET_SLOTS as $slot) {
            $candidate = is_string($rawAssets[$slot] ?? null) ? self::sanitizeHttpsUrl($rawAssets[$slot]) : '';
            if ($candidate !== '') {
                $sanitized[$slot] = $candidate;
            }
        }

        return $sanitized;
    }
}
