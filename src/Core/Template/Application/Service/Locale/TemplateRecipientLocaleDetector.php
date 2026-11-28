<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Locale;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Detects recipient preferred language code from record attributes.
 *
 * @package App\Core\Template\Application\Service\Locale
 */
final class TemplateRecipientLocaleDetector
{
    private const string DEFAULT_LOCALE = 'pl';
    private const array SUPPORTED_LOCALES = ['pl', 'en'];
    private const array CANDIDATE_KEYS = ['preferred_language', 'language', 'lang', 'locale'];

    /**
     * Detects recipient preferred language code from record attributes.
     *
     * @param array<string, mixed> $recordData Record field dictionary.
     * @return string Two-letter ISO language code.
     */
    public static function detect(array $recordData): string
    {
        foreach (self::CANDIDATE_KEYS as $k) {
            if (isset($recordData[$k]) && is_string($recordData[$k]) && trim($recordData[$k]) !== '') {
                $clean = strtolower(trim($recordData[$k]));
                if (in_array($clean, self::SUPPORTED_LOCALES, true)) {
                    return $clean;
                }
            }
        }

        return self::DEFAULT_LOCALE;
    }
}
