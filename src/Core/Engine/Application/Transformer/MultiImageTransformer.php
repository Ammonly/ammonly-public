<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Security\Http\SsrfGuard;
use Closure;

/**
 * Multi Image Gallery UiType Transformer.
 *
 * Handles UiType: multi_image.
 * Enforces allowlisted image MIME types, local `/uploads/` relative-path sandboxing (blocking
 * percent-encoded traversal), SsrfGuard external URL validation, and gallery size capping.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class MultiImageTransformer implements UiTypeTransformerInterface
{
    public const int MAX_ITEMS = 50;

    private const int MAX_URL_LENGTH = 2048;
    private const int MAX_VERDICT_CACHE_SIZE = 256;
    private const string DEFAULT_MIME = 'image/jpeg';

    /** @var array<string, bool> */
    private array $dnsVerdictCache = [];

    /** @var list<string> */
    private const array ALLOWED_MIME_TYPES = [
        self::DEFAULT_MIME,
        'image/png',
        'image/webp',
        'image/gif',
    ];

    /**
     * @param Closure|null $dnsResolver Optional deterministic DNS resolver for SsrfGuard tests.
     */
    public function __construct(
        private readonly ?Closure $dnsResolver = null,
    ) {
    }

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, ['multi_image', 'images_gallery', 'media_gallery'], true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '[]';
        }

        $items = $this->parseArray($rawValue);
        if ($items === []) {
            return '[]';
        }

        $normalized = $this->filterAndNormalize($items, $this->dnsResolver !== null);
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : '[]';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '' || $inputValue === '[]') {
            return null;
        }

        $normalized = $this->filterAndNormalize($this->parseArray($inputValue), true);
        if ($normalized === []) {
            return null;
        }

        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : null;
    }

    /** @return array<int, mixed> */
    private function parseArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        return is_string($value) ? $this->parseJsonArray($value) : [];
    }

    /** @return array<int, mixed> */
    private function parseJsonArray(string $value): array
    {
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '[]') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * @param array<int, mixed> $items
     * @return array<int, array{path: string, thumb: string, name: string, size: int, mime: string}>
     */
    private function filterAndNormalize(array $items, bool $resolveDns): array
    {
        $result = [];

        foreach ($items as $item) {
            if (count($result) >= self::MAX_ITEMS) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $normalized = $this->normalizeSingleItem($item, $resolveDns);
            if ($normalized !== null) {
                $result[] = $normalized;
            }
        }

        return $result;
    }

    /**
     * @param array<mixed, mixed> $item
     * @return array{path: string, thumb: string, name: string, size: int, mime: string}|null
     */
    private function normalizeSingleItem(array $item, bool $resolveDns): ?array
    {
        $rawPath = trim((string) ($item['path'] ?? ''));
        if (!$this->isSafeImageUrl($rawPath, $resolveDns)) {
            return null;
        }

        $rawMime = strtolower(trim((string) ($item['mime'] ?? '')));
        if ($rawMime !== '' && !in_array($rawMime, self::ALLOWED_MIME_TYPES, true)) {
            return null;
        }

        $rawThumb = trim((string) ($item['thumb'] ?? ''));
        if (!$this->isSafeImageUrl($rawThumb, $resolveDns)) {
            $rawThumb = $rawPath;
        }

        $rawName = trim((string) ($item['name'] ?? ''));
        if ($rawName === '') {
            $rawName = basename($rawPath);
        }
        $cleanName = (string) preg_replace('/[^\w\s.\-()]/u', '_', $rawName);

        return [
            'path'  => $rawPath,
            'thumb' => $rawThumb,
            'name'  => $cleanName !== '' ? $cleanName : 'image.jpg',
            'size'  => max(0, (int) ($item['size'] ?? 0)),
            'mime'  => $rawMime !== '' ? $rawMime : self::DEFAULT_MIME,
        ];
    }

    private function isSafeImageUrl(string $url, bool $resolveDns): bool
    {
        $hasBadChars = $url === ''
            || strlen($url) > self::MAX_URL_LENGTH
            || str_contains($url, '..')
            || str_contains($url, '\\')
            || str_starts_with($url, '//')
            || preg_match('/[\x00-\x20\x7f]/', $url) === 1;
        if ($hasBadChars) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return $this->isSafeLocalUploadPath($url);
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $validRemote = filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array($scheme, ['http', 'https'], true)
            && $this->isSyntacticallySafeRemoteHost($url);

        return $validRemote
            && ($resolveDns ? $this->evaluateAndCacheDnsSafety($url) : ($this->dnsVerdictCache[$url] ?? true));
    }

    private function isSyntacticallySafeRemoteHost(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if (
            $host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.internal')
            || SsrfGuard::isCloudMetadataTarget($host)
        ) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        return true;
    }

    private function evaluateAndCacheDnsSafety(string $url): bool
    {
        if (array_key_exists($url, $this->dnsVerdictCache)) {
            return $this->dnsVerdictCache[$url];
        }
        if (count($this->dnsVerdictCache) >= self::MAX_VERDICT_CACHE_SIZE) {
            array_shift($this->dnsVerdictCache);
        }
        $safe = SsrfGuard::isUrlSafe($url, false, $this->dnsResolver);
        $this->dnsVerdictCache[$url] = $safe;

        return $safe;
    }

    private function isSafeLocalUploadPath(string $path): bool
    {
        if (str_contains($path, '%')) {
            return false;
        }

        $decoded = rawurldecode($path);
        if (
            str_contains($decoded, '..')
            || str_contains($decoded, '\\')
            || preg_match('/[\x00-\x20\x7f]/', $decoded) === 1
        ) {
            return false;
        }

        return preg_match('#^/uploads/[A-Za-z0-9_\-./()@]+$#D', $path) === 1;
    }
}
