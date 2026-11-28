<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Context;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Translation\Domain\Contract\LocaleContextInterface;
use App\Core\Translation\Domain\Contract\TranslationSourceProviderInterface;
use Exception;

/**
 * Locale Context Application Service.
 *
 * Manages active language locales, current request locale, and REST API lookup.
 *
 * @package App\Core\Translation\Application\Context
 */
class LocaleContext implements LocaleContextInterface
{
    /** @var string Default fallback system language code. */
    public const string DEFAULT_LOCALE = 'en';

    /** @var array<string, array<string, mixed>> Minimal fallback language set if API is unavailable. */
    private const array FALLBACK_LANGUAGES = [
        'en' => [
            'id'          => 1,
            'code'        => 'en',
            'name'        => 'English',
            'native_name' => 'English',
            'flag_icon'   => 'bi bi-globe',
            'is_default'  => 1,
            'sort_order'  => 10,
        ],
        'pl' => [
            'id'          => 2,
            'code'        => 'pl',
            'name'        => 'Polish',
            'native_name' => 'Polski',
            'flag_icon'   => 'bi bi-flag',
            'is_default'  => 0,
            'sort_order'  => 20,
        ],
    ];

    /** @var string Current active language code. */
    private string $currentLocale = self::DEFAULT_LOCALE;

    /** @var array<string, array<string, mixed>>|null Cached active languages map. */
    private ?array $activeLanguages = null;

    /**
     * LocaleContext constructor.
     *
     * @param TranslationSourceProviderInterface|ApiClientInterface $apiSource Translation source provider or ApiClient.
     */
    public function __construct(
        private readonly TranslationSourceProviderInterface|ApiClientInterface $apiSource
    ) {
    }

    /**
     * Gets current active locale code.
     *
     * @return string Current locale code (e.g. 'en', 'pl').
     */
    public function getLocale(): string
    {
        return $this->currentLocale;
    }

    /**
     * Sets current active locale code if valid.
     *
     * @param string $locale Locale code to set.
     */
    public function setLocale(string $locale): void
    {
        $normalized = strtolower(trim($locale));
        if ($this->isValidLocale($normalized)) {
            $this->currentLocale = $normalized;
        }
    }

    /**
     * Checks if a locale code is valid and active in the system.
     *
     * @param string $locale Locale code to check.
     * @return bool True if locale exists and is active.
     */
    public function isValidLocale(string $locale): bool
    {
        $languages = $this->getActiveLanguages();

        return isset($languages[$locale]);
    }

    /**
     * Returns list of active system languages indexed by code via REST API.
     *
     * @return array<string, array<string, mixed>> Active languages map.
     */
    public function getActiveLanguages(): array
    {
        if ($this->activeLanguages !== null) {
            return $this->activeLanguages;
        }

        try {
            if ($this->apiSource instanceof TranslationSourceProviderInterface) {
                $response = $this->apiSource->activeLanguages();
                $body = method_exists($response, 'getBody') ? (string) $response->getBody() : '';
                /** @var array{data?: array<string, array<string, mixed>>} $payload */
                $payload = (array) json_decode($body, true);
                $languages = (array) ($payload['data'] ?? []);
            } else {
                $payload = $this->apiSource->get('/api/v1/languages');
                $languages = (array)($payload['data'] ?? []);
            }

            $this->activeLanguages = !empty($languages) ? $languages : self::FALLBACK_LANGUAGES;
        } catch (Exception) {
            $this->activeLanguages = self::FALLBACK_LANGUAGES;
        }

        return $this->activeLanguages;
    }

    /**
     * Resets internal languages cache.
     */
    public function resetCache(): void
    {
        $this->activeLanguages = null;
    }
}
