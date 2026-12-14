<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Source;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Translation\Domain\Contract\TranslationSourceProviderInterface;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use Exception;
use Yiisoft\Translator\MessageReaderInterface;

/**
 * High-Performance API & Cached Message Source Infrastructure Component.
 *
 * Implements Yii3 MessageReaderInterface consuming REST API /api/v1/translations
 * with layered fallback resolution, OPcache file compilation, and instant cache invalidation.
 *
 * @package App\Core\Translation\Infrastructure\Source
 */
class DatabaseMessageSource implements MessageReaderInterface
{
    /** @var array<string, array<string, array<string, string>>> In-memory category messages cache. */
    private array $memoryCache = [];

    /**
     * DatabaseMessageSource constructor.
     *
     * @param TranslationSourceProviderInterface|ApiClientInterface $apiSource Translation source provider or ApiClient.
     * @param string $cacheDir Directory path for compiled translation files.
     */
    public function __construct(
        private readonly TranslationSourceProviderInterface|ApiClientInterface $apiSource,
        private readonly string $cacheDir
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getMessage(string $id, string $category, string $locale, array $parameters = []): ?string
    {
        $resolved = $this->resolveRawMessage($id, $category, $locale);
        if ($resolved !== null) {
            return $this->formatMessage($resolved, $parameters);
        }

        return null;
    }

    /**
     * Resolves raw unformatted message string using layered fallback mechanism.
     *
     * @param string $id Message key ID.
     * @param string $category Message category.
     * @param string $locale Locale code.
     * @return string|null Raw translation string or null.
     */
    private function resolveRawMessage(string $id, string $category, string $locale): ?string
    {
        $resolved = $this->lookupInCurrentOrSubCategory($id, $category, $locale);
        if ($resolved !== null) {
            return $resolved;
        }

        $fallback = $this->resolveFallbackCategories($id, $category, $locale);
        if ($fallback !== null) {
            return $fallback;
        }

        return $locale !== 'en' ? $this->lookupInCurrentOrSubCategory($id, $category, 'en') : null;
    }

    /**
     * Looks up message in current category or derived prefix category for dot-notated keys.
     *
     * @param string $id Message key.
     * @param string $category Message category.
     * @param string $locale Locale code.
     * @return string|null Raw message string or null.
     */
    private function lookupInCurrentOrSubCategory(string $id, string $category, string $locale): ?string
    {
        $messages = $this->getMessages($category, $locale);
        $candidateKeys = [
            $id,
            strtolower($id),
            str_replace(' ', '_', strtolower($id)),
            strtolower(str_replace('_', ' ', $id)),
            ucwords(str_replace('_', ' ', strtolower($id))),
            ucfirst($id),
        ];

        foreach ($candidateKeys as $candidate) {
            if (isset($messages[$candidate]['message'])) {
                return $messages[$candidate]['message'];
            }
        }

        return str_contains($id, '.')
            ? $this->lookupDotNotatedKey($id, $category, $locale, $messages)
            : null;
    }

    /**
     * Looks up dot-notated sub-key in prefix category or current messages.
     *
     * @param string $id Message key with dots.
     * @param string $category Current category.
     * @param string $locale Target locale.
     * @param array<string, array<string, string>> $messages Current category messages.
     * @return string|null Resolved message or null.
     */
    private function lookupDotNotatedKey(
        string $id,
        string $category,
        string $locale,
        array  $messages
    ): ?string {
        $parts = explode('.', $id);
        $prefix = $parts[0];
        $subKey = implode('.', array_slice($parts, 1));
        if ($prefix !== $category) {
            $prefixMessages = $this->getMessages($prefix, $locale);
            if (isset($prefixMessages[$subKey]['message'])) {
                return $prefixMessages[$subKey]['message'];
            }
        }

        return $messages[$subKey]['message'] ?? null;
    }

    /**
     * Resolves fallback categories for unregistered modules.
     */
    private function resolveFallbackCategories(string $id, string $category, string $locale): ?string
    {
        if (in_array($category, ['app', 'field', 'action'], true)) {
            return null;
        }

        foreach (['field', 'action', 'app'] as $fallbackCategory) {
            $fallback = $this->getMessages($fallbackCategory, $locale);
            $candidateKeys = [
                $id,
                strtolower($id),
                str_replace(' ', '_', strtolower($id)),
            ];
            foreach ($candidateKeys as $candidate) {
                if (isset($fallback[$candidate]['message'])) {
                    return $fallback[$candidate]['message'];
                }
            }
        }

        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function getMessages(string $category, string $locale): array
    {
        $normalizedLocale = TranslationSecurityValidator::normalizeLocale($locale);
        $cacheKey = "{$normalizedLocale}:{$category}";

        if (isset($this->memoryCache[$cacheKey])) {
            return $this->memoryCache[$cacheKey];
        }

        $cachedData = $this->readCompiledCache($normalizedLocale, $category);
        if ($cachedData !== null) {
            $this->memoryCache[$cacheKey] = $cachedData;
            return $cachedData;
        }

        $messages = $this->loadFromApi($category, $normalizedLocale);
        $this->writeCompiledCache($normalizedLocale, $category, $messages);
        $this->memoryCache[$cacheKey] = $messages;

        return $messages;
    }

    /**
     * Invalidates compiled file cache and in-memory caches.
     *
     * @param string|null $locale Specific locale to invalidate or null for all.
     * @param string|null $category Specific category to invalidate or null for all.
     */
    public function invalidateCache(?string $locale = null, ?string $category = null): void
    {
        $this->memoryCache = [];

        if (!is_dir($this->cacheDir)) {
            return;
        }

        $pattern = $this->cacheDir . '/*.php';
        $files = glob($pattern) ?: [];

        foreach ($files as $file) {
            $filename = basename($file, '.php');
            if ($locale !== null && !str_starts_with($filename, $locale . '_')) {
                continue;
            }
            if ($category !== null) {
                $sanitizedCat = str_replace('.', '_', $category);
                if (!str_ends_with($filename, '_' . $sanitizedCat)) {
                    continue;
                }
            }
            if (is_file($file) && !unlink($file)) {
                error_log('[DatabaseMessageSource] Failed to unlink cache file: ' . $file);
            }
        }
    }

    /**
     * Loads translation messages for a category and locale from REST API.
     *
     * @param string $category Message category.
     * @param string $locale Language code.
     * @return array<string, array<string, string>> Messages map.
     */
    private function loadFromApi(string $category, string $locale): array
    {
        if ($this->apiSource instanceof TranslationSourceProviderInterface) {
            return $this->apiSource->fetchMessagesFromDb($category, $locale);
        }

        $response = $this->apiSource->get('/api/v1/translations/' . $category, [
            'locale' => $locale,
        ]);

        return (array)($response['messages'] ?? []);
    }

    /**
     * Reads messages from compiled PHP cache file.
     *
     * @param string $locale Locale code.
     * @param string $category Message category.
     * @return array<string, array<string, string>>|null Cached messages or null.
     */
    private function readCompiledCache(string $locale, string $category): ?array
    {
        if (
            !\App\Core\Translation\Domain\Security\TranslationSecurityValidator::isValidLocale($locale)
            || !\App\Core\Translation\Domain\Security\TranslationSecurityValidator::isValidCategory($category)
        ) {
            return null;
        }

        $safePath = \App\Core\Security\Path\SafeStoragePathResolver::resolve(
            $this->cacheDir,
            basename($this->getCacheFilePath($locale, $category))
        );
        if ($safePath === null || !file_exists($safePath)) {
            return null;
        }

        $cached = null;
        try {
            /** @var mixed $data */
            $data = (static fn(string $f): mixed => include $f)($safePath);
            $cached = is_array($data) ? $data : null;
        } catch (Exception | \ParseError $e) {
            error_log('[DatabaseMessageSource] Failed to read compiled cache: ' . $e->getMessage());
        }

        return $cached;
    }

    /**
     * Writes messages to compiled PHP cache file atomically.
     *
     * @param string $locale Locale code.
     * @param string $category Message category.
     * @param array<string, array<string, string>> $messages Messages to write.
     */
    private function writeCompiledCache(string $locale, string $category, array $messages): void
    {
        $filePath = $this->resolveWritableCacheFile($locale, $category);
        if ($filePath === null) {
            return;
        }
        $tmpPath = $filePath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $code = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($messages, true) . ";\n";

        $handle = fopen($tmpPath, 'wb');
        if ($handle === false) {
            error_log('[DatabaseMessageSource] Failed to open temp cache file: ' . $tmpPath);
            return;
        }
        $written = false;
        try {
            $bytes = fwrite($handle, $code);
            $written = $bytes !== false && $bytes === strlen($code) && fflush($handle);
        } finally {
            fclose($handle);
        }
        if (!$written || !rename($tmpPath, $filePath)) {
            error_log('[DatabaseMessageSource] Failed to atomically write compiled cache: ' . $filePath);
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    private function resolveWritableCacheFile(string $locale, string $category): ?string
    {
        if (
            !TranslationSecurityValidator::isValidLocale($locale)
            || !TranslationSecurityValidator::isValidCategory($category)
        ) {
            return null;
        }

        if (!\App\Shared\Infrastructure\Filesystem\SafeDirectory::ensureIfWritable($this->cacheDir, 0775)) {
            error_log('[DatabaseMessageSource] Failed to create cache directory: ' . $this->cacheDir);
            return null;
        }

        return SafeStoragePathResolver::resolveWritable(
            $this->cacheDir,
            basename($this->getCacheFilePath($locale, $category))
        );
    }

    /**
     * Returns absolute cache file path for locale and category.
     *
     * @param string $locale Locale code.
     * @param string $category Message category.
     * @return string Absolute file path.
     */
    private function getCacheFilePath(string $locale, string $category): string
    {
        $sanitizedLocale = preg_replace('/\W/', '', $locale) ?? 'en';
        $sanitizedCat = preg_replace('/\W/', '_', $category) ?? 'default';

        return $this->cacheDir . '/' . $sanitizedLocale . '_' . $sanitizedCat . '.php';
    }

    /**
     * Interpolates parameter placeholders in translation message.
     *
     * @param string $message Raw message string.
     * @param array<string, mixed> $parameters Parameters map.
     * @return string Formatted message.
     */
    private function formatMessage(string $message, array $parameters): string
    {
        if (empty($parameters)) {
            return $message;
        }

        $replace = [];
        foreach ($parameters as $key => $val) {
            $replace['{' . $key . '}'] = (string)$val;
            $replace[':' . $key] = (string)$val;
        }

        return strtr($message, $replace);
    }
}
