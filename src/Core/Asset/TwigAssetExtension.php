<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Presentation\Twig\TinyAsrFrontendBootstrapper;
use App\Core\Security\Csp\CspNonceManagerInterface;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;
use Yiisoft\Assets\AssetManager;

/**
 * Exposes `asset()`, `PageAssetCollector` on-demand plugin/module asset helpers, and Yii3 bundle functions to Twig.
 *
 * @package App\Core\Asset
 */
final class TwigAssetExtension extends AbstractAttributeTwigExtension
{
    private readonly PageAssetCollector $collector;

    public function __construct(
        private readonly AssetManagerInterface $assetManager,
        private readonly ?AssetManager $yiiAssetManager = null,
        private readonly ?CspNonceManagerInterface $cspNonceManager = null,
        ?PageAssetCollector $collector = null,
        private readonly ?TinyAsrFrontendBootstrapper $asrBootstrapper = null,
    ) {
        $this->collector = $collector ?? new PageAssetCollector($assetManager);
    }

    public function getCollector(): PageAssetCollector
    {
        return $this->collector;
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

    #[AsTwigFunction('use_plugin_style')]
    public function usePluginStyle(string $publicPath): void
    {
        $this->collector->useStyle($publicPath);
    }

    #[AsTwigFunction('use_plugin_script')]
    public function usePluginScript(string $publicPath): void
    {
        $this->collector->useScript($publicPath);
    }

    #[AsTwigFunction('render_extension_css', isSafe: ['html'])]
    public function renderExtensionCss(): string
    {
        $html = $this->renderCollectedStylesHtml();
        foreach (['/assets/release/custom.css', '/assets/custom/custom.css'] as $relPath) {
            $url = $this->optionalAsset($relPath);
            if ($url !== null) {
                $html .= $this->buildStyleLinkTag($url, null);
            }
        }

        return $html;
    }

    #[AsTwigFunction('render_extension_js', isSafe: ['html'])]
    public function renderExtensionJs(): string
    {
        $nonceAttr = $this->resolveNonceAttr();
        $asrJsonIsland = '';
        if ($this->asrBootstrapper !== null) {
            $asrJsonIsland = $this->asrBootstrapper->bootstrapForHtmlResponse($this->cspNonceManager);
            if ($asrJsonIsland !== '') {
                $this->collector->useScript(TinyAsrFrontendBootstrapper::ENGINE_CLIENT_SCRIPT_PATH);
                $this->collector->useScript(TinyAsrFrontendBootstrapper::DICTATION_SCRIPT_PATH);
            }
        }
        $html = $this->renderCollectedStylesHtml() . $asrJsonIsland;
        foreach ($this->collector->drainUnemittedScripts() as $scriptPath) {
            $url = $this->assetManager->getAssetUrl($scriptPath);
            $html .= $this->buildScriptTag($url, $nonceAttr, $this->assetManager->getAssetIntegrity($scriptPath));
        }
        foreach (['/assets/release/custom.js', '/assets/custom/custom.js'] as $relPath) {
            $url = $this->optionalAsset($relPath);
            if ($url !== null) {
                $html .= $this->buildScriptTag($url, $nonceAttr, null);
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
            $sri = is_string($options['integrity'] ?? null)
                ? $options['integrity']
                : $this->assetManager->getAssetIntegrity($urlStr);
            $html .= $this->buildStyleLinkTag($urlStr, $sri);
        }

        return $html;
    }

    #[AsTwigFunction('render_bundle_js', isSafe: ['html'])]
    public function renderBundleJs(): string
    {
        if ($this->yiiAssetManager === null) {
            return '';
        }

        $nonceAttr = $this->resolveNonceAttr();
        $html = '';
        foreach ($this->yiiAssetManager->getJsFiles() as $url => $options) {
            $urlStr = (string) $url;
            $sri = is_string($options['integrity'] ?? null)
                ? $options['integrity']
                : $this->assetManager->getAssetIntegrity($urlStr);
            $html .= $this->buildScriptTag($urlStr, $nonceAttr, $sri);
        }

        return $html;
    }

    private function renderCollectedStylesHtml(): string
    {
        $html = '';
        foreach ($this->collector->drainUnemittedStyles() as $stylePath) {
            $url = $this->assetManager->getAssetUrl($stylePath);
            $html .= $this->buildStyleLinkTag($url, $this->assetManager->getAssetIntegrity($stylePath));
        }

        return $html;
    }

    private function resolveNonceAttr(): string
    {
        if ($this->cspNonceManager === null) {
            return '';
        }
        $nonce = htmlspecialchars($this->cspNonceManager->getNonce(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return ' nonce="' . $nonce . '"';
    }

    private function buildStyleLinkTag(string $url, ?string $sri): string
    {
        $sriAttr = ($sri !== null && $sri !== '')
            ? sprintf(' integrity="%s" crossorigin="anonymous"', htmlspecialchars($sri, ENT_QUOTES))
            : '';

        return sprintf('<link rel="stylesheet" href="%s"%s>' . "\n", htmlspecialchars($url, ENT_QUOTES), $sriAttr);
    }

    private function buildScriptTag(string $url, string $nonceAttr, ?string $sri): string
    {
        $sriAttr = ($sri !== null && $sri !== '')
            ? sprintf(' integrity="%s" crossorigin="anonymous"', htmlspecialchars($sri, ENT_QUOTES))
            : '';

        return sprintf(
            '<script%s src="%s"%s defer></script>' . "\n",
            $nonceAttr,
            htmlspecialchars($url, ENT_QUOTES),
            $sriAttr
        );
    }
}
