<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\CssInlinerService;
use App\Core\Template\Application\Service\TemplateCompilerService;

/**
 * Mail Template and Body Renderer Service.
 *
 * Replaces placeholder tokens, compiles visual block trees, and inlines CSS
 * for universal email client compatibility (Outlook, Gmail, Apple Mail).
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final class MailTemplateRenderer
{
    private TemplateCompilerService $compiler;
    private CssInlinerService $cssInliner;

    /**
     * MailTemplateRenderer constructor.
     *
     * @param TemplateCompilerService|null $compiler Visual block and Twig compiler service.
     * @param CssInlinerService|null       $cssInliner CSS inliner for email body safety.
     */
    public function __construct(
        ?TemplateCompilerService $compiler = null,
        ?CssInlinerService $cssInliner = null,
    ) {
        $this->compiler = $compiler ?? new TemplateCompilerService();
        $this->cssInliner = $cssInliner ?? new CssInlinerService();
    }

    /**
     * Renders string content by replacing placeholder keys with values or evaluating Twig AST.
     *
     * @param string               $content   Content template with {{ key }} placeholders or Twig syntax.
     * @param array<string, mixed> $params    Replacement map key => value or nested context.
     * @param bool                 $inlineCss Whether to inline `<style>` blocks into inline style attributes.
     * @return string Rendered content string.
     */
    public function render(string $content, array $params = [], bool $inlineCss = true): string
    {
        $rendered = $this->compiler->render($content, $params);

        return $inlineCss ? $this->cssInliner->inline($rendered) : $rendered;
    }

    /**
     * Compiles and renders a visual block tree (JSON or array).
     *
     * @param array<string, mixed>|string $blocksData Raw JSON string or block tree array.
     * @param array<string, mixed>        $params     Context variables.
     * @param bool                        $inlineCss  Whether to inline CSS.
     * @return string Compiled and rendered email HTML.
     */
    public function renderBlocks(array|string $blocksData, array $params = [], bool $inlineCss = true): string
    {
        $html = $this->compiler->compileBlocks($blocksData);

        return $this->render($html, $params, $inlineCss);
    }

    /**
     * Converts rich HTML into clean plain-text fallback.
     *
     * @param string $html HTML body string.
     * @return string Plain-text alternative string.
     */
    public function htmlToPlainText(string $html): string
    {
        $text = (string)preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $html);
        $text = (string)preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $text);
        $text = str_ireplace(['<br>', '<br/>', '<br />'], "\n", $text);
        $text = str_ireplace(['</p>', '</div>'], "\n\n", $text);
        $text = strip_tags($text);

        return trim((string)preg_replace("/[\r\n]{3,}/", "\n\n", $text));
    }
}
