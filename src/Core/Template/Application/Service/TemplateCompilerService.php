<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Template\Application\Service\BlockCompiler\TemplateLayoutBlockCompiler;
use App\Core\Template\Application\Service\BlockCompiler\TemplateMediaBlockCompiler;
use App\Core\Template\Application\Service\BlockCompiler\TemplateTableBlockCompiler;
use App\Core\Template\Domain\Model\TemplateBlock;
use Exception;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;

/**
 * Visual Block AST Compiler and Template Rendering Service.
 *
 * Compiles modular blocks into robust HTML/Twig markup and executes
 * template rendering in an isolated Twig sandbox. Delegates block
 * compilation to specialized compiler subcomponents.
 *
 * @package App\Core\Template\Application\Service
 */
final class TemplateCompilerService
{
    private const string DIV_CLOSE = '</div>';

    private Environment $twig;
    private TemplateLayoutBlockCompiler $layoutCompiler;
    private TemplateTableBlockCompiler $tableCompiler;
    private TemplateMediaBlockCompiler $mediaCompiler;

    /**
     * TemplateCompilerService constructor.
     *
     * @param TemplateLayoutBlockCompiler|null $layoutCompiler Layout block compiler.
     * @param TemplateTableBlockCompiler|null $tableCompiler Table and summary block compiler.
     * @param TemplateMediaBlockCompiler|null $mediaCompiler Media, QR, and signature block compiler.
     */
    public function __construct(
        ?TemplateLayoutBlockCompiler $layoutCompiler = null,
        ?TemplateTableBlockCompiler $tableCompiler = null,
        ?TemplateMediaBlockCompiler $mediaCompiler = null,
        bool $allowInternalTables = false,
        ?TemplateTwigExtension $twigExtension = null,
    ) {
        $loader = new ArrayLoader();
        $this->twig = new Environment($loader, [
            'autoescape'       => 'html',
            'strict_variables' => false,
        ]);
        $this->twig->addExtension($twigExtension ?? new TemplateTwigExtension(
            allowInternalTables: $allowInternalTables
        ));
        $this->twig->addExtension(new SandboxExtension(
            TemplateSandboxPolicyFactory::create($allowInternalTables),
            true
        ));

        $this->layoutCompiler = $layoutCompiler ?? new TemplateLayoutBlockCompiler();
        $this->tableCompiler = $tableCompiler ?? new TemplateTableBlockCompiler();
        $this->mediaCompiler = $mediaCompiler ?? new TemplateMediaBlockCompiler();
    }

    /**
     * Compiles raw JSON blocks string or array into ready-to-render HTML/Twig markup.
     *
     * @param array<string, mixed>|string $blocksData Raw JSON string or deserialized block dictionary.
     * @return string Compiled HTML/Twig string.
     */
    public function compileBlocks(array|string $blocksData): string
    {
        $blocksTree = is_string($blocksData)
            ? (json_decode($blocksData, true) ?? [])
            : $blocksData;

        if (!is_array($blocksTree) || !isset($blocksTree['blocks']) || !is_array($blocksTree['blocks'])) {
            return '';
        }

        $blocks = [];
        foreach ($blocksTree['blocks'] as $rawBlock) {
            if (is_array($rawBlock)) {
                $blocks[] = TemplateBlock::fromArray($rawBlock);
            }
        }

        if ($blocks === []) {
            return '';
        }

        return $this->compileBlocksArray($blocks);
    }

    /**
     * Compiles an array of TemplateBlock nodes into grid layout HTML.
     *
     * @param array<TemplateBlock> $blocks Block instances.
     * @return string Compiled HTML.
     */
    private function compileBlocksArray(array $blocks): string
    {
        usort(
            $blocks,
            static fn (TemplateBlock $a, TemplateBlock $b): int => ($a->y <=> $b->y) ?: ($a->x <=> $b->x)
        );

        $output = '<div class="template-sheet-canvas template-grid-layout" '
            . 'style="display:grid;grid-template-columns:repeat(12, 1fr);gap:12px;width:100%;">' . "\n";

        foreach ($blocks as $block) {
            $colSpan = max(1, min(12, $block->w));
            $colStart = max(1, min(12, $block->x + 1));
            $cellStyle = "grid-column:{$colStart} / span {$colSpan};width:100%;box-sizing:border-box;";

            $output .= '<div class="template-grid-cell" style="' . $cellStyle . '">' . "\n"
                . $this->compileBlockNode($block) . "\n"
                . self::DIV_CLOSE . "\n";
        }

        $output .= self::DIV_CLOSE;

        return trim($output);
    }

    /**
     * Executes Twig rendering with resolved context dictionary.
     *
     * @param string               $templateSource Raw HTML/Twig source code.
     * @param array<string, mixed> $context        Hierarchical data variables.
     * @return string Rendered final HTML string.
     */
    public function render(string $templateSource, array $context = []): string
    {
        try {
            [$normalizedSource, $rawBlocks] = $this->extractMustacheTripleBraces($templateSource, $context);
            $templateName = 'tpl_' . hash('sha256', $normalizedSource);
            $loader = new ArrayLoader([$templateName => $normalizedSource]);
            $this->twig->setLoader($loader);
            $rendered = $this->twig->render($templateName, $context);

            return $rawBlocks !== [] ? strtr($rendered, $rawBlocks) : $rendered;
        } catch (Exception $e) {
            error_log('[TemplateCompilerService] Render failure: ' . $e->getMessage());

            return '<div class="alert alert-danger">Template Render Error.' . self::DIV_CLOSE;
        }
    }

