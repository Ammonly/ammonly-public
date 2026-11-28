<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use Exception;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves localized field labels across all translation catalog shards for Audit Timeline responses.
 *
 * @package App\Core\Engine\Presentation\Api\Support
 */
final class TimelineFieldLabelResolver implements ResettableCacheInterface
{
    /** @var array<string, array{field: array<string, string>, app: array<string, string>}> */
    private static array $catalogCache = [];

    public static function resetMemoryState(): void
    {
        self::$catalogCache = [];
    }

    public static function clearCache(): void
    {
        self::$catalogCache = [];
    }

    /**
     * Resolves localized field labels keyed by `field_key` for the given module and HTTP request locale.
     *
     * @return array<string, string>
     */
    public static function resolve(
        MetadataRepositoryInterface $metadataRepository,
        string $module,
        ?ServerRequestInterface $request = null,
        ?string $translationsDir = null
    ): array {
        try {
            $modObj = $metadataRepository->findModule($module);
            $locale = self::resolveRequestLocale($request);
            $baseDir = $translationsDir ?? dirname(__DIR__, 6) . '/resources/translations';
            $catalogs = self::loadCatalogs($baseDir, $locale);
            $fieldDict = $catalogs['field'];
            $appDict = $catalogs['app'];

            $labels = [];
            foreach ($metadataRepository->findFields($modObj->id) as $field) {
                $key = $field->fieldKey;
                $rawLabel = $field->label;
                $labels[$key] = $fieldDict[$key]
                    ?? $fieldDict[$rawLabel]
                    ?? $appDict[$rawLabel]
                    ?? $appDict[$key]
                    ?? $rawLabel;
            }

            return $labels;
        } catch (Exception $e) {
            error_log('Failed to resolve field labels for module ' . $module . ': ' . $e->getMessage());

            return [];
        }
    }

    public static function resolveRequestLocale(?ServerRequestInterface $request): string
    {
        if ($request === null) {
            return 'pl';
        }

        $query = $request->getQueryParams();
        $queryLang = isset($query['lang']) && is_string($query['lang']) ? strtolower(trim($query['lang'])) : '';
        $attrLocale = $request->getAttribute('locale');
        $tier = (new TierPrefixResolver())->resolveTier()->profileName();
        $cookieLocale = UiPreferencesContract::readTierCookie(
            $request->getCookieParams(),
            UiPreferencesContract::COOKIE_LOCALE,
            $tier
        );

        $candidates = [
            substr($queryLang, 0, 2),
            is_string($attrLocale) ? strtolower(trim($attrLocale)) : '',
            is_string($cookieLocale) ? strtolower(trim($cookieLocale)) : '',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && TranslationSecurityValidator::isValidLocale($candidate)) {
                return $candidate;
            }
        }

        return 'pl';
    }

    /**
     * @return array{field: array<string, string>, app: array<string, string>}
     */
    private static function loadCatalogs(string $baseDir, string $locale): array
    {
        $cacheKey = $locale . '|' . $baseDir;
        $cached = BoundedLruMap::get(self::$catalogCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $storage = new SafeTranslationFileStorage();
        $loaded = [
            'field' => is_dir($baseDir) ? $storage->loadCatalog($baseDir, $locale, 'field') : [],
            'app'   => is_dir($baseDir) ? $storage->loadCatalog($baseDir, $locale, 'app') : [],
        ];
        BoundedLruMap::put(self::$catalogCache, $cacheKey, $loaded, 8, self::class);

        return $loaded;
    }
}
