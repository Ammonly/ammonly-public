<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\CssInlinerService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\EmailBlock;
use App\Modules\Workspace\Desk\Emails\Domain\Service\EmailBlockRegistry;
use Exception;

/**
 * Dedicated Email Block AST Compiler and Responsive HTML Engine.
 *
 * Compiles modular email blocks (email_*) into bulletproof, table-based, mobile-friendly
 * HTML email documents with automated CSS inlining for cross-client compatibility.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final class EmailTemplateCompilerService implements EmailTemplateCompilerServiceInterface
{
    private CssInlinerService $inliner;
    private EmailBlockHtmlRenderer $renderer;

    /**
     * EmailTemplateCompilerService constructor.
     *
     * @param CssInlinerService|null $inliner Optional CSS inliner.
     * @param EmailBlockHtmlRenderer|null $renderer Optional block HTML renderer.
     */
    public function __construct(
        ?CssInlinerService $inliner = null,
        ?EmailBlockHtmlRenderer $renderer = null
    ) {
        $this->inliner = $inliner ?? new CssInlinerService();
        $this->renderer = $renderer ?? new EmailBlockHtmlRenderer();
    }

    /** {@inheritdoc} */
    public function getAvailableBlocks(): array
    {
        return EmailBlockRegistry::getAll();
    }

    /** {@inheritdoc} */
    public function compileBlocks(array|string $blocksData, ?string $cssStyles = null): string
    {
        $tree = is_string($blocksData)
            ? (json_decode($blocksData, true) ?? [])
            : $blocksData;

        $rawBlocks = $this->extractRawBlocks($tree);
        if ($rawBlocks === []) {
            return '';
        }

        $blocks = $this->parseAndSortBlocks($rawBlocks);
        $innerHtml = '';
        foreach ($blocks as $b) {
            $innerHtml .= $this->renderer->renderBlock($b);
        }

        $containerBg = htmlspecialchars((string)($tree['container_bg'] ?? '#ffffff'), ENT_QUOTES, 'UTF-8');
        $bodyBg = htmlspecialchars((string)($tree['body_bg'] ?? '#f1f5f9'), ENT_QUOTES, 'UTF-8');

        $document = $this->wrapInEmailBoilerplate($innerHtml, $bodyBg, $containerBg, $cssStyles);

        $result = $document;
        try {
            $result = $this->inliner->inline($document);
        } catch (Exception $e) {
            error_log('[EmailTemplateCompilerService] CSS inlining failed: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Extracts raw block array from deserialized tree data.
     *
     * @param mixed $tree Deserialized tree dictionary.
     * @return array<int, mixed> List of raw block dictionaries.
     */
    private function extractRawBlocks(mixed $tree): array
    {
        if (!is_array($tree)) {
            return [];
        }

        return match (true) {
            isset($tree['blocks']) && is_array($tree['blocks']) => $tree['blocks'],
            array_is_list($tree)                                 => $tree,
            default                                              => [],
        };
    }

    /**
     * Parses raw block data into ordered list of EmailBlock aggregates.
     *
     * @param array<int, mixed> $rawBlocks
     * @return array<int, EmailBlock>
     */
    private function parseAndSortBlocks(array $rawBlocks): array
    {
        $blocks = [];
        foreach ($rawBlocks as $idx => $item) {
            if (is_array($item)) {
                $block = EmailBlock::fromArray($item);
                if ($block->sort === 0) {
                    $block = new EmailBlock(
                        $block->id,
                        $block->type,
                        $idx * 10,
                        $block->props,
                        $block->children,
                        $block->styles
                    );
                }
                $blocks[] = $block;
            }
        }

        usort($blocks, static fn (EmailBlock $a, EmailBlock $b): int => $a->sort <=> $b->sort);
        return $blocks;
    }

    /**
     * Wraps compiled blocks inside clean responsive HTML email skeleton.
     */
    private function wrapInEmailBoilerplate(
        string $innerHtml,
        string $bodyBg,
        string $containerBg,
        ?string $customCss
    ): string {
        $cleanCss = $customCss !== null
            ? (preg_replace('#</?\s*style[^>]*>#i', '', strip_tags($customCss)) ?? '')
            : '';
        $styles = $cleanCss !== '' ? "<style>{$cleanCss}</style>" : '';

        $bodyStyle = "margin:0;padding:0;background-color:{$bodyBg};font-family:"
            . EmailBlockHtmlRenderer::FONT_FAMILY . ";-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;";
        $tableStyle = "max-width:600px;background-color:{$containerBg};border-radius:8px;"
            . "box-shadow:0 1px 3px rgba(0,0,0,0.05);overflow:hidden;";

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>Email</title>
    {$styles}
</head>
<body style="{$bodyStyle}">
    <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0"
           style="background-color:{$bodyBg};">
        <tr>
            <td align="center" style="padding:30px 15px;">
                <!--[if (gte mso 9)|(IE)]>
                <table role="presentation" width="600" align="center" border="0" cellpadding="0" cellspacing="0">
                <tr><td>
                <![endif]-->
                <table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0"
                       style="{$tableStyle}">
                    <tr>
                        <td style="padding:32px 32px 24px 32px;">
                            {$innerHtml}
                        </td>
                    </tr>
                </table>
                <!--[if (gte mso 9)|(IE)]>
                </td></tr></table>
                <![endif]-->
            </td>
        </tr>
    </table>
</body>
</html>
HTML;
    }
}
