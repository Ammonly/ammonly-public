<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\ReleaseFeed\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Application\Service\ReleaseFeedFetcherService;
use App\Core\Content\Settings\Domain\Model\ReleaseFeedSnapshot;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Storefront & CMS Page Plugin rendering live software release version badges,
 * compact download bars, or full cryptographic artifact download cards (`release_feed`).
 */
final readonly class ReleaseFeedWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'badge', 'download_card', 'compact_bar'];
    private const string DEFAULT_LATEST_LABEL = 'Latest release';

    public function __construct(
        private ReleaseFeedFetcherService $fetcher = new ReleaseFeedFetcherService(),
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $pubUp = isset($options['publish_up']) ? (string) $options['publish_up'] : null;
        $pubDown = isset($options['publish_down']) ? (string) $options['publish_down'] : null;
        if (!CmsBlockSupport::isWithinSchedule($pubUp, $pubDown)) {
            return '';
        }

        $rawVariant = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'badge')));
        $variant = ($rawVariant === 'default' || !in_array($rawVariant, self::SUPPORTED_VARIANTS, true))
            ? 'badge'
            : $rawVariant;
        $locale = CmsBlockSupport::locale($options, 'en');
        $snapshot = $this->fetcher->resolveSnapshot($options);
        if ($snapshot === null) {
            return $this->renderGracefulFallback($options, $variant, $locale);
        }

        $viewContext = $this->buildViewContext($snapshot, $options, $variant, $locale);

        return $this->renderPluginTemplate(
            'release_feed',
            $viewContext,
            'cms/plugins/release_feed.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildViewContext(
        ReleaseFeedSnapshot $snapshot,
        array $options,
        string $variant,
        string $locale,
    ): array {
        $base = CmsBlockSupport::shopBase($options);
        $fallbackHref = SafeCmsUrlFilter::sanitize(
            trim((string) ($options['fallback_releases_url'] ?? '')),
            $base !== '' ? $base : '/',
        );
        $primaryUrl = $snapshot->releaseUrl !== '' ? $snapshot->releaseUrl : $fallbackHref;
        $rawCli = trim((string) ($options['cli_template'] ?? ''));
        $cliSnippet = $rawCli !== ''
            ? str_replace(['{{ version }}', '{version}'], $snapshot->versionTag, $rawCli)
            : '';

        return [
            'variant'           => $variant,
            'title'             => trim((string) ($options['title'] ?? '')),
            'version_tag'       => $snapshot->versionTag,
            'release_title'     => $snapshot->releaseTitle,
            'published_date'    => $snapshot->publishedDate,
            'release_url'       => $primaryUrl,
            'is_prerelease'     => $snapshot->isPrerelease,
            'assets'            => $snapshot->assets,
            'asset_links'       => $this->buildAssetLinks($snapshot->assets),
            'cli_snippet'       => $cliSnippet,
            'wrapped_by_chrome' => CmsBlockSupport::isWrappedByChrome($options),
            'labels'            => [
                'latest'     => CmsBlockSupport::t(
                    $this->translator,
                    'release_latest_label',
                    self::DEFAULT_LATEST_LABEL,
                    [],
                    $locale,
                ),
                'published'  => CmsBlockSupport::t(
                    $this->translator,
                    'cms_published_at',
                    'Published',
                    [],
                    $locale,
                ),
                'prerelease' => CmsBlockSupport::t(
                    $this->translator,
                    'release_prerelease_badge',
                    'Preview',
                    [],
                    $locale,
                ),
                'notes'      => CmsBlockSupport::t(
                    $this->translator,
                    'release_notes_link',
                    'Release notes',
                    [],
                    $locale,
                ),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderGracefulFallback(array $options, string $variant, string $locale): string
    {
        $label = trim((string) ($options['fallback_label'] ?? ''));
        $rawUrl = trim((string) ($options['fallback_releases_url'] ?? ''));
        $safeUrl = $rawUrl !== '' ? SafeCmsUrlFilter::sanitize($rawUrl, '') : '';
        if ($label === '' || $safeUrl === '') {
            return '';
        }

        return $this->renderPluginTemplate(
            'release_feed',
            [
                'variant'           => 'fallback',
                'requested_variant' => $variant,
                'fallback_label'    => $label,
                'fallback_url'      => $safeUrl,
                'wrapped_by_chrome' => CmsBlockSupport::isWrappedByChrome($options),
                'labels'            => [
                    'latest' => CmsBlockSupport::t(
                        $this->translator,
                        'release_latest_label',
                        self::DEFAULT_LATEST_LABEL,
                        [],
                        $locale,
                    ),
                ],
            ],
            'cms/plugins/release_feed.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, string> $assets
     * @return list<array{url: string, label: string, is_primary: bool}>
     */
    private function buildAssetLinks(array $assets): array
    {
        $slotLabels = [
            'zip'    => '.zip',
            'tar_gz' => '.tar.gz',
            'sig'    => '.sig',
            'sha256' => 'SHA-256',
            'sbom'   => 'SBOM',
        ];
        $links = [];
        foreach ($slotLabels as $slot => $label) {
            if (!empty($assets[$slot])) {
                $links[] = [
                    'url'        => $assets[$slot],
                    'label'      => $label,
                    'is_primary' => in_array($slot, ['zip', 'tar_gz'], true),
                ];
            }
        }

        return $links;
    }
}
