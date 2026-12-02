<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csp\CspNonceManagerInterface;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;
use Yiisoft\Assets\AssetManager;

/**
 * Exposes `asset()` and bundle functions to Twig templates for cache busting and Yii3 AssetManager bundles.
 *
 * @package App\Core\Asset
 */
final class TwigAssetExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly AssetManagerInterface $assetManager,
        private readonly ?AssetManager $yiiAssetManager = null,
        private readonly ?CspNonceManagerInterface $cspNonceManager = null,
    ) {
    }

    #[AsTwigFunction('asset')]
    public function asset(string $path): string
    {
        return $this->assetManager->getAssetUrl($path);
    }

    #[AsTwigFunction('asset_integrity')]
    public function assetIntegrity(string $path): ?string
    {
        return $this->assetManager->getAssetIntegrity($path);
    }

    #[AsTwigFunction('optional_asset')]
    public function optionalAsset(string $path): ?string
    {
        return $this->assetManager->getAssetIntegrity($path) !== null
            ? $this->assetManager->getAssetUrl($path)
            : null;
    }

    #[AsTwigFunction('render_extension_css', isSafe: ['html'])]
    public function renderExtensionCss(): string
    {
        $html = '';
        foreach (['/assets/release/custom.css', '/assets/custom/custom.css'] as $relPath) {
            $url = $this->optionalAsset($relPath);
            if ($url !== null) {
                $html .= sprintf('<link rel="stylesheet" href="%s">' . "\n", htmlspecialchars($url, ENT_QUOTES));
            }
        }

        return $html;
    }

    #[AsTwigFunction('render_extension_js', isSafe: ['html'])]
    public function renderExtensionJs(): string
    {
        $nonceAttr = '';
        if ($this->cspNonceManager !== null) {
            $nonce = htmlspecialchars($this->cspNonceManager->getNonce(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $nonceAttr = ' nonce="' . $nonce . '"';
        }
        $html = '';
        foreach (['/assets/release/custom.js', '/assets/custom/custom.js'] as $relPath) {
            $url = $this->optionalAsset($relPath);
            if ($url !== null) {
                $html .= sprintf(
                    '<script%s src="%s" defer></script>' . "\n",
                    $nonceAttr,
                    htmlspecialchars($url, ENT_QUOTES)
                );
            }
        }

        return $html;
    }

    /**
     * @param string $bundleClass Fully qualified AssetBundle class-string.
     */
    #[AsTwigFunction('register_asset_bundle')]
    public function registerBundle(string $bundleClass): void
    {
        $this->yiiAssetManager?->register($bundleClass);
    }

    #[AsTwigFunction('render_bundle_css', isSafe: ['html'])]
    public function renderBundleCss(): string
    {
        if ($this->yiiAssetManager === null) {
            return '';
        }

        $html = '';
        foreach ($this->yiiAssetManager->getCssFiles() as $url => $options) {
            $urlStr = (string) $url;
            $sri = $options['integrity'] ?? $this->assetManager->getAssetIntegrity($urlStr);
            $sriAttr = '';
            if (is_string($sri) && $sri !== '') {
                $sriAttr = sprintf(' integrity="%s" crossorigin="anonymous"', htmlspecialchars($sri, ENT_QUOTES));
            }
            $html .= sprintf(
                '<link rel="stylesheet" href="%s"%s>' . "\n",
                htmlspecialchars($urlStr, ENT_QUOTES),
                $sriAttr
            );
        }

        return $html;
    }

    #[AsTwigFunction('render_bundle_js', isSafe: ['html'])]
    public function renderBundleJs(): string
    {
        if ($this->yiiAssetManager === null) {
            return '';
        }

        $nonceAttr = '';
        if ($this->cspNonceManager !== null) {
            $nonce = htmlspecialchars($this->cspNonceManager->getNonce(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $nonceAttr = ' nonce="' . $nonce . '"';
        }

        $html = '';
        foreach ($this->yiiAssetManager->getJsFiles() as $url => $options) {
            $urlStr = (string) $url;
            $sri = $options['integrity'] ?? $this->assetManager->getAssetIntegrity($urlStr);
            $sriAttr = '';
            if (is_string($sri) && $sri !== '') {
                $sriAttr = sprintf(' integrity="%s" crossorigin="anonymous"', htmlspecialchars($sri, ENT_QUOTES));
            }
            $html .= sprintf(
                '<script%s src="%s"%s defer></script>' . "\n",
                $nonceAttr,
                htmlspecialchars($urlStr, ENT_QUOTES),
                $sriAttr
            );
        }

        return $html;
    }
}