    /**
     * Safely resolves Mustache-style `{{{ var.path }}}` placeholders into sanitized HTML tokens.
     *
     * @param array<string, mixed> $context
     * @return array{0: string, 1: array<string, string>}
     */
    private function extractMustacheTripleBraces(string $source, array $context): array
    {
        if (!str_contains($source, '{{{')) {
            return [$source, []];
        }

        $replacements = [];
        $idx = 0;
        $normalized = (string) preg_replace_callback(
            '/\{\{\{\s*([a-zA-Z_][a-zA-Z0-9_.]*)\s*\}\}\}/',
            function (array $matches) use ($context, &$replacements, &$idx): string {
                $token = '<!--__TPL_RAW_HTML_' . ($idx++) . '__-->';
                $rawVal = $this->resolveDottedContextValue($context, $matches[1]);
                $replacements[$token] = (is_scalar($rawVal) || $rawVal instanceof \Stringable)
                    ? HtmlSanitizerService::sanitizeOutgoingEmail((string) $rawVal)
                    : '';

                return $token;
            },
            $source,
        );

        return [$normalized, $replacements];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolveDottedContextValue(array $context, string $path): mixed
    {
        if (array_key_exists($path, $context)) {
            return $context[$path];
        }
        $cursor = $context;
        foreach (explode('.', $path) as $segment) {
            if (is_array($cursor) && array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
                continue;
            }

            return '';
        }

        return $cursor;
    }

    /**
     * Compiles a single TemplateBlock node into its corresponding HTML representation.
     *
     * @param TemplateBlock $block Target block instance.
     * @return string HTML snippet.
     */
    private function compileBlockNode(TemplateBlock $block): string
    {
        return match ($block->type) {
            // Structural Layout Primitives
            'text_inline'           => $this->layoutCompiler->compileTextInline($block),
            'text_block'            => $this->layoutCompiler->compileTextBlock($block),
            'text_labeled'          => $this->layoutCompiler->compileTextLabeled($block),
            'card_box'              => $this->layoutCompiler->compileCardBox($block),
            'table_standard'        => $this->tableCompiler->compileTableStandard($block),
            'table_summary'         => $this->tableCompiler->compileTableSummary($block),
            'table_simple'          => $this->tableCompiler->compileTableSimple($block),
            'image_box'             => $this->mediaCompiler->compileImageBox($block),
            'code_barcode_qr'       => $this->mediaCompiler->compileBarcodeQr($block),
            'kpi_metric'            => $this->tableCompiler->compileKpiMetric(
                $block,
                fn (string $k, string $f): string => $this->layoutCompiler->resolveValueExpr($k, $f)
            ),
            'divider_spacer'        => $this->layoutCompiler->compileDividerSpacer($block),
            'signatures_box'        => $this->mediaCompiler->compileSignaturesBox($block),

            // Additional Domain Mappings
            'brand_header'          => $this->mediaCompiler->compileBrandHeader($block),
            'rich_text_box'         => $this->layoutCompiler->compileRichTextBox($block),
            'field_label'           => $this->layoutCompiler->compileFieldLabel($block),
            'field_value'           => $this->layoutCompiler->compileFieldValue($block),
            'field_pair'            => $this->layoutCompiler->compileFieldPair($block),
            'records_table'         => $this->tableCompiler->compileRecordsTable($block),
            'list_header'           => $this->tableCompiler->compileListHeader($block),
            'list_summary'          => $this->tableCompiler->compileListSummary($block),
            'list_kpi_bar'          => $this->tableCompiler->compileListKpiBar($block),
            'key_value_grid'             => $this->layoutCompiler->compileKeyValueGrid($block),
            'line_items_table'           => $this->tableCompiler->compileLineItemsTable($block),
            'line_items_table_internal'  => $this->tableCompiler->compileLineItemsTableInternal($block),
            'financial_summary_box'      => $this->tableCompiler->compileFinancialSummary($block),
            'tax_summary_box'            => $this->tableCompiler->compileTaxSummaryBox($block),
            'bank_transfer_qr_box'  => $this->mediaCompiler->compileBankTransferQrBox($block),
            'chart_sparkline'       => $this->mediaCompiler->compileChartSparklineBlock($block),
            'verification_badge'    => $this->mediaCompiler->compileVerificationBadgeBlock($block),
            'conditional_wrapper'   => $this->layoutCompiler->compileConditionalWrapper(
                $block,
                fn (TemplateBlock $child): string => $this->compileBlockNode($child)
            ),
            'cta_button'            => $this->layoutCompiler->compileCtaButton($block),
            'page_break'            => '{{ page_break() }}',
            'signature_block'       => $this->mediaCompiler->compileSignatureBlock($block),
            'raw_html'              => HtmlSanitizerService::sanitizeRichText(
                (string)($block->props['content'] ?? '')
            ),
            default                 => $this->compileDefaultBlock($block),
        };
    }

    /**
     * Fallback for unknown block types.
     *
     * @param TemplateBlock $block Block instance.
     * @return string Empty or child compiled string.
     */
    private function compileDefaultBlock(TemplateBlock $block): string
    {
        $childHtml = '';
        foreach ($block->children as $child) {
            $childHtml .= $this->compileBlockNode($child);
        }

        return $childHtml;
    }
}
