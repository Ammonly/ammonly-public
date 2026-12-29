<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Domain\Model\ReleaseFeedSnapshot;
use SimpleXMLElement;

/**
 * Pure parser converting upstream release JSON manifests, GitHub-compatible Releases JSON,
 * or Atom 1.0 XML feeds into sanitized `ReleaseFeedSnapshot` value objects.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Service
 */
final readonly class ReleaseFeedParser
{
    public const string DRIVER_RELEASES_JSON = 'github_releases_json';
    public const string DRIVER_ATOM = 'github_atom';
    public const string DRIVER_JSON_POINTER = 'json_pointer';
    public const array SUPPORTED_DRIVERS = [
        self::DRIVER_RELEASES_JSON,
        self::DRIVER_ATOM,
        self::DRIVER_JSON_POINTER,
    ];

    /**
     * @param array<string, mixed> $options
     */
    public function parse(string $payload, string $driver, array $options = []): ?ReleaseFeedSnapshot
    {
        $trimmed = trim($payload);
        if ($trimmed === '') {
            return null;
        }
        $normalizedDriver = strtolower(trim($driver));

        return match ($normalizedDriver) {
            self::DRIVER_ATOM => $this->parseAtomFeed($trimmed),
            self::DRIVER_JSON_POINTER => $this->parseJsonPointer($trimmed, $options),
            default => $this->parseReleasesJson($trimmed, !empty($options['include_prereleases'])),
        };
    }

    private function parseReleasesJson(string $json, bool $includePrereleases): ?ReleaseFeedSnapshot
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }
        $candidates = array_is_list($decoded) ? $decoded : [$decoded];
        $selected = null;
        foreach ($candidates as $item) {
            if (!is_array($item) || !empty($item['draft'])) {
                continue;
            }
            if (!$includePrereleases && !empty($item['prerelease'])) {
                continue;
            }
            $selected = $item;
            break;
        }
        if ($selected === null) {
            return null;
        }

        $snapshot = new ReleaseFeedSnapshot(
            versionTag: (string) ($selected['tag_name'] ?? $selected['version'] ?? ''),
            releaseTitle: (string) ($selected['name'] ?? $selected['title'] ?? ''),
            publishedDate: (string) ($selected['published_at'] ?? $selected['created_at'] ?? ''),
            releaseUrl: (string) ($selected['html_url'] ?? $selected['url'] ?? ''),
            assets: $this->classifyReleaseAssets($selected['assets'] ?? []),
            isPrerelease: !empty($selected['prerelease']),
        );

        return $snapshot->isValid() ? $snapshot : null;
    }

    /**
     * @return array<string, string>
     */
    private function classifyReleaseAssets(mixed $rawAssets): array
    {
        if (!is_array($rawAssets)) {
            return [];
        }
        $classified = [];
        foreach ($rawAssets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $url = ReleaseFeedSnapshot::sanitizeHttpsUrl(
                (string) ($asset['browser_download_url'] ?? $asset['url'] ?? '')
            );
            $name = strtolower(trim((string) ($asset['name'] ?? basename((string) parse_url($url, PHP_URL_PATH)))));
            $slot = $url !== '' ? $this->matchAssetSlot($name) : null;
            if ($slot !== null && !isset($classified[$slot])) {
                $classified[$slot] = $url;
            }
        }

        return $classified;
    }

    private function matchAssetSlot(string $lowerName): ?string
    {
        return match (true) {
            str_ends_with($lowerName, '.sbom.cdx.json') || str_ends_with($lowerName, '.cdx.json') => 'sbom',
            str_ends_with($lowerName, '.sig') || str_ends_with($lowerName, '.asc') => 'sig',
            str_ends_with($lowerName, '.sha256') || str_ends_with($lowerName, '.sha256sum') => 'sha256',
            str_ends_with($lowerName, '.tar.gz') || str_ends_with($lowerName, '.tgz') => 'tar_gz',
            str_ends_with($lowerName, '.zip') => 'zip',
            default => null,
        };
    }

    private function parseAtomFeed(string $xml): ?ReleaseFeedSnapshot
    {
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            return null;
        }
        $prevErrors = libxml_use_internal_errors(true);
        $doc = simplexml_load_string(
            $xml,
            SimpleXMLElement::class,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);
        if (!$doc instanceof SimpleXMLElement || !isset($doc->entry[0])) {
            return null;
        }

        $entry = $doc->entry[0];
        $href = $this->extractAtomEntryHref($entry);
        $tagCandidate = $this->extractVersionFromAtomEntry($entry, $href);
        $snapshot = new ReleaseFeedSnapshot(
            versionTag: $tagCandidate,
            releaseTitle: trim((string) ($entry->title ?? '')),
            publishedDate: trim((string) ($entry->updated ?? $entry->published ?? '')),
            releaseUrl: $href,
        );

        return $snapshot->isValid() ? $snapshot : null;
    }

    private function extractAtomEntryHref(SimpleXMLElement $entry): string
    {
        foreach ($entry->link as $lnk) {
            $attrs = $lnk->attributes();
            $rel = strtolower(trim((string) ($attrs['rel'] ?? 'alternate')));
            $href = trim((string) ($attrs['href'] ?? ''));
            if (($rel === 'alternate' || $rel === '') && $href !== '') {
                return $href;
            }
        }

        return '';
    }

    private function extractVersionFromAtomEntry(SimpleXMLElement $entry, string $href): string
    {
        $idStr = trim((string) ($entry->id ?? ''));
        if ($idStr !== '' && str_contains($idStr, '/')) {
            $tail = rawurldecode(substr($idStr, (int) strrpos($idStr, '/') + 1));
            if (ReleaseFeedSnapshot::sanitizeVersionTag($tail) !== '') {
                return $tail;
            }
        }
        if ($href !== '' && str_contains($href, '/tag/')) {
            $tail = rawurldecode(substr($href, (int) strpos($href, '/tag/') + 5));
            if (ReleaseFeedSnapshot::sanitizeVersionTag($tail) !== '') {
                return $tail;
            }
        }

        return trim((string) ($entry->title ?? ''));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function parseJsonPointer(string $json, array $options): ?ReleaseFeedSnapshot
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }
        $verPath = (string) ($options['version_path'] ?? 'version');
        $titlePath = (string) ($options['title_path'] ?? 'name');
        $datePath = (string) ($options['date_path'] ?? 'published_at');
        $urlPath = (string) ($options['url_path'] ?? 'url');
        $assetsPath = (string) ($options['assets_path'] ?? 'assets');

        $rawAssets = $this->resolveDotPath($decoded, $assetsPath);
        $assets = [];
        if (is_array($rawAssets)) {
            $assets = array_is_list($rawAssets) ? $this->classifyReleaseAssets($rawAssets) : $rawAssets;
        }
        $prePath = (string) ($options['prerelease_path'] ?? 'prerelease');

        $snapshot = new ReleaseFeedSnapshot(
            versionTag: (string) ($this->resolveDotPath($decoded, $verPath) ?? ''),
            releaseTitle: (string) ($this->resolveDotPath($decoded, $titlePath) ?? ''),
            publishedDate: (string) ($this->resolveDotPath($decoded, $datePath) ?? ''),
            releaseUrl: (string) ($this->resolveDotPath($decoded, $urlPath) ?? ''),
            assets: $assets,
            isPrerelease: !empty($this->resolveDotPath($decoded, $prePath)),
        );

        return $snapshot->isValid() ? $snapshot : null;
    }

    /**
     * @param array<int|string, mixed> $root
     */
    private function resolveDotPath(array $root, string $path): mixed
    {
        $clean = trim(str_replace('/', '.', trim($path)), '.');
        if ($clean === '') {
            return null;
        }
        $cursor = $root;
        foreach (explode('.', $clean) as $segment) {
            if (!is_array($cursor)) {
                $cursor = null;
                break;
            }
            if (array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $cursor)) {
                $cursor = $cursor[(int) $segment];
            } else {
                $cursor = null;
                break;
            }
        }

        return $cursor;
    }
}
