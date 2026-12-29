<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Cms\Start\Settings\Application\Service\ReleaseFeedFetcherService;
use App\Modules\Cms\Start\Settings\Domain\Model\ReleaseFeedSnapshot;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Storefront & CMS Layout Widget Block rendering live software release version badges,
 * compact download bars, or full cryptographic artifact download cards (`release_feed`).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class ReleaseFeedWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'badge', 'download_card', 'compact_bar'];
    private const string DEFAULT_LATEST_LABEL = 'Latest release';
    private const string ANCHOR_TEMPLATE = '<a href="%s" class="%s">%s</a>';

    public function __construct(
        private ReleaseFeedFetcherService $fetcher = new ReleaseFeedFetcherService(),
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null,
    ) {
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

        $variant = $this->resolveVariant($options);
        $locale = CmsBlockSupport::locale($options, 'en');
        $snapshot = $this->fetcher->resolveSnapshot($options);
        if ($snapshot === null) {
            return $this->renderGracefulFallback($options, $variant, $locale);
        }

        $viewContext = $this->buildViewContext($snapshot, $options, $variant, $locale);
        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/release_feed.twig', $viewContext);

        return $twigHtml ?? $this->renderHtmlFallback($viewContext);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'badge')));
        if ($raw === 'default') {
            return 'badge';
        }

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'badge';
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildViewContext(
        ReleaseFeedSnapshot $snapshot,
        array $options,
        string $variant,
        string $locale
    ): array {
        $base = CmsBlockSupport::shopBase($options);
        $fallbackHref = SafeCmsUrlFilter::sanitize(
            trim((string) ($options['fallback_releases_url'] ?? '')),
            $base !== '' ? $base : '/'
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
            'cli_snippet'       => $cliSnippet,
            'wrapped_by_chrome' => CmsBlockSupport::isWrappedByChrome($options),
            'labels'            => [
                'latest'     => CmsBlockSupport::t(
                    $this->translator, 'release_latest_label', self::DEFAULT_LATEST_LABEL, [], $locale
                ),
                'published'  => CmsBlockSupport::t(
                    $this->translator, 'cms_published_at', 'Published', [], $locale
                ),
                'prerelease' => CmsBlockSupport::t(
                    $this->translator, 'release_prerelease_badge', 'Preview', [], $locale
                ),
                'notes'      => CmsBlockSupport::t(
                    $this->translator, 'release_notes_link', 'Release notes', [], $locale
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
        $ctx = [
            'variant'           => 'fallback',
            'requested_variant' => $variant,
            'fallback_label'    => $label,
            'fallback_url'      => $safeUrl,
            'wrapped_by_chrome' => CmsBlockSupport::isWrappedByChrome($options),
            'labels'            => [
                'latest' => CmsBlockSupport::t(
                    $this->translator, 'release_latest_label', self::DEFAULT_LATEST_LABEL, [], $locale
                ),
            ],
        ];
        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/release_feed.twig', $ctx);
        if ($twigHtml !== null) {
            return $twigHtml;
        }
        $e = CmsBlockSupport::esc(...);

        return sprintf(
            self::ANCHOR_TEMPLATE,
            $e($safeUrl),
            'badge bg-secondary-subtle text-secondary-emphasis text-decoration-none px-3 py-2',
            '<i class="bi bi-box-seam me-1" aria-hidden="true"></i>' . $e($label)
        );
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function renderHtmlFallback(array $ctx): string
    {
        $e = CmsBlockSupport::esc(...);
        $ver = $e((string) ($ctx['version_tag'] ?? ''));
        $date = $e((string) ($ctx['published_date'] ?? ''));
        $url = $e((string) ($ctx['release_url'] ?? '#'));
        /** @var array<string, string> $labels */
        $labels = is_array($ctx['labels'] ?? null) ? $ctx['labels'] : [];
        $latestLbl = $e((string) ($labels['latest'] ?? self::DEFAULT_LATEST_LABEL));

        if (($ctx['variant'] ?? 'badge') !== 'download_card') {
            $dateSuffix = $date !== '' ? ' · ' . $date : '';

            return sprintf(
                self::ANCHOR_TEMPLATE,
                $url,
                'shop-release-badge badge bg-primary-subtle text-primary-emphasis text-decoration-none px-3 py-2',
                '<i class="bi bi-tag-fill me-1" aria-hidden="true"></i>' . $latestLbl . ': ' . $ver . $dateSuffix
            );
        }

        /** @var array<string, string> $assets */
        $assets = is_array($ctx['assets'] ?? null) ? $ctx['assets'] : [];
        $linksHtml = $this->buildAssetLinksHtml($assets);
        $cli = trim((string) ($ctx['cli_snippet'] ?? ''));
        $cliHtml = $cli !== ''
            ? '<pre class="mt-3 mb-0 p-2 rounded bg-body-tertiary"><code>' . $e($cli) . '</code></pre>'
            : '';
        $notesLink = sprintf(
            self::ANCHOR_TEMPLATE,
            $url,
            'btn btn-shop-ghost btn-sm',
            $e((string) ($labels['notes'] ?? 'Release notes'))
        );

        return '<section class="shop-card p-4 shop-release-download-card">'
            . '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">'
            . '<span class="badge bg-primary-subtle text-primary-emphasis tabular-nums">' . $ver . '</span>'
            . ($date !== '' ? '<span class="small text-body-secondary tabular-nums">' . $date . '</span>' : '')
            . '</div><div class="d-flex flex-wrap gap-2">' . $linksHtml . $notesLink . '</div>'
            . $cliHtml . '</section>';
    }

    /**
     * @param array<string, string> $assets
     */
    private function buildAssetLinksHtml(array $assets): string
    {
        $e = CmsBlockSupport::esc(...);
        $slotLabels = [
            'zip'    => '.zip',
            'tar_gz' => '.tar.gz',
            'sig'    => '.sig',
            'sha256' => 'SHA-256',
            'sbom'   => 'SBOM',
        ];
        $html = '';
        foreach ($slotLabels as $slot => $label) {
            if (!empty($assets[$slot])) {
                $isPrimary = in_array($slot, ['zip', 'tar_gz'], true);
                $cls = $isPrimary ? 'btn btn-shop-primary btn-sm' : 'btn btn-shop-ghost btn-sm';
                $html .= sprintf(self::ANCHOR_TEMPLATE, $e($assets[$slot]), $cls, $e($label));
            }
        }

        return $html;
    }
}
