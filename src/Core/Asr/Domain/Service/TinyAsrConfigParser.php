<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Domain\Catalog\TinyAsrPackCatalog;
use JsonException;

/**
 * Pure domain parser and normalizer for `tinyasr_local` `config_parameters` JSON payloads
 * and generation counter for in-process SSR config cache invalidation.
 *
 * @package App\Core\Asr\Domain\Service
 */
final class TinyAsrConfigParser
{
    public const array DEFAULT_SURFACES = [
        'form_inputs'           => true,
        'textareas_and_notes'   => true,
        'rich_editors_and_mail' => true,
        'chat_and_inquiries'    => true,
    ];

    private static int $cacheGeneration = 1;

    public static function bumpCacheGeneration(): void
    {
        self::$cacheGeneration++;
    }

    public static function getCacheGeneration(): int
    {
        return self::$cacheGeneration;
    }

    /**
     * @return array{
     *     packs_ready: bool,
     *     default_language: string,
     *     enabled_languages: list<string>,
     *     installed_packs: list<string>,
     *     cms_guest_forms: bool,
     *     surfaces: array{
     *         form_inputs: bool,
     *         textareas_and_notes: bool,
     *         rich_editors_and_mail: bool,
     *         chat_and_inquiries: bool
     *     }
     * }
     */
    public static function parse(mixed $raw): array
    {
        $decoded = self::decodeRawArray($raw);
        $langs = self::normalizeLanguageList($decoded['enabled_languages'] ?? []);
        $installed = self::normalizeInstalledPackList($decoded['installed_packs'] ?? []);
        $surfaces = self::normalizeSurfaces($decoded['surfaces'] ?? null);
        $defLang = TinyAsrPackCatalog::normalizeLanguageCode((string) ($decoded['default_language'] ?? 'en'));
        $validDefLang = TinyAsrPackCatalog::resolvePackFileForLanguage($defLang) !== null ? $defLang : 'en';

        return [
            'packs_ready'       => !empty($decoded['packs_ready']),
            'default_language'  => $validDefLang,
            'enabled_languages' => $langs,
            'installed_packs'   => $installed,
            'cms_guest_forms'   => !empty($decoded['cms_guest_forms']),
            'surfaces'          => $surfaces,
        ];
    }

    /** @return array<string, mixed> */
    private static function decodeRawArray(mixed $raw): array
    {
        if (is_array($raw) || !is_string($raw) || trim($raw) === '') {
            return is_array($raw) ? $raw : [];
        }
        try {
            $parsed = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);

            return is_array($parsed) ? $parsed : [];
        } catch (JsonException) {
            return [];
        }
    }

    /** @return list<string> */
    private static function normalizeLanguageList(mixed $rawList): array
    {
        $langs = [];
        foreach ((array) $rawList as $code) {
            $norm = TinyAsrPackCatalog::normalizeLanguageCode((string) $code);
            if ($norm !== '' && TinyAsrPackCatalog::resolvePackFileForLanguage($norm) !== null) {
                $langs[] = $norm;
            }
        }

        return array_values(array_unique($langs));
    }

    /** @return list<string> */
    private static function normalizeInstalledPackList(mixed $rawList): array
    {
        $installed = [];
        foreach ((array) $rawList as $file) {
            $clean = strtolower(trim((string) $file));
            if (TinyAsrPackCatalog::isAllowedRuntimeFile($clean)) {
                $installed[] = $clean;
            }
        }

        return array_values(array_unique($installed));
    }

    /**
     * @return array{
     *     form_inputs: bool,
     *     textareas_and_notes: bool,
     *     rich_editors_and_mail: bool,
     *     chat_and_inquiries: bool
     * }
     */
    private static function normalizeSurfaces(mixed $rawSurfaces): array
    {
        $input = is_array($rawSurfaces) ? $rawSurfaces : [];
        $surfaces = self::DEFAULT_SURFACES;
        foreach (array_keys(self::DEFAULT_SURFACES) as $key) {
            if (array_key_exists($key, $input)) {
                $surfaces[$key] = (bool) $input[$key];
            }
        }

        return $surfaces;
    }
}
