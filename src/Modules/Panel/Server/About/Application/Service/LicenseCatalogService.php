<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;

/**
 * Loads official English license files and unofficial localized translations into structured view models.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
final readonly class LicenseCatalogService
{
    private const string DEFAULT_BUSL_FALLBACK = "Business Source License 1.1\n\n"
        . "Licensor: Ammonly\n"
        . "Licensed Work: Ammonly\n\n"
        . "-- Terms --\n\n"
        . "The Licensor hereby grants you the right to copy, modify, create derivative works, redistribute, "
        . "and make non-production use of the Licensed Work.";

    private LicenseDocumentFormatter $formatter;
    private SafeTranslationFileStorage $translationStorage;
    private string $rootDir;

    public function __construct(
        ?string $rootDir = null,
        ?LicenseDocumentFormatter $formatter = null,
        ?SafeTranslationFileStorage $translationStorage = null
    ) {
        $this->rootDir = $rootDir !== null && $rootDir !== '' ? rtrim($rootDir, '/\\') : dirname(__DIR__, 7);
        $this->formatter = $formatter ?? new LicenseDocumentFormatter();
        $this->translationStorage = $translationStorage ?? new SafeTranslationFileStorage();
    }

    /**
     * Builds the complete multi-document, bilingual (Official EN + Unofficial PL) license view model.
     *
     * @return array<string, mixed>
     */
    public function buildLicenseViewData(
        string $activeLocale = 'en',
        ?string $customLicensePath = null,
        ?string $customTermsPath = null,
        ?string $customGplPath = null
    ): array {
        $enBusl = $this->resolveFileOrFallback(
            $customLicensePath,
            $this->rootDir . '/LICENSE',
            self::DEFAULT_BUSL_FALLBACK
        );
        $enTerms = $this->resolveFileOrFallback($customTermsPath, $this->rootDir . '/licenses/TERMS.md', '');
        $enGpl = $this->resolveFileOrFallback($customGplPath, $this->rootDir . '/licenses/LICENSE-GPL', '');

        $plCatalog = $this->loadTranslationCatalog('pl');
        $plBusl = (string) ($plCatalog['doc.busl'] ?? $enBusl);
        $plTerms = (string) ($plCatalog['doc.terms'] ?? $enTerms);
        $plGplSummary = (string) ($plCatalog['doc.gpl_summary'] ?? '');

        $enGplBlocks = $enGpl !== '' ? $this->formatter->formatGpl($enGpl) : [];
        $activeLang = str_starts_with(strtolower(trim($activeLocale)), 'pl') ? 'pl' : 'en';

        return [
            'active_license_lang' => $activeLang,
            'license_content'     => $enBusl,
            'terms_content'       => $enTerms,
            'documents'           => [
                'en' => [
                    'busl'  => [
                        'blocks' => $this->formatter->formatBusl($enBusl),
                        'raw'    => $enBusl,
                        'file'   => 'LICENSE',
                    ],
                    'terms' => [
                        'blocks' => $enTerms !== '' ? $this->formatter->formatMarkdown($enTerms) : [],
                        'raw'    => $enTerms,
                        'file'   => 'licenses/TERMS.md',
                    ],
                    'gpl'   => [
                        'summary_blocks' => [],
                        'blocks'         => $enGplBlocks,
                        'raw'            => $enGpl,
                        'file'           => 'licenses/LICENSE-GPL',
                    ],
                ],
                'pl' => [
                    'busl'  => [
                        'blocks' => $this->formatter->formatBusl($plBusl),
                        'raw'    => $plBusl,
                        'file'   => 'LICENSE (PL)',
                    ],
                    'terms' => [
                        'blocks' => $plTerms !== '' ? $this->formatter->formatMarkdown($plTerms) : [],
                        'raw'    => $plTerms,
                        'file'   => 'licenses/TERMS.md (PL)',
                    ],
                    'gpl'   => [
                        'summary_blocks' => $plGplSummary !== '' ? $this->formatter->formatMarkdown($plGplSummary) : [],
                        'blocks'         => $enGplBlocks,
                        'raw'            => trim($plGplSummary . "\n\n---\n\n" . $enGpl),
                        'file'           => 'licenses/LICENSE-GPL',
                    ],
                ],
            ],
        ];
    }

    private function resolveFileOrFallback(?string $customPath, string $defaultPath, string $fallback): string
    {
        $target = $customPath !== null ? $customPath : $defaultPath;
        if ($target !== '' && is_file($target)) {
            $content = file_get_contents($target);
            if (is_string($content) && trim($content) !== '') {
                return trim($content);
            }
        }

        return $fallback;
    }

    /**
     * @return array<string, string>
     */
    private function loadTranslationCatalog(string $locale): array
    {
        $translationsDir = $this->rootDir . '/resources/translations';
        if (!is_dir($translationsDir)) {
            return [];
        }

        return $this->translationStorage->loadCatalog($translationsDir, $locale, 'license');
    }
}
